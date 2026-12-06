<?php

use App\Actions\NBA\GenerateCanonicalPrediction;
use App\Actions\NBA\GeneratePrediction;
use App\Application\Predictions\Data\CalculationReleaseData;
use App\Application\Predictions\Data\EventInputSnapshotData;
use App\Models\NBA\Game;
use App\Models\NBA\Prediction;
use App\Models\NBA\Team;
use App\Models\PredictionEvaluation;
use App\Models\SportEvent;
use App\Services\NBA\Predictions\NbaCalculationReleaseRegistrar;
use App\Services\NBA\Predictions\NbaCanonicalCutoverReadinessService;
use App\Services\NBA\Predictions\NbaInputSnapshotBuilder;
use App\Services\Predictions\CanonicalTeamGameEvaluator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** Build real native lineage; optional quotes are frozen by a pre-generation test builder. */
function nbaReportFixture(bool $freezeMarket = true): array
{
    test()->travelTo('2026-11-10 10:00:00 UTC');
    $start = now()->addHours(4);
    $event = SportEvent::factory()->create(['sport' => 'nba', 'season' => 2027,
        'season_type' => '2', 'starts_at' => $start, 'status' => 'STATUS_SCHEDULED']);
    $game = Game::factory()->create(['sport_event_id' => $event->id, 'season' => 2027,
        'home_team_id' => Team::factory()->create(['elo_rating' => 1600])->id,
        'away_team_id' => Team::factory()->create(['elo_rating' => 1450])->id,
        'season_type' => '2', 'game_date' => $start, 'game_time' => $start->format('H:i:s'),
        'status' => 'STATUS_SCHEDULED', 'home_score' => null, 'away_score' => null]);
    if ($freezeMarket) {
        app()->bind(NbaInputSnapshotBuilder::class, fn () => new class extends NbaInputSnapshotBuilder
        {
            public function build(SportEvent $event, CalculationReleaseData $release): EventInputSnapshotData
            {
                $base = parent::build($event, $release);

                return new EventInputSnapshotData(
                    schemaVersion: $base->schemaVersion,
                    inputs: [...$base->inputs, 'pregame_market' => ['available' => true,
                        'consensus' => ['spread' => ['line' => -3.5], 'total' => ['line' => 210.5]]]],
                    capturedAt: $base->capturedAt, cutoffAt: $base->cutoffAt,
                    latestSourceAvailableAt: $base->latestSourceAvailableAt,
                    sourceTimestamps: $base->sourceTimestamps,
                    pregameSafetyStatus: $base->pregameSafetyStatus, metadata: $base->metadata,
                );
            }
        });
    }
    app(NbaCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinute()->toImmutable());
    $native = app(GenerateCanonicalPrediction::class)->execute($game);
    $legacy = Prediction::factory()->create(['game_id' => $game->id, 'predicted_spread' => -100,
        'predicted_total' => 100, 'vegas_spread' => -99, 'confidence_score' => 99]);
    test()->travel(2)->days();
    $game->update(['status' => 'STATUS_FINAL', 'home_score' => 110, 'away_score' => 100, 'game_clock' => '0:00',
        'odds_data' => ['bookmakers' => [['markets' => [['key' => 'totals',
            'outcomes' => [['name' => 'Over', 'point' => 299.5]]]]]]]]);
    $evaluation = app(CanonicalTeamGameEvaluator::class)->evaluate($game->fresh(), 'nba');

    return compact('event', 'game', 'native', 'legacy', 'evaluation');
}

function nbaJsonBacktest(string $command, array $options = []): array
{
    expect(Artisan::call($command, ['--json' => true, ...$options]))->toBe(0);

    return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
}

it('uses frozen native outputs and market quotes without historical recomputation', function (string $market) {
    $fixture = nbaReportFixture();
    config()->set('prediction_lifecycle.canonical_reads.nba', true);
    $generator = Mockery::mock(GeneratePrediction::class);
    $generator->shouldNotReceive('preview');
    app()->instance(GeneratePrediction::class, $generator);
    $legacyBefore = DB::table('nba_predictions')->where('id', $fixture['legacy']->id)->first();
    $report = nbaJsonBacktest('nba:backtest-'.$market, ['--season' => 2027]);

    expect($report['source'])->toBe('canonical')->and($report['count'])->toBe(1)
        ->and($report['projection_basis'])->toBe('stored_native_outputs')
        ->and($report['market_basis'])->toBe('frozen_pregame_consensus')
        ->and(DB::table('nba_predictions')->where('id', $fixture['legacy']->id)->first())->toEqual($legacyBefore);
    if ($market === 'spreads') {
        expect($report['avg_market_spread'])->toBe(3.5)->and($report['avg_actual_margin'])->toBe(10)
            ->and($report['model_mae'])->toEqualWithDelta((float) $fixture['evaluation']->errors['spread_absolute_error'], 0.000001);
    } else {
        expect($report['avg_market_total'])->toBe(210.5)->and($report['avg_actual_total'])->toBe(210)
            ->and($report['model_mae'])->toEqualWithDelta((float) $fixture['evaluation']->errors['total_absolute_error'], 0.000001);
    }
})->with(['spreads', 'totals']);

