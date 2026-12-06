<?php

use App\Actions\WNBA\GenerateCanonicalPrediction;
use App\Application\Predictions\Data\CalculationReleaseData;
use App\Application\Predictions\Data\EventInputSnapshotData;
use App\Models\CanonicalPrediction;
use App\Models\PredictionEvaluation;
use App\Models\SportEvent;
use App\Models\WNBA\Game;
use App\Models\WNBA\Prediction;
use App\Models\WNBA\Team;
use App\Services\Predictions\CanonicalTeamGameEvaluator;
use App\Services\Predictions\SportEventResultRecorder;
use App\Services\WNBA\Predictions\WnbaCalculationReleaseRegistrar;
use App\Services\WNBA\Predictions\WnbaInputSnapshotBuilder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** Generate real native lineage; the optional builder fixture models an explicitly frozen quote. */
function wnbaReportFixture(?float $frozenLine = null, int $season = 2026): array
{
    $start = now()->addDay()->startOfHour();
    $event = SportEvent::factory()->create(['sport' => 'wnba', 'season' => $season,
        'season_type' => '2', 'starts_at' => $start, 'status' => 'STATUS_SCHEDULED']);
    $game = Game::factory()->create(['sport_event_id' => $event->id, 'season' => $season,
        'home_team_id' => Team::factory()->create(['elo_rating' => 1600])->id,
        'away_team_id' => Team::factory()->create(['elo_rating' => 1450])->id,
        'season_type' => '2', 'game_date' => $start, 'game_time' => $start->format('H:i:s'),
        'status' => 'STATUS_SCHEDULED', 'home_score' => null, 'away_score' => null]);
    if ($frozenLine !== null) {
        app()->bind(WnbaInputSnapshotBuilder::class, fn () => new class($frozenLine) extends WnbaInputSnapshotBuilder
        {
            public function __construct(private float $line) {}

            public function build(SportEvent $event, CalculationReleaseData $release): EventInputSnapshotData
            {
                $base = parent::build($event, $release);

                return new EventInputSnapshotData(
                    schemaVersion: $base->schemaVersion,
                    inputs: [...$base->inputs, 'pregame_market' => ['available' => true,
                        'consensus' => ['spread' => ['line' => $this->line]]]],
                    capturedAt: $base->capturedAt, cutoffAt: $base->cutoffAt,
                    latestSourceAvailableAt: $base->latestSourceAvailableAt,
                    sourceTimestamps: $base->sourceTimestamps,
                    pregameSafetyStatus: $base->pregameSafetyStatus, metadata: $base->metadata,
                );
            }
        });
    } else {
        app()->forgetInstance(WnbaInputSnapshotBuilder::class);
        app()->bind(WnbaInputSnapshotBuilder::class, fn () => new WnbaInputSnapshotBuilder);
    }
    app(WnbaCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinute()->toImmutable());
    $native = app(GenerateCanonicalPrediction::class)->execute($game);
    $legacy = Prediction::factory()->create(['game_id' => $game->id, 'predicted_spread' => -100,
        'predicted_total' => 100, 'confidence_score' => 99, 'winner_correct' => false, 'graded_at' => now()]);
    test()->travel(2)->days();
    $game->update(['status' => 'STATUS_FINAL', 'home_score' => 90, 'away_score' => 80, 'game_clock' => '0:00']);
    app(CanonicalTeamGameEvaluator::class)->evaluate($game->fresh(), 'wnba');

    return compact('event', 'game', 'native', 'legacy');
}

function wnbaJsonReport(string $command, array $options = []): array
{
    expect(Artisan::call($command, ['--json' => true, ...$options]))->toBe(0);

    return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
}

it('follows selected canonical reporting without reading colliding legacy values or changing history', function () {
    $fixture = wnbaReportFixture();
    config()->set('prediction_lifecycle.canonical_reads.wnba', true);
    $before = DB::table('wnba_predictions')->where('id', $fixture['legacy']->id)->first();
    $evaluation = PredictionEvaluation::query()->sole();
    $report = wnbaJsonReport('wnba:report-calibration', ['--season' => 2026]);

    expect($report['source'])->toBe('canonical')
        ->and($report['summary']['count'])->toBe(1)
        ->and($report['summary']['spread_mae'])->toBe(round((float) $evaluation->errors['spread_absolute_error'], 2))
        ->and($report['summary']['spread_bias'])->toBe(round(-(float) $evaluation->errors['home_margin_signed_error'], 2))
        ->and($report['confidence_metric'])->toContain('not_calibrated')
        ->and(DB::table('wnba_predictions')->where('id', $fixture['legacy']->id)->first())->toEqual($before)
        ->and(CanonicalPrediction::query()->count())->toBe(1)
        ->and(PredictionEvaluation::query()->count())->toBe(1);

    $legacy = wnbaJsonReport('wnba:report-calibration', ['--source' => 'legacy']);
    expect($legacy['source'])->toBe('legacy')->and($legacy['summary']['spread_mae'])->toBe(110)
        ->and($legacy['summary']['avg_confidence'])->toBe(99);
});

