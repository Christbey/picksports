<?php

use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Models\CFB\TeamSeasonAffiliation;
use App\Services\CFB\Elo\EloRebuildService;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;
use Tests\Support\ObservedCfbGameFixture;

uses(StandaloneEloTestCase::class);

it('rolls back actual legacy activation when a Team callback changes the runtime configuration', function (): void {
    [$home, $away] = Team::factory()->count(2)->create(['division' => 'FBS', 'elo_rating' => 1500])->all();
    foreach ([$home, $away] as $team) {
        TeamSeasonAffiliation::create(['team_id' => $team->id, 'season' => 2026,
            'subdivision' => 'FBS', 'conference' => 'Synthetic', 'source' => 'synthetic_config_boundary']);
    }
    $game = Game::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
        'season' => 2026, 'week' => 1, 'season_type' => 'regular', 'neutral_site' => false,
        'status' => 'STATUS_SCHEDULED', 'home_score' => 42, 'away_score' => 7]);
    $game = ObservedCfbGameFixture::observe($game, '2026-09-01T12:00:00Z');
    $game->update(['status' => 'STATUS_FINAL']);
    $rebuild = app(EloRebuildService::class);
    $candidate = $rebuild->build();
    $snapshot = static function (): array {
        $rows = [];
        foreach (['cfb_teams', 'cfb_elo_ratings', 'cfb_elo_season_initializations', 'cfb_elo_rebuilds'] as $table) {
            $rows[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }

        return $rows;
    };
    $before = $snapshot();
    $configuration = config('cfb.elo');
    $calls = 0;
    $refused = false;
    Team::updated(function () use (&$calls, $configuration): void {
        if (++$calls === 1) {
            config()->set('cfb.elo.base_k_factor', $configuration['base_k_factor'] + 1);
        }
    });
    try {
        try {
            $rebuild->activate($candidate['id']);
        } catch (EloAdmissionRefused $error) {
            $refused = $error->reason === 'cfb_elo_configuration_changed_during_operation';
        }
        expect($calls)->toBeGreaterThan(0)->and($refused)->toBeTrue()
            ->and($snapshot())->toBe($before)
            ->and(DB::connection()->transactionLevel())->toBe(0);
    } finally {
        config()->set('cfb.elo', $configuration);
        Team::flushEventListeners();
    }
});
