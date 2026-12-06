<?php

use App\Actions\CBB\GenerateCanonicalPrediction;
use App\Actions\CBB\GeneratePrediction;
use App\Application\Predictions\Data\CalculationReleaseData;
use App\Application\Predictions\Data\EventInputSnapshotData;
use App\Models\CBB\Game;
use App\Models\CBB\Prediction;
use App\Models\CBB\Team;
use App\Models\PredictionEvaluation;
use App\Models\SportEvent;
use App\Services\CBB\Predictions\CbbCalculationReleaseRegistrar;
use App\Services\CBB\Predictions\CbbCanonicalCutoverReadinessService;
use App\Services\CBB\Predictions\CbbInputSnapshotBuilder;
use App\Services\Predictions\CanonicalTeamGameEvaluator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** Build real native lineage; optional quotes are frozen by a pre-generation test builder. */
function cbbReportFixture(bool $freezeMarket = true): array
{
    test()->travelTo('2026-11-10 10:00:00 UTC');
    $start = now()->addHours(4);
    $event = SportEvent::factory()->create(['sport' => 'cbb', 'season' => 2027,
        'season_type' => '2', 'starts_at' => $start, 'status' => 'STATUS_SCHEDULED']);
    $game = Game::factory()->create(['sport_event_id' => $event->id, 'season' => 2027,
        'home_team_id' => Team::factory()->create(['elo_rating' => 1600])->id,
        'away_team_id' => Team::factory()->create(['elo_rating' => 1450])->id,
        'season_type' => '2', 'game_date' => $start, 'game_time' => $start->format('H:i:s'),
        'status' => 'STATUS_SCHEDULED', 'home_score' => null, 'away_score' => null]);
    if ($freezeMarket) {
        app()->bind(CbbInputSnapshotBuilder::class, fn () => new class extends CbbInputSnapshotBuilder
        {
            public function build(SportEvent $event, CalculationReleaseData $release): EventInputSnapshotData
            {
                $base = parent::build($event, $release);

                return new EventInputSnapshotData(
                    schemaVersion: $base->schemaVersion,
                    inputs: [...$base->inputs, 'pregame_market' => ['available' => true,
                        'consensus' => ['spread' => ['line' => -3.5], 'total' => ['line' => 140.5]]]],
                    capturedAt: $base->capturedAt, cutoffAt: $base->cutoffAt,
                    latestSourceAvailableAt: $base->latestSourceAvailableAt,
                    sourceTimestamps: $base->sourceTimestamps,
                    pregameSafetyStatus: $base->pregameSafetyStatus, metadata: $base->metadata,
                );
            }
        });
    }
    app(CbbCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinute()->toImmutable());
    $native = app(GenerateCanonicalPrediction::class)->execute($game);
    $legacy = Prediction::factory()->create(['game_id' => $game->id, 'predicted_spread' => -100,
        'predicted_total' => 100, 'vegas_spread' => -99, 'confidence_score' => 99]);
    test()->travel(2)->days();
    $game->update(['status' => 'STATUS_FINAL', 'home_score' => 80, 'away_score' => 70, 'game_clock' => '0:00',
        'odds_data' => ['bookmakers' => [['markets' => [['key' => 'totals',
            'outcomes' => [['name' => 'Over', 'point' => 199.5]]]]]]]]);
    $evaluation = app(CanonicalTeamGameEvaluator::class)->evaluate($game->fresh(), 'cbb');

    return compact('event', 'game', 'native', 'legacy', 'evaluation');
}

function cbbJsonBacktest(string $command, array $options = []): array
{
    expect(Artisan::call($command, ['--json' => true, ...$options]))->toBe(0);

    return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
}

it('uses frozen native outputs and market quotes without historical recomputation', function (string $market) {
    $fixture = cbbReportFixture();
    config()->set('prediction_lifecycle.canonical_reads.cbb', true);
    $generator = Mockery::mock(GeneratePrediction::class);
    $generator->shouldNotReceive('preview');
    app()->instance(GeneratePrediction::class, $generator);
    $legacyBefore = DB::table('cbb_predictions')->where('id', $fixture['legacy']->id)->first();
    $report = cbbJsonBacktest('cbb:backtest-'.$market, ['--season' => 2027]);

    expect($report['source'])->toBe('canonical')->and($report['count'])->toBe(1)
        ->and($report['projection_basis'])->toBe('stored_native_outputs')
        ->and($report['market_basis'])->toBe('frozen_pregame_consensus')
        ->and(DB::table('cbb_predictions')->where('id', $fixture['legacy']->id)->first())->toEqual($legacyBefore);
    if ($market === 'spreads') {
        expect($report['avg_market_spread'])->toBe(3.5)->and($report['avg_actual_margin'])->toBe(10)
            ->and($report['model_mae'])->toEqualWithDelta((float) $fixture['evaluation']->errors['spread_absolute_error'], 0.000001);
    } else {
        expect($report['avg_market_total'])->toBe(140.5)->and($report['avg_actual_total'])->toBe(150)
            ->and($report['model_mae'])->toEqualWithDelta((float) $fixture['evaluation']->errors['total_absolute_error'], 0.000001);
    }
})->with(['spreads', 'totals']);

