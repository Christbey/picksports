<?php

use App\Services\Api\V2\CanonicalSportPredictionQuery;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\PredictionReviewFixtures;

beforeEach(function () {
    $this->travelTo('2026-12-06 12:00:00 UTC');
});

it('audits selected canonical CBB forecast presence without querying legacy rows', function () {
    [$game, $legacy] = PredictionReviewFixtures::game('cbb');
    $legacy->delete();
    config(['prediction_lifecycle.canonical_reads.cbb' => true]);
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    expect(Artisan::call('cbb:audit-prediction-inputs', ['--game' => $game->id, '--show-ok' => true]))->toBe(0);
    expect(Artisan::output())->toContain('Prediction source: canonical')->not->toContain('missing_prediction_row')
        ->and(collect($queries)->contains(fn (string $sql): bool => str_contains($sql, 'cbb_predictions')))->toBeFalse();
});

it('does not replace missing or unsafe canonical CBB coverage with legacy rows', function (string $failure) {
    [$game, $legacy, $native] = PredictionReviewFixtures::game('cbb');
    if ($failure === 'missing') {
        DB::table('predictions')->where('id', $native->id)->update(['publication_state' => 'withdrawn']);
    } else {
        DB::table('event_input_snapshots')->where('id', $native->calculationRun->event_input_snapshot_id)
            ->update(['pregame_safety_status' => 'unknown']);
    }
    config(['prediction_lifecycle.canonical_reads.cbb' => true]);

    expect(Artisan::call('cbb:audit-prediction-inputs', ['--game' => $game->id]))->toBe(0);
    expect(Artisan::output())->toContain('Prediction source: canonical', 'missing_prediction_row');
    expect($legacy->fresh())->not->toBeNull();
})->with(['missing', 'unsafe']);

it('retains configured legacy CBB audit presence separately from native coverage', function () {
    [$game, $legacy] = PredictionReviewFixtures::game('cbb');
    config(['prediction_lifecycle.canonical_reads.cbb' => false]);
    expect(Artisan::call('cbb:audit-prediction-inputs', ['--game' => $game->id]))->toBe(0);
    expect(Artisan::output())->toContain('Prediction source: legacy')->not->toContain('missing_prediction_row');
    $legacy->delete();
    expect(Artisan::call('cbb:audit-prediction-inputs', ['--game' => $game->id]))->toBe(0);
    expect(Artisan::output())->toContain('missing_prediction_row');
});

it('reports unavailable selected CBB coverage as an incomplete audit', function () {
    [$game] = PredictionReviewFixtures::game('cbb');
    config(['prediction_lifecycle.canonical_reads.cbb' => true]);
    $reader = Mockery::mock(CanonicalSportPredictionQuery::class);
    $reader->shouldReceive('supports')->andReturn(true);
    $reader->shouldReceive('queryForSport')->once()->andThrow(new RuntimeException('Do not export this internal error.'));
    app()->instance(CanonicalSportPredictionQuery::class, $reader);

    expect(Artisan::call('cbb:audit-prediction-inputs', ['--game' => $game->id]))->toBe(1);
    expect(Artisan::output())->toContain('Selected prediction coverage is unavailable; audit incomplete.')
        ->not->toContain('missing_prediction_row', 'Do not export this internal error.');
});

it('retains selected canonical live reports and explicit legacy replay scope', function () {
    config(['prediction_lifecycle.canonical_reads.cbb' => true]);
    expect(Artisan::call('cbb:backtest-live-predictions'))->toBe(0);
    expect(Artisan::output())->toContain('Forecast source: canonical live snapshots');

    expect(Artisan::call('cbb:backtest-live-predictions', ['--forecast-source' => 'legacy']))->toBe(0);
    expect(Artisan::output())->not->toContain('Forecast source: canonical');

    expect(Artisan::call('cbb:backtest-live-from-plays', ['--forecast-source' => 'legacy']))->toBe(0);
    expect(Artisan::output())->not->toContain('Forecast source: canonical');
});
