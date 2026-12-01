<?php

use App\Actions\CFB\CalculateTeamMetrics;
use App\Models\CFB\Team;
use App\Services\CFB\Elo\EloRebuildService;
use App\Services\CFB\Predictions\CfbCalculationReleaseRegistrar;
use App\Services\CollegeFootballData\CollegeFootballDataService;
use App\Support\CFB\CfbGameStart;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

it('measures the prospective metric cohort after genuine approved rebuild at production shaped cardinalities', function (): void {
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
        'team_id' => (int) ceil($id / 6), 'season' => [2025, 2026, 2021, 2022, 2023, 2024][($id - 1) % 6],
        'subdivision' => 'FBS', 'source' => 'synthetic_capacity',
    ]);
    $teams = fn (int $game) => $game === 1 ? [1, 2] : [3 + (($game * 2) % 814), 3 + (($game * 2 + 1) % 814)];
    $clock = fn (int $id) => $id === 1 ? CarbonImmutable::parse('2026-09-01T18:00:00Z') : CarbonImmutable::parse('2025-09-01T00:00:00Z')->addMinutes($id);
    $insert('cfb_games', 7040, fn (int $id) => ['id' => $id, 'espn_event_id' => (string) (200000 + $id),
        'season' => $id === 1 ? 2026 : 2025, 'week' => 1, 'season_type' => 'regular',
        'game_date' => $clock($id)->toDateString(), 'game_time' => $clock($id)->format('H:i:s'),
        'kickoff_observation' => json_encode(CfbGameStart::observation($clock($id)->toIso8601String(), [], 'espn_verified_summary', (string) (200000 + $id)), JSON_THROW_ON_ERROR),
        'home_team_id' => $teams($id)[0], 'away_team_id' => $teams($id)[1],
        'home_score' => 31, 'away_score' => 17, 'status' => $id <= 4654 ? 'STATUS_FINAL' : 'STATUS_SCHEDULED']);
    foreach ([[1, 'home'], [2, 'away']] as [$team, $side]) {
        DB::table('cfb_team_stats')->insert(['game_id' => 1, 'team_id' => $team, 'team_type' => $side,
            'total_yards' => 350, 'passing_yards' => 200, 'rushing_yards' => 150, 'interceptions' => 0, 'fumbles_lost' => 0]);
    }
    $setupStart = hrtime(true);
    app(CfbCalculationReleaseRegistrar::class)->register('1.11.2', true, 'synthetic-capacity-owner',
        'Synthetic prospective capacity verification only.', publicId: strtolower((string) Str::ulid()));
    fwrite(STDOUT, 'PROSPECTIVE_CAPACITY_STAGE build_begin'.PHP_EOL);
    $id = app(EloRebuildService::class)->build()['id'];
    fwrite(STDOUT, 'PROSPECTIVE_CAPACITY_STAGE activate_begin'.PHP_EOL);
    app(EloRebuildService::class)->activate($id);
    fwrite(STDOUT, 'PROSPECTIVE_CAPACITY_STAGE activated'.PHP_EOL);
    $setupSeconds = (hrtime(true) - $setupStart) / 1e9;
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
    $measurement = ['scope' => 'synthetic_sqlite_genuine_prospective_rebuild_metric_cohort',
        'games' => 7040, 'active_history' => 9308, 'teams' => 818, 'affiliations' => 4903,
        'initializations' => DB::table('cfb_elo_season_initializations')->where('active_slot', 1)->count(),
        'genuine_build_activate_seconds' => $setupSeconds, 'memory_limit' => ini_get('memory_limit'),
        'peak_allocated_bytes' => memory_get_peak_usage(true), 'peak_used_bytes' => memory_get_peak_usage(false),
        'elapsed_seconds' => (hrtime(true) - $start) / 1e9];
    fwrite(STDOUT, 'METRIC_CAPACITY '.json_encode($measurement, JSON_THROW_ON_ERROR).PHP_EOL);
    expect($metric)->not->toBeNull()->and($metric->fresh()->wins)->toBe(1)
        ->and((float) $metric->fresh()->net_rating)->toBe(14.0)->and(DB::connection()->transactionLevel())->toBe(0);
    $this->travelBack();
});
