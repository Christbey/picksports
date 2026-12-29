<?php

use App\Actions\CBB\GradePredictions;
use App\Models\CBB\Game;
use App\Models\CBB\Prediction;
use App\Models\CBB\Team;
use App\Models\PredictionEvaluation;

uses()->group('cbb');

it('stores ats grading fields using a verified bookmaker spread snapshot', function () {
    $game = Game::factory()->create(['home_team_id' => Team::factory(), 'away_team_id' => Team::factory(),
        'season' => 2026,
        'status' => 'STATUS_FINAL',
        'home_score' => 80,
        'away_score' => 70,
    ]);

    $prediction = Prediction::query()->create([
        'game_id' => $game->id,
        'predicted_spread' => 7.5,
        'predicted_total' => 148.0,
        'win_probability' => 0.72,
        'confidence_score' => 72.0,
        'vegas_spread' => -4.5,
        'model_metadata' => ['market_context' => ['bookmaker_spread' => [
            'bookmaker' => 'draftkings',
            'market' => 'spreads',
            'convention' => 'bookmaker_home_line_negative_favorite',
            'game_id' => $game->id,
            'home_team_id' => $game->home_team_id,
            'away_team_id' => $game->away_team_id,
            'home_line' => -4.5,
            'away_line' => 4.5,
        ]]],
    ]);

    $results = app(GradePredictions::class)->executeForGame($game->id);

    $prediction->refresh();

    expect($results['graded'])->toBe(1)
        ->and((float) $prediction->actual_spread)->toBe(10.0)
        ->and($prediction->ats_pick_side)->toBe('home')
        ->and($prediction->ats_pick_result)->toBe('win')
        ->and((float) $prediction->ats_pick_edge)->toBe(3.0);
});

it('withholds ATS for all 130 audited forecasts while grading winners independently', function () {
    $rows = file(base_path('tests/Fixtures/CBB/ats-lines.csv'), FILE_IGNORE_NEW_LINES);
    array_shift($rows);
    $counts = [];
    $grader = app(GradePredictions::class);
    foreach ($rows as $row) {
        [$id, $gameId, $line, $margin, $classification, $home, $away] = explode(',', $row);
        $counts[$classification] = ($counts[$classification] ?? 0) + 1;
        // Simulate verified finals, including a future score repair for prediction 2132.
        $game = Game::factory()->create(['home_team_id' => Team::factory(), 'away_team_id' => Team::factory(),
            'id' => $gameId, 'season' => 2026, 'status' => 'STATUS_FINAL',
            'home_score' => $home, 'away_score' => $away,
        ]);
        $prediction = Prediction::factory()->create([
            'id' => $id, 'game_id' => $game->id, 'predicted_spread' => $margin,
            'vegas_spread' => $line, 'graded_at' => null,
            'model_metadata' => ['market_context' => ['vegas_spread' => $line, 'available_markets' => ['spreads']]],
        ]);
        $grader->executeForGame($game->id);
        $prediction->refresh();
        expect($prediction->ats_pick_side)->toBeNull()
            ->and($prediction->ats_pick_result)->toBeNull()
            ->and($prediction->ats_pick_edge)->toBeNull()
            ->and($prediction->winner_correct)->toBe(($home > $away && $margin > 0) || ($home < $away && $margin < 0))
            ->and($grader->executeForGame($game->id)['graded'])->toBe(0);
    }
    expect($counts)->toEqual(['Synthetic supported' => 92, 'Unverified source' => 38])
        ->and(PredictionEvaluation::whereNotNull('market_comparison->bookmaker_home_spread')->count())->toBe(0);
});

it('rejects unsupported or inconsistent frozen quotes even for standard half points', function (array $override) {
    $game = Game::factory()->create(['home_team_id' => Team::factory(), 'away_team_id' => Team::factory(), 'status' => 'STATUS_FINAL', 'home_score' => 70, 'away_score' => 75]);
    $snapshot = [
        'bookmaker' => 'draftkings', 'market' => 'spreads',
        'convention' => 'bookmaker_home_line_negative_favorite',
        'game_id' => $game->id, 'home_team_id' => $game->home_team_id, 'away_team_id' => $game->away_team_id,
        'home_line' => -4.5, 'away_line' => 4.5,
        ...$override,
    ];
    $prediction = Prediction::factory()->create([
        'game_id' => $game->id, 'predicted_spread' => -1, 'vegas_spread' => -4.5,
        'model_metadata' => ['market_context' => ['bookmaker_spread' => $snapshot]],
        'graded_at' => null, 'ats_pick_result' => 'loss', 'ats_pick_side' => 'home', 'ats_pick_edge' => 1,
    ]);
    app(GradePredictions::class)->executeForGame($game->id);
    expect($prediction->refresh()->winner_correct)->toBeTrue()
        ->and($prediction->ats_pick_result)->toBeNull()
        ->and($prediction->ats_pick_side)->toBeNull()
        ->and($prediction->ats_pick_edge)->toBeNull();
})->with([
    'moneyline' => [['market' => 'h2h']],
    'synthetic margin' => [['convention' => 'home_margin_positive_home']],
    'missing bookmaker' => [['bookmaker' => null]],
    'changed home team' => [['home_team_id' => 0]],
    'different game' => [['game_id' => 0]],
    'missing opposite quote' => [['away_line' => null]],
    'inconsistent pair' => [['away_line' => 5]],
    'different line' => [['home_line' => -5, 'away_line' => 5]],
]);

it('regrades corrected final scores without changing the stored forecast', function (): void {
    $game = Game::factory()->create(['season' => 2027, 'status' => 'STATUS_FINAL', 'home_score' => 80, 'away_score' => 70]);
    $prediction = Prediction::factory()->create(['game_id' => $game->id, 'predicted_spread' => 7.5, 'predicted_total' => 148.0]);
    app(GradePredictions::class)->executeForGame($game->id);
    $game->update(['home_score' => 68, 'away_score' => 70]);
    $result = app(GradePredictions::class)->executeForGame($game->id);
    $prediction->refresh();
    expect($result['graded'])->toBe(1)->and((float) $prediction->actual_spread)->toBe(-2.0)
        ->and((float) $prediction->predicted_spread)->toBe(7.5)
        ->and($prediction->winner_correct)->toBeFalse();
    expect(app(GradePredictions::class)->executeForGame($game->id)['graded'])->toBe(0);
});
