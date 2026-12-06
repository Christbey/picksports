<?php

use App\Models\NFL\Game;
use App\Models\NFL\Prediction;
use App\Models\NFL\Team;
use Illuminate\Support\Facades\Artisan;

uses()->group('sports', 'nfl', 'commands');

it('reports nfl epa calibration using the winner correct column', function () {
    $home = Team::factory()->create();
    $away = Team::factory()->create();
    $game = Game::factory()->create([
        'season' => 2026,
        'status' => 'STATUS_FINAL',
        'home_team_id' => $home->id,
        'away_team_id' => $away->id,
        'home_score' => 27,
        'away_score' => 20,
    ]);

    Prediction::factory()->create([
        'game_id' => $game->id,
        'predicted_spread' => 4.0,
        'actual_spread' => 7.0,
        'predicted_total' => 44.0,
        'actual_total' => 47.0,
        'winner_correct' => true,
        'graded_at' => now(),
        'model_metadata' => [
            'true_epa' => ['true_epa_applied' => true],
        ],
    ]);

    $this->artisan('sports:report-epa-blend-calibration', [
        'sport' => 'nfl',
        '--season' => 2026,
    ])
        ->expectsOutputToContain('NFL EPA Blend Calibration Report')
        ->expectsOutputToContain('Total graded predictions: 1')
        ->expectsOutputToContain('100.00')
        ->assertSuccessful();
});

it('labels the legacy NBA EPA experiment independently of canonical reader selection', function (bool $canonicalReads) {
    config()->set('prediction_lifecycle.canonical_reads.nba', $canonicalReads);
    $game = App\Models\NBA\Game::factory()->create([
        'season' => 2027,
        'home_team_id' => App\Models\NBA\Team::factory(),
        'away_team_id' => App\Models\NBA\Team::factory(),
        'status' => 'STATUS_FINAL',
    ]);
    App\Models\NBA\Prediction::factory()->create([
        'game_id' => $game->id,
        'predicted_spread' => 4,
        'actual_spread' => 7,
        'predicted_total' => 220,
        'actual_total' => 224,
        'winner_correct' => true,
        'graded_at' => now(),
        'model_metadata' => ['true_epa' => ['true_epa_applied' => true]],
    ]);

    expect(Artisan::call('sports:report-epa-blend-calibration', ['sport' => 'nba', '--season' => 2027, '--forecast-source' => 'legacy']))->toBe(0);
    expect(Artisan::output())->toContain(
        'Forecast source: legacy',
        'Total graded predictions: 1',
        '3.000',
        '4.000',
        '100.00',
    );
})->with([false, true]);

it('identifies the legacy source even when no EPA experiment rows exist', function () {
    config()->set('prediction_lifecycle.canonical_reads.nba', true);
    $this->artisan('sports:report-epa-blend-calibration', ['sport' => 'nba', '--season' => 2027, '--forecast-source' => 'legacy'])
        ->expectsOutputToContain('Forecast source: legacy')
        ->expectsOutputToContain('No graded predictions found')
        ->assertSuccessful();
});
