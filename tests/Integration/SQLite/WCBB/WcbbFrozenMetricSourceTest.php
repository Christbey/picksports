<?php

use App\Application\Predictions\Data\CalculationReleaseData;
use App\Models\SportEvent;
use App\Models\WCBB\Game;
use App\Models\WCBB\Team;
use App\Models\WCBB\TeamMetric;
use App\Services\WCBB\Predictions\WcbbCalculationReleaseRegistrar;
use App\Services\WCBB\Predictions\WcbbInputSnapshotBuilder;
use App\Services\WCBB\Predictions\WcbbPregameInputReadiness;
use Carbon\CarbonImmutable;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

it('keeps source priming and readiness under the frozen analytics season filters after ambient drift', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-17T12:00:00Z'));
    config(['wcbb.season.analytics_types' => [2]]);
    [$home, $away] = Team::factory()->count(2)->create(['elo_rating' => 1500])->all();
    foreach ([$home, $away] as $team) {
        foreach ([2027, 2026] as $season) {
            TeamMetric::query()->create(['team_id' => $team->id, 'season' => $season,
                'wins' => 3, 'losses' => 2, 'offensive_efficiency' => 101, 'defensive_efficiency' => 99,
                'net_rating' => 2, 'tempo' => 70, 'calculation_date' => now()->subDay()->toDateString()]);
        }
    }
    // A known completed game with no paired source stats must remain incomplete.
    Game::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
        'season' => 2027, 'season_type' => '2', 'status' => 'STATUS_FINAL',
        'home_score' => 80, 'away_score' => 75,
        'game_date' => now()->subDay()->toDateString(), 'game_time' => '18:00:00']);
    $event = SportEvent::factory()->create(['sport' => 'wcbb', 'season' => 2027,
        'season_type' => '2', 'status' => 'STATUS_SCHEDULED', 'starts_at' => now()->addDay(), 'neutral_site' => false]);
    $tip = $event->fresh()->starts_at->utc();
    $game = Game::factory()->create(['sport_event_id' => $event->id,
        'home_team_id' => $home->id, 'away_team_id' => $away->id, 'season' => 2027, 'season_type' => '2',
        'game_date' => $tip->toDateString(), 'game_time' => $tip->toTimeString(), 'neutral_site' => false,
        'status' => 'STATUS_SCHEDULED', 'home_score' => null, 'away_score' => null]);
    $release = app(WcbbCalculationReleaseRegistrar::class)->register('1.2.0');
    config(['wcbb.season.analytics_types' => [3]]);
    try {
        $snapshot = app(WcbbInputSnapshotBuilder::class)->build($event->fresh(), CalculationReleaseData::fromModel($release));
        expect(data_get($snapshot->inputs, 'home.metrics.record_season'))->toBe(2026)
            ->and(data_get($snapshot->inputs, 'away.metrics.record_season'))->toBe(2026);
        $readiness = app(WcbbPregameInputReadiness::class)->forGames(collect([$game]), $release);
        expect((int) $readiness[$game->id]['metrics']['home']->season)->toBe(2026)
            ->and((int) $readiness[$game->id]['metrics']['away']->season)->toBe(2026)
            ->and($readiness[$game->id]['holds'])->toBe([])
            ->and(config('wcbb.season.analytics_types'))->toBe([3]);
    } finally {
        $this->travelBack();
    }
});
