<?php

use App\Actions\WNBA\GenerateCanonicalPrediction;
use App\Models\CanonicalPrediction;
use App\Models\PredictionEvaluation;
use App\Models\SportEvent;
use App\Models\WNBA\Game;
use App\Models\WNBA\Team;
use App\Services\Predictions\CanonicalTeamGameEvaluator;
use App\Services\Predictions\SportEventResultRecorder;
use App\Services\WNBA\Predictions\WnbaCalculationReleaseRegistrar;
use App\Services\WNBA\Predictions\WnbaCanonicalCutoverReadinessService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

function wnbaReadinessEvaluatedFixture(): array
{
    test()->travelTo(CarbonImmutable::parse('2026-06-03 10:00:00', 'UTC'));
    $start = now()->addHours(4)->startOfHour();
    $event = SportEvent::factory()->create(['sport' => 'wnba', 'season' => 2026,
        'season_type' => '2', 'starts_at' => $start, 'status' => 'STATUS_SCHEDULED']);
    $game = Game::factory()->create(['sport_event_id' => $event->id, 'season' => 2026,
        'home_team_id' => Team::factory()->create(['elo_rating' => 1600])->id,
        'away_team_id' => Team::factory()->create(['elo_rating' => 1450])->id,
        'season_type' => '2', 'game_date' => $start, 'game_time' => $start->format('H:i:s'),
        'status' => 'STATUS_SCHEDULED', 'home_score' => null, 'away_score' => null]);
    app(WnbaCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinute()->toImmutable());
    $prediction = app(GenerateCanonicalPrediction::class)->execute($game);
    test()->travel(2)->days();
    $game->update(['status' => 'STATUS_FINAL', 'home_score' => 90, 'away_score' => 80, 'game_clock' => '0:00']);
    $evaluation = app(CanonicalTeamGameEvaluator::class)->evaluate($game->fresh(), 'wnba');

    return compact('event', 'game', 'prediction', 'evaluation');
}

it('requires a current selected WNBA evaluation for the exact final score and scoring version', function (string $stale) {
    $fixture = wnbaReadinessEvaluatedFixture();
    if ($stale === 'game_correction') {
        $fixture['game']->update(['home_score' => 70, 'away_score' => 85]);
    } elseif ($stale === 'recorded_correction') {
        $fixture['game']->update(['home_score' => 70, 'away_score' => 85]);
        app(SportEventResultRecorder::class)->record($fixture['event'], 70, 85, source: 'correction');
    } elseif ($stale === 'wrong_scoring_version') {
        DB::table('prediction_evaluations')->where('id', $fixture['evaluation']->id)
            ->update(['scoring_version' => 'retired-scoring-fixture']);
    } elseif ($stale === 'wrong_forecast') {
        $other = CanonicalPrediction::factory()->create([
            'sport' => 'wnba', 'sport_event_id' => $fixture['event']->id,
            'revision' => 2, 'publication_state' => 'superseded',
            'published_at' => $fixture['prediction']->published_at, 'superseded_at' => now(),
        ]);
        // An old/imported event receipt does not evaluate the selected native forecast.
        DB::table('prediction_evaluations')->where('id', $fixture['evaluation']->id)
            ->update(['canonical_prediction_id' => $other->id]);
    } else {
        DB::table('sport_event_results')->where('id', $fixture['evaluation']->sport_event_result_id)
            ->update(['status' => 'provisional']);
    }

    $report = app(WnbaCanonicalCutoverReadinessService::class)->report(2026);
    expect($report['ready_for_cutover'])->toBeFalse()
        ->and($report['missing_current_evaluation_count'])->toBe(1)
        ->and($report['current_evaluation_required_event_count'])->toBe(1)
        ->and($report['current_evaluated_final_event_count'])->toBe(0);
    $this->artisan('wnba:report-canonical-cutover-readiness', ['--season' => 2026, '--fail-on-not-ready' => true])->assertFailed();
})->with(['game_correction', 'recorded_correction', 'wrong_scoring_version', 'wrong_forecast', 'nonofficial_result']);

it('recovers WNBA current evaluation readiness by appending correction history', function () {
    $fixture = wnbaReadinessEvaluatedFixture();
    $readiness = app(WnbaCanonicalCutoverReadinessService::class);
    expect($readiness->report(2026)['missing_current_evaluation_count'])->toBe(0);
    $fixture['game']->update(['home_score' => 70, 'away_score' => 85]);
    expect($readiness->report(2026)['ready_for_cutover'])->toBeFalse();
    app(CanonicalTeamGameEvaluator::class)->evaluate($fixture['game']->fresh(), 'wnba');
    $report = $readiness->report(2026);
    expect($report['missing_current_evaluation_count'])->toBe(0)
        ->and($report['missing_current_evaluation_count'])->toBe(0)
        ->and($report['current_evaluated_final_event_count'])->toBe(1)
        ->and(PredictionEvaluation::query()->count())->toBe(2);
});

it('keeps same-day post-effective finals in scope and excludes pre-cutover and other-season finals', function () {
    $fixture = wnbaReadinessEvaluatedFixture();
    $cutover = $fixture['prediction']->calculationRun->release->effective_at;
    expect($fixture['event']->starts_at->toDateString())->toBe($cutover->toDateString());
    foreach ([$cutover->subHour(), $cutover->addHour()] as $index => $start) {
        $season = $index === 0 ? 2026 : 2025;
        $event = SportEvent::factory()->create(['sport' => 'wnba', 'season' => $season, 'starts_at' => $start]);
        Game::factory()->create(['sport_event_id' => $event->id, 'season' => $season,
            'home_team_id' => Team::factory(), 'away_team_id' => Team::factory(),
            'season_type' => '2', 'game_date' => $start, 'game_time' => $start->format('H:i:s'),
            'status' => 'STATUS_FINAL', 'home_score' => 70, 'away_score' => 60, 'game_clock' => '0:00']);
    }
    $report = app(WnbaCanonicalCutoverReadinessService::class)->report(2026);
    expect($report['missing_current_evaluation_count'])->toBe(0)
        ->and($report['pre_cutover_event_count'])->toBe(1)
        ->and($report['current_evaluation_required_event_count'])->toBe(1)
        ->and($report['current_evaluated_final_event_count'])->toBe(1)
        ->and($report['missing_current_evaluation_count'])->toBe(0);
});