it('uses frozen canonical spread quotes instead of mutable game odds', function () {
    $fixture = wnbaReportFixture(-3.5);
    $fixture['game']->update(['odds_data' => ['bookmakers' => [['key' => 'draftkings', 'markets' => [[
        'key' => 'spreads', 'outcomes' => [['name' => $fixture['game']->homeTeam->display_name, 'point' => -99]],
    ]]]]]]);
    $report = wnbaJsonReport('wnba:backtest-spreads', ['--source' => 'canonical', '--season' => 2026]);
    expect($report['source'])->toBe('canonical')->and($report['market_basis'])->toBe('frozen_pregame_consensus')
        ->and($report['count'])->toBe(1)->and($report['avg_market_spread'])->toBe(3.5)
        ->and($report['avg_actual_margin'])->toBe(10);
});

it('does not substitute mutable odds when a canonical frozen quote is absent', function () {
    $fixture = wnbaReportFixture();
    $fixture['game']->update(['odds_data' => ['bookmakers' => [['key' => 'draftkings', 'markets' => [[
        'key' => 'spreads', 'outcomes' => [['name' => $fixture['game']->homeTeam->display_name, 'point' => -3.5]],
    ]]]]]]);
    config()->set('prediction_lifecycle.canonical_reads.wnba', true);
    $this->artisan('wnba:backtest-spreads')->expectsOutputToContain('No final WNBA predictions with spread market data')->assertSuccessful();
});

it('withholds stale canonical grades until the latest corrected result is evaluated', function () {
    $fixture = wnbaReportFixture();
    config()->set('prediction_lifecycle.canonical_reads.wnba', true);
    $fixture['game']->update(['home_score' => 70, 'away_score' => 85]);
    $this->artisan('wnba:report-calibration')->expectsOutputToContain('No eligible canonical WNBA forecasts')->assertSuccessful();
    app(SportEventResultRecorder::class)->record($fixture['event'], 70, 85, source: 'correction');
    $this->artisan('wnba:report-calibration')->expectsOutputToContain('No eligible canonical WNBA forecasts')->assertSuccessful();
    app(CanonicalTeamGameEvaluator::class)->evaluate($fixture['game']->fresh(), 'wnba');
    $report = wnbaJsonReport('wnba:report-calibration');
    expect($report['summary']['count'])->toBe(1)->and(PredictionEvaluation::query()->count())->toBe(2)
        ->and($report['summary']['winner_accuracy'])->toBe(PredictionEvaluation::query()->orderByDesc('evaluation_revision')->first()->errors['winner_correct'] ? 100 : 0);
});

it('does not fall back to legacy when selected canonical coverage is missing or unverified', function (string $failure) {
    $fixture = wnbaReportFixture();
    config()->set('prediction_lifecycle.canonical_reads.wnba', true);
    if ($failure === 'imported') {
        DB::table('predictions')->where('id', $fixture['native']->id)->update(['calculation_run_id' => null]);
    } else {
        DB::table('event_input_snapshots')->where('id', $fixture['native']->calculationRun->event_input_snapshot_id)
            ->update(['pregame_safety_status' => 'unknown']);
    }
    $this->artisan('wnba:report-calibration')->expectsOutputToContain('No eligible canonical WNBA forecasts')->assertSuccessful();
    expect(wnbaJsonReport('wnba:report-calibration', ['--source' => 'legacy'])['summary']['count'])->toBe(1);
})->with(['imported', 'unverified']);

it('filters canonical reporting by season without falling back to other seasons', function () {
    wnbaReportFixture();
    $this->artisan('wnba:report-calibration', ['--source' => 'canonical', '--season' => 2025])
        ->expectsOutputToContain('No eligible canonical WNBA forecasts')->assertSuccessful();
    expect(wnbaJsonReport('wnba:report-calibration', ['--source' => 'canonical', '--season' => 2026])['summary']['count'])->toBe(1);
});

it('rejects unsupported report source names before accessing records', function (string $command) {
    $this->artisan($command, ['--source' => 'mixed'])->expectsOutputToContain('Source must be selected, legacy, or canonical')->assertFailed();
})->with(['wnba:report-calibration', 'wnba:backtest-spreads']);
