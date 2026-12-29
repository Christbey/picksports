<?php

use App\Actions\CBB\GradePredictions;
use App\Models\CBB\Game;
use App\Models\CBB\Prediction;
use App\Models\CBB\Team;
use App\Models\LegacyPredictionGradeRevision;
use App\Models\PredictionEvaluation;
use App\Services\Predictions\PredictionEvaluationRecorder;

uses()->group('cbb');

it('rebuilds missing evaluations and preserves historical ATS results across bounded repair and retries', function () {
    $grader = app(GradePredictions::class);
    $teams = Team::factory()->count(2)->create();
    $missing = $existing = [];
    // Reproduce the audited season and evaluation counts with synthetic games.
    foreach ([[2026, 54, false], [2026, 30, true], [2027, 118, true]] as [$season, $count, $evaluated]) {
        for ($i = 0; $i < $count; $i++) {
            $game = Game::factory()->create([
                'home_team_id' => $teams[0]->id, 'away_team_id' => $teams[1]->id, 'season' => $season,
                'status' => 'STATUS_FINAL', 'home_score' => 80, 'away_score' => 70,
            ]);
            $prediction = Prediction::factory()->create([
                'game_id' => $game->id, 'predicted_spread' => 7.5, 'predicted_total' => 148,
                'vegas_spread' => $season === 2026 ? 4.49 : -4.5, 'actual_spread' => 10, 'actual_total' => 150,
                'spread_error' => 2.5, 'total_error' => 2, 'graded_at' => now()->subDay(), 'winner_correct' => true,
                'ats_pick_side' => $i % 2 ? 'home' : 'away', 'ats_pick_result' => $i % 2 ? 'win' : 'loss',
                'ats_pick_edge' => $i / 10,
            ]);
            if ($evaluated) {
                app(PredictionEvaluationRecorder::class)->record($prediction, $game, 'cbb', 10, 150);
                $existing[] = $game->id;
            } else {
                $missing[] = $game->id;
            }
        }
    }

    $grades = fn () => Prediction::orderBy('id')->get(['id', 'winner_correct', 'ats_pick_side', 'ats_pick_result', 'ats_pick_edge'])->toArray();
    $before = $grades();
    expect($before)->toHaveCount(202)->and(PredictionEvaluation::count())->toBe(148);
    foreach ($missing as $id) {
        expect($grader->executeForGame($id)['graded'])->toBe(1);
    }
    expect(PredictionEvaluation::count())->toBe(202)->and($grades())->toBe($before);
    foreach (array_chunk($existing, 100) as $ids) {
        expect($grader->repairForGameIds($ids)['graded'])->toBe(count($ids));
    }
    expect($grades())->toBe($before)
        ->and(PredictionEvaluation::where('market_comparison->ats_grade_status', 'preserved_unverified')->count())->toBe(202)
        ->and(PredictionEvaluation::whereNotNull('market_comparison->bookmaker_home_spread')->count())->toBe(0)
        ->and(LegacyPredictionGradeRevision::where('evidence_kind', 'imported_legacy_baseline')->count())->toBe(202);
    foreach (array_chunk([...$missing, ...$existing], 100) as $ids) {
        expect($grader->repairForGameIds($ids)['graded'])->toBe(0);
    }
    expect(LegacyPredictionGradeRevision::count())->toBe(404);
});

it('keeps an unverified historical push separate from the corrected winner and score errors', function () {
    $game = Game::factory()->create(['status' => 'STATUS_FINAL', 'home_score' => 68, 'away_score' => 70]);
    $prediction = Prediction::factory()->create([
        'game_id' => $game->id, 'graded_at' => now()->subDay(), 'predicted_spread' => 7.5, 'predicted_total' => 148,
        'actual_spread' => 10, 'actual_total' => 150, 'winner_correct' => true, 'vegas_spread' => -10,
        'ats_pick_result' => 'push', 'ats_pick_side' => 'away', 'ats_pick_edge' => 2.5,
    ]);
    $grader = app(GradePredictions::class);
    expect($grader->executeForGame($game->id)['graded'])->toBe(1);
    $prediction->refresh();
    expect($prediction->winner_correct)->toBeFalse()
        ->and((float) $prediction->spread_error)->toBe(9.5)
        ->and((float) $prediction->total_error)->toBe(10.0)
        ->and($prediction->ats_pick_result)->toBe('push')
        ->and($prediction->ats_pick_side)->toBe('away')
        ->and((float) $prediction->ats_pick_edge)->toBe(2.5)
        ->and(PredictionEvaluation::sole()->market_comparison['ats_grade_status'])->toBe('preserved_unverified')
        ->and($grader->executeForGame($game->id)['graded'])->toBe(0);
});
