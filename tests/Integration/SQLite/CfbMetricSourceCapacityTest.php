<?php

use App\Actions\CFB\CalculateTeamMetrics;
use App\Models\CFB\Team;
use App\Services\CollegeFootballData\CollegeFootballDataService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

it('measures the legacy metric allocation lower bound at the retained production shaped cardinalities', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-02T12:00:00Z'));
    Http::preventStrayRequests();
    config(['app.code_version' => str_repeat('a', 40), 'services.collegefootballdata.api_key' => 'synthetic-metric-provider-key']);
    $insert = function (string $table, int $count, Closure $row): void {
        for ($start = 1; $start <= $count; $start += 200) {
            $batch = [];
            for ($id = $start; $id <= min($count, $start + 199); $id++) {
                $batch[] = $row($id);
            }
            DB::table($table)->insert($batch);
        }
    };
    $insert('cfb_teams', 818, fn (int $id) => ['id' => $id, 'espn_id' => (string) (100000 + $id),
        'abbreviation' => 'T'.$id, 'school' => 'Synthetic '.$id, 'division' => 'FBS',
        'elo_rating' => 1500, 'cfbd_team_id' => $id === 1 ? 1001 : null]);
    $insert('cfb_team_season_affiliations', 4903, fn (int $id) => [
        'team_id' => (int) ceil($id / 6), 'season' => 2021 + (($id - 1) % 6),
        'subdivision' => 'FBS', 'source' => 'synthetic_capacity',
    ]);
    $teams = fn (int $game) => $game === 1 ? [1, 2] : [3 + (($game * 2) % 814), 3 + (($game * 2 + 1) % 814)];
    $insert('cfb_games', 7040, fn (int $id) => ['id' => $id, 'espn_event_id' => (string) (200000 + $id),
        'season' => $id === 1 ? 2026 : 2025, 'week' => 1, 'season_type' => 'regular',
        'game_date' => $id === 1 ? '2026-09-01' : '2025-09-01', 'game_time' => '18:00:00',
        'home_team_id' => $teams($id)[0], 'away_team_id' => $teams($id)[1],
        'home_score' => 31, 'away_score' => 17, 'status' => $id <= 4654 ? 'STATUS_FINAL' : 'STATUS_SCHEDULED']);
    // Imported legacy-shaped rows are allocation fixtures, not calculated/approved prospective evidence.
    $insert('cfb_elo_ratings', 9308, function (int $id) use ($teams): array {
        $game = (int) ceil($id / 2);

        return ['team_id' => $teams($game)[($id - 1) % 2], 'game_id' => $game,
            'season' => $game === 1 ? 2026 : 2025, 'week' => 1, 'season_type' => 'regular',
            'date' => $game === 1 ? '2026-09-01' : '2025-09-01', 'elo_before' => 1500,
            'elo_rating' => 1500, 'elo_change' => 0, 'model_version' => 'cfb-elo-2.0.1', 'active_slot' => 1];
    });
    foreach ([[1, 'home'], [2, 'away']] as [$team, $side]) {
        DB::table('cfb_team_stats')->insert(['game_id' => 1, 'team_id' => $team, 'team_type' => $side,
            'total_yards' => 350, 'passing_yards' => 200, 'rushing_yards' => 150, 'interceptions' => 0, 'fumbles_lost' => 0]);
    }
    foreach (['cfb_games' => 7040, 'cfb_elo_ratings' => 9308, 'cfb_teams' => 818, 'cfb_team_season_affiliations' => 4903] as $table => $count) {
        expect(DB::table($table)->count())->toBe($count);
    }
    $provider = Mockery::mock(CollegeFootballDataService::class);
    $provider->shouldReceive('getWepaTeamSeason')->with(2026)->once()->andReturn([]);
    $provider->shouldReceive('getAdvancedTeamSeasonStats')->with(2026, null, null, true)->once()->andReturn([]);
    app()->instance(CollegeFootballDataService::class, $provider);
    $team = Team::findOrFail(1);
    gc_collect_cycles();
    memory_reset_peak_usage();
    $start = hrtime(true);
    $metric = app(CalculateTeamMetrics::class)->execute($team, 2026);
    $measurement = ['scope' => 'synthetic_sqlite_legacy_cardinality_allocation_lower_bound',
        'games' => 7040, 'active_history' => 9308, 'teams' => 818, 'affiliations' => 4903,
        'initializations' => 0, 'memory_limit' => ini_get('memory_limit'),
        'peak_allocated_bytes' => memory_get_peak_usage(true), 'peak_used_bytes' => memory_get_peak_usage(false),
        'elapsed_seconds' => (hrtime(true) - $start) / 1e9];
    fwrite(STDOUT, 'METRIC_CAPACITY '.json_encode($measurement, JSON_THROW_ON_ERROR).PHP_EOL);
    expect($metric)->not->toBeNull()->and($metric->fresh()->wins)->toBe(1)
        ->and((float) $metric->fresh()->net_rating)->toBe(14.0)->and(DB::connection()->transactionLevel())->toBe(0);
    $this->travelBack();
});