it('retains explicit legacy reporting without substituting native forecasts', function () {
    nbaReportFixture();
    config()->set('prediction_lifecycle.canonical_reads.nba', true);
    $generator = Mockery::mock(GeneratePrediction::class);
    $generator->shouldNotReceive('preview');
    app()->instance(GeneratePrediction::class, $generator);
    foreach (['spreads', 'totals'] as $market) {
        $options = ['--source' => 'legacy', '--stored' => true];
        $report = nbaJsonBacktest('nba:backtest-'.$market, $options);
        expect($report['source'])->toBe('legacy');
        expect($report['count'])->toBe($market === 'totals' ? 0 : 1);
    }
});

it('does not borrow mutable quotes when native snapshots lack a frozen market', function (string $market) {
    nbaReportFixture(false);
    config()->set('prediction_lifecycle.canonical_reads.nba', true);
    $this->artisan('nba:backtest-'.$market)->expectsOutputToContain('No final NBA')
        ->expectsOutputToContain('rows missing frozen market line: 1')->assertSuccessful();
})->with(['spreads', 'totals']);

it('does not fall back when native forecast lineage is missing or unsafe', function (string $failure) {
    $fixture = nbaReportFixture();
    config()->set('prediction_lifecycle.canonical_reads.nba', true);
    if ($failure === 'imported') {
        DB::table('predictions')->where('id', $fixture['native']->id)->update(['calculation_run_id' => null]);
    } else {
        DB::table('event_input_snapshots')->where('id', $fixture['native']->calculationRun->event_input_snapshot_id)
            ->update(['pregame_safety_status' => 'unknown']);
    }
    foreach (['spreads', 'totals'] as $market) {
        $this->artisan('nba:backtest-'.$market)->expectsOutputToContain('No final NBA')->assertSuccessful();
        expect(nbaJsonBacktest('nba:backtest-'.$market, ['--source' => 'legacy', '--stored' => true])['count'])->toBe($market === 'totals' ? 0 : 1);
    }
})->with(['imported', 'unsafe']);

it('withholds corrected NBA grades and readiness until current official evaluation', function () {
    $fixture = nbaReportFixture();
    $readiness = app(NbaCanonicalCutoverReadinessService::class);
    expect($readiness->report(2027)['missing_current_evaluation_count'])->toBe(0);
    $fixture['game']->update(['home_score' => 100, 'away_score' => 115]);
    expect($readiness->report(2027)['ready_for_cutover'])->toBeFalse()
        ->and($readiness->report(2027)['missing_current_evaluation_count'])->toBe(1);
    foreach (['spreads', 'totals'] as $market) {
        $this->artisan('nba:backtest-'.$market, ['--source' => 'canonical'])
            ->expectsOutputToContain('No final NBA')->assertSuccessful();
    }
    app(CanonicalTeamGameEvaluator::class)->evaluate($fixture['game']->fresh(), 'nba');
    expect($readiness->report(2027)['missing_current_evaluation_count'])->toBe(0)
        ->and(PredictionEvaluation::query()->count())->toBe(2)
        ->and(nbaJsonBacktest('nba:backtest-spreads', ['--source' => 'canonical'])['avg_actual_margin'])->toBe(-15);
});

it('excludes outdated scoring receipts and respects the selected season', function () {
    $fixture = nbaReportFixture();
    $this->artisan('nba:backtest-spreads', ['--source' => 'canonical', '--season' => 2026])
        ->expectsOutputToContain('No final NBA')->assertSuccessful();
    DB::table('prediction_evaluations')->where('id', $fixture['evaluation']->id)->update(['scoring_version' => 'retired-fixture']);
    expect(app(NbaCanonicalCutoverReadinessService::class)->report(2027)['ready_for_cutover'])->toBeFalse();
    $this->artisan('nba:backtest-totals', ['--source' => 'canonical'])->expectsOutputToContain('No final NBA')->assertSuccessful();
});

it('rejects unsupported NBA backtest source names', function (string $market) {
    $this->artisan('nba:backtest-'.$market, ['--source' => 'mixed'])
        ->expectsOutputToContain('Source must be selected, legacy, or canonical')->assertFailed();
})->with(['spreads', 'totals']);