it('retains explicit legacy reporting without substituting native forecasts', function () {
    cbbReportFixture();
    config()->set('prediction_lifecycle.canonical_reads.cbb', true);
    $generator = Mockery::mock(GeneratePrediction::class);
    $generator->shouldNotReceive('preview');
    app()->instance(GeneratePrediction::class, $generator);
    foreach (['spreads', 'totals'] as $market) {
        $options = ['--source' => 'legacy', '--stored' => true, '--cohort' => 'all'];
        $report = cbbJsonBacktest('cbb:backtest-'.$market, $options);
        expect($report['source'])->toBe('legacy');
        expect($report['count'])->toBe(1)->and($report[$market === 'spreads' ? 'avg_model_spread' : 'avg_model_total'])->toBe($market === 'spreads' ? -100 : 100);
    }
});

it('does not borrow mutable quotes when native snapshots lack a frozen market', function (string $market) {
    cbbReportFixture(false);
    config()->set('prediction_lifecycle.canonical_reads.cbb', true);
    $this->artisan('cbb:backtest-'.$market)->expectsOutputToContain('No final CBB predictions')
        ->expectsOutputToContain('rows missing frozen market line: 1')->assertSuccessful();
})->with(['spreads', 'totals']);

it('does not fall back when native forecast lineage is missing or unsafe', function (string $failure) {
    $fixture = cbbReportFixture();
    config()->set('prediction_lifecycle.canonical_reads.cbb', true);
    if ($failure === 'imported') {
        DB::table('predictions')->where('id', $fixture['native']->id)->update(['calculation_run_id' => null]);
    } else {
        DB::table('event_input_snapshots')->where('id', $fixture['native']->calculationRun->event_input_snapshot_id)
            ->update(['pregame_safety_status' => 'unknown']);
    }
    foreach (['spreads', 'totals'] as $market) {
        $this->artisan('cbb:backtest-'.$market)->expectsOutputToContain('No final CBB predictions')->assertSuccessful();
        expect(cbbJsonBacktest('cbb:backtest-'.$market, ['--source' => 'legacy', '--stored' => true, '--cohort' => 'all'])['count'])->toBe(1);
    }
})->with(['imported', 'unsafe']);

it('withholds corrected CBB grades and readiness until current official evaluation', function () {
    $fixture = cbbReportFixture();
    $readiness = app(CbbCanonicalCutoverReadinessService::class);
    expect($readiness->report(2027)['missing_current_evaluation_count'])->toBe(0);
    $fixture['game']->update(['home_score' => 60, 'away_score' => 75]);
    expect($readiness->report(2027)['ready_for_cutover'])->toBeFalse()
        ->and($readiness->report(2027)['missing_current_evaluation_count'])->toBe(1);
    foreach (['spreads', 'totals'] as $market) {
        $this->artisan('cbb:backtest-'.$market, ['--source' => 'canonical'])
            ->expectsOutputToContain('No final CBB predictions')->assertSuccessful();
    }
    app(CanonicalTeamGameEvaluator::class)->evaluate($fixture['game']->fresh(), 'cbb');
    expect($readiness->report(2027)['missing_current_evaluation_count'])->toBe(0)
        ->and(PredictionEvaluation::query()->count())->toBe(2)
        ->and(cbbJsonBacktest('cbb:backtest-spreads', ['--source' => 'canonical'])['avg_actual_margin'])->toBe(-15);
});

it('excludes outdated scoring receipts and respects the selected season', function () {
    $fixture = cbbReportFixture();
    $this->artisan('cbb:backtest-spreads', ['--source' => 'canonical', '--season' => 2026])
        ->expectsOutputToContain('No final CBB predictions')->assertSuccessful();
    DB::table('prediction_evaluations')->where('id', $fixture['evaluation']->id)->update(['scoring_version' => 'retired-fixture']);
    expect(app(CbbCanonicalCutoverReadinessService::class)->report(2027)['ready_for_cutover'])->toBeFalse();
    $this->artisan('cbb:backtest-totals', ['--source' => 'canonical'])->expectsOutputToContain('No final CBB predictions')->assertSuccessful();
});

it('rejects unsupported CBB backtest source names', function (string $market) {
    $this->artisan('cbb:backtest-'.$market, ['--source' => 'mixed'])
        ->expectsOutputToContain('Source must be selected, legacy, or canonical')->assertFailed();
})->with(['spreads', 'totals']);

it('keeps selected legacy defaults separate from explicit native inspection', function () {
    cbbReportFixture();
    config()->set('prediction_lifecycle.canonical_reads.cbb', false);
    $generator = Mockery::mock(GeneratePrediction::class);
    $generator->shouldNotReceive('preview');
    app()->instance(GeneratePrediction::class, $generator);
    expect(cbbJsonBacktest('cbb:backtest-spreads', ['--stored' => true])['source'])->toBe('legacy')
        ->and(cbbJsonBacktest('cbb:backtest-spreads', ['--source' => 'canonical'])['source'])->toBe('canonical');
});

it('retains bounded and nonpositive-unlimited native inspection limits', function (string $market) {
    cbbReportFixture();
    cbbReportFixture();
    expect(cbbJsonBacktest('cbb:backtest-'.$market, ['--source' => 'canonical', '--limit' => 1])['count'])->toBe(1)
        ->and(cbbJsonBacktest('cbb:backtest-'.$market, ['--source' => 'canonical', '--limit' => 0])['count'])->toBe(2);
})->with(['spreads', 'totals']);
