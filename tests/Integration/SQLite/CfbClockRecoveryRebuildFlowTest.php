<?php

use App\Actions\CFB\CalculateElo;
use App\Actions\CFB\GenerateCanonicalPrediction;
use App\Models\CanonicalPrediction;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Models\CFB\TeamMetric;
use App\Models\CFB\TeamSeasonAffiliation;
use App\Models\CFB\TeamStat;
use App\Models\CfbFinalStartRecoveryRecord;
use App\Models\SportEvent;
use App\Services\CFB\Elo\CfbFinalStartMutationPreview;
use App\Services\CFB\Elo\CfbFinalStartObservation;
use App\Services\CFB\Elo\CfbFinalStartRecoveryAuthorizations;
use App\Services\CFB\Elo\CfbFinalStartRecoveryPlanner;
use App\Services\CFB\Elo\EloRebuildService;
use App\Services\CFB\Predictions\CfbCalculationReleaseRegistrar;
use App\Services\CollegeFootballData\CollegeFootballDataService;
use App\Services\ESPN\CFB\EspnService;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Support\CFB\CfbGameStart;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\StandaloneEloTestCase;
use Tests\Support\ObservedCfbGameFixture;

uses(StandaloneEloTestCase::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-02T14:00:00Z'));
    Http::preventStrayRequests();
    Queue::fake();
    $home = Team::factory()->create(['espn_id' => '100']);
    $away = Team::factory()->create(['espn_id' => '200']);
    $this->game = Game::factory()->create(['espn_event_id' => '9001', 'season' => 2026, 'status' => 'STATUS_FINAL',
        'home_team_id' => $home->id, 'away_team_id' => $away->id, 'home_score' => 0, 'away_score' => 3,
        'game_date' => '2026-09-01', 'game_time' => '12:00:00', 'kickoff_observation' => null]);
    $this->provider = Mockery::mock(EspnService::class)->makePartial();
    $hasher = new CanonicalPayloadHasher;
    $this->planner = new CfbFinalStartRecoveryPlanner($this->provider, new CfbFinalStartObservation($hasher), $hasher);
    $this->payload = ['header' => ['id' => '9001', 'season' => ['year' => 2026], 'competitions' => [[
        'date' => '2026-09-01T12:00:00Z', 'dateValid' => true, 'timeValid' => true,
        'status' => ['type' => ['name' => 'STATUS_FINAL', 'completed' => true]],
        'competitors' => [['homeAway' => 'home', 'team' => ['id' => '100'], 'score' => '0'],
            ['homeAway' => 'away', 'team' => ['id' => '200'], 'score' => '3']],
    ]]]];
    $this->rows = fn () => [
        'game' => (array) DB::table('cfb_games')->where('id', $this->game->id)->first(),
        'teams' => DB::table('cfb_teams')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        'history' => DB::table('cfb_elo_ratings')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
    ];
});

function flowAuthorizationExpectation(): array
{
    config(['app.code_version' => str_repeat('a', 40)]);
    $release = app(CfbCalculationReleaseRegistrar::class)->register('1.11.2', true,
        'synthetic-existing-release-owner', 'Synthetic existing prospective release.', publicId: strtolower((string) Str::ulid()));

    return ['release_public_id' => $release->public_id, 'configuration_hash' => $release->configuration_hash,
        'code_revision' => $release->code_revision,
        'write_target_fingerprint' => $release->metadata['cfb_elo_execution']['write_target_fingerprint'],
        'ledger_configuration_hash' => $release->metadata['cfb_elo_execution']['ledger_configuration_hash']];
}

function flowAuthorizedFixture(object $test): array
{
    $expected = flowAuthorizationExpectation();
    $event = SportEvent::factory()->create(['sport' => 'cfb', 'starts_at' => '2026-08-31 11:00:00']);
    $test->game->update(['sport_event_id' => $event->id, 'game_date' => '2026-08-31', 'game_time' => '11:00:00']);
    $test->provider->shouldReceive('getGame')->once()->with('9001')->andReturn($test->payload);
    $plan = $test->planner->fetchPlan([$test->game->id], true);
    $preview = app(CfbFinalStartMutationPreview::class)->build($plan, $plan['plan_hash']);
    $auth = app(CfbFinalStartRecoveryAuthorizations::class)->authorize($preview,
        $preview['preview_hash'], $expected, 'synthetic-independent-reviewer', 'Reviewed synthetic source clocks.');

    return [$auth, $event, $preview];
}

function flowDocuments(array $documents, Closure $operation): mixed
{
    $directory = realpath(sys_get_temp_dir()).'/cfb-operator-'.bin2hex(random_bytes(12));
    if (! mkdir($directory, 0700) || ! chmod($directory, 0700)) {
        throw new RuntimeException('Synthetic private directory unavailable.');
    }
    $paths = [];
    try {
        foreach ($documents as $name => $document) {
            $path = $directory.'/'.$name.'.json';
            file_put_contents($path, app(CanonicalPayloadHasher::class)->encode($document));
            chmod($path, 0600);
            $paths[$name] = $path;
        }

        return $operation($paths, $directory);
    } finally {
        foreach (glob($directory.'/*') as $path) {
            unlink($path);
        }
        rmdir($directory);
    }
}

function flowPrepareTeams(object $test): void
{
    $test->game->forceFill(['season_type' => 'regular', 'week' => 1, 'neutral_site' => false])->saveQuietly();
    foreach ([$test->game->home_team_id, $test->game->away_team_id] as $id) {
        Team::where('id', $id)->update(['elo_rating' => 1500, 'division' => 'FBS', 'cfbd_team_id' => $id === $test->game->home_team_id ? 1001 : 1002]);
        TeamSeasonAffiliation::create(['team_id' => $id, 'season' => 2026,
            'subdivision' => 'FBS', 'conference' => 'Synthetic', 'source' => 'cfbd_fbs_membership']);
        TeamStat::create(['team_id' => $id, 'game_id' => $test->game->id,
            'team_type' => $id === $test->game->home_team_id ? 'home' : 'away',
            'total_yards' => 350, 'passing_yards' => 200, 'rushing_yards' => 150, 'interceptions' => 0, 'fumbles_lost' => 0]);
    }
}

function flowApplyOptions(array $auth): array
{
    return ['operation' => 'apply', '--authorization-id' => (string) $auth['id'], '--authorization-hash' => $auth['record_hash'],
        '--actor' => 'synthetic-flow-executor', '--reason' => 'Explicit synthetic clock apply before separate rebuild.'];
}

it('runs clock apply explicit rebuild activation metrics and a future canonical forecast through their real owners', function (): void {
    flowPrepareTeams($this);
    [$auth] = flowAuthorizedFixture($this);
    $teamsBefore = DB::table('cfb_teams')->orderBy('id')->pluck('elo_rating', 'id')->all();
    $this->artisan('cfb:final-start-recovery', flowApplyOptions($auth))->assertExitCode(0);
    expect(DB::table('cfb_elo_ratings')->count())->toBe(0)->and(DB::table('cfb_team_metrics')->count())->toBe(0)
        ->and(DB::table('cfb_teams')->orderBy('id')->pluck('elo_rating', 'id')->all())->toBe($teamsBefore)
        ->and(CfbGameStart::for($this->game->fresh()))->toBeNull();
    $this->artisan('cfb:rebuild-elo')->assertExitCode(0);
    $candidate = DB::table('cfb_elo_rebuilds')->sole();
    expect($candidate->status)->toBe('candidate')->and($candidate->model_version)->toBe('cfb-elo-2.0.3')
        ->and(DB::table('cfb_elo_ratings')->count())->toBe(0)
        ->and(DB::table('cfb_teams')->orderBy('id')->pluck('elo_rating', 'id')->all())->toBe($teamsBefore);
    $this->artisan('cfb:rebuild-elo', ['--activate' => (string) $candidate->id])->assertExitCode(0);
    expect(DB::table('cfb_elo_rebuilds')->where('id', $candidate->id)->value('status'))->toBe('active')
        ->and(DB::table('cfb_elo_ratings')->where('active_slot', 1)->count())->toBe(2)
        ->and(DB::table('cfb_elo_ratings')->pluck('model_version')->unique()->all())->toBe(['cfb-elo-2.0.3']);
    app(EloRebuildService::class)->assertActiveHistoryCurrent();
    expect(app(CalculateElo::class)->execute($this->game->fresh())['skipped'])->toBeTrue();
    config(['services.collegefootballdata.api_key' => 'synthetic-flow-provider-key']);
    $provider = Mockery::mock(CollegeFootballDataService::class);
    foreach (['getWepaTeamSeason', 'getAdvancedTeamSeasonStats'] as $method) {
        $provider->shouldReceive($method)->atLeast()->once()->andReturnUsing(function (): array {
            expect(DB::transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();

            return [];
        });
    }
    app()->instance(CollegeFootballDataService::class, $provider);
    $this->artisan('cfb:calculate-team-metrics', ['--season' => 2026, '--team-ids' => $this->game->home_team_id.','.$this->game->away_team_id])->assertExitCode(0);
    $homeMetric = TeamMetric::where('team_id', $this->game->home_team_id)->where('season', 2026)->sole();
    $awayMetric = TeamMetric::where('team_id', $this->game->away_team_id)->where('season', 2026)->sole();
    expect($homeMetric->losses)->toBe(1)->and($awayMetric->wins)->toBe(1)
        ->and((float) $homeMetric->net_rating)->toBe(-3.0)->and((float) $awayMetric->net_rating)->toBe(3.0);
    $futureEvent = SportEvent::factory()->create(['sport' => 'cfb', 'season' => 2026, 'starts_at' => now()->addDay(), 'status' => 'scheduled']);
    $future = Game::factory()->create(['sport_event_id' => $futureEvent->id, 'espn_event_id' => '9002', 'season' => 2026, 'week' => 2,
        'season_type' => 'regular', 'home_team_id' => $this->game->home_team_id, 'away_team_id' => $this->game->away_team_id,
        'status' => 'STATUS_SCHEDULED', 'home_score' => null, 'away_score' => null]);
    ObservedCfbGameFixture::observe($future, $futureEvent->starts_at);
    $prediction = app(GenerateCanonicalPrediction::class)->execute($future->fresh(), true, 'synthetic_recovery_flow');
    $prediction->load('calculationRun.inputSnapshot');
    expect($prediction->publication_state)->toBe('published')->and($prediction->calculationRun->status)->toBe('succeeded')
        ->and(data_get($prediction->calculationRun->inputSnapshot->inputs, 'home.elo_evidence.model_version'))->toBe('cfb-elo-2.0.3')
        ->and(data_get($prediction->calculationRun->inputSnapshot->inputs, 'home.elo_evidence.source_kind'))->toBe('retrospective_rebuild')
        ->and(data_get($prediction->calculationRun->inputSnapshot->inputs, 'home.elo_evidence.qualified'))->toBeTrue()
        ->and(CfbFinalStartRecoveryRecord::where('record_kind', 'applied')->count())->toBe(1)
        ->and(DB::transactionLevel())->toBe(0);
});

it('holds rebuild activation after a later source correction without undoing its clock audit', function (): void {
    flowPrepareTeams($this);
    [$auth] = flowAuthorizedFixture($this);
    $this->artisan('cfb:final-start-recovery', flowApplyOptions($auth))->assertExitCode(0);
    $this->artisan('cfb:rebuild-elo')->assertExitCode(0);
    $candidate = (array) DB::table('cfb_elo_rebuilds')->sole();
    $audit = DB::table('cfb_final_start_recovery_records')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    DB::table('cfb_games')->where('id', $this->game->id)->update(['home_score' => 7]);
    $corrected = (array) DB::table('cfb_games')->where('id', $this->game->id)->first();
    $this->artisan('cfb:rebuild-elo', ['--activate' => (string) $candidate['id']])->assertExitCode(1);
    expect((array) DB::table('cfb_elo_rebuilds')->where('id', $candidate['id'])->first())->toBe($candidate)
        ->and(DB::table('cfb_elo_ratings')->count())->toBe(0)
        ->and((array) DB::table('cfb_games')->where('id', $this->game->id)->first())->toBe($corrected)
        ->and(DB::table('cfb_final_start_recovery_records')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all())->toBe($audit)
        ->and(CanonicalPrediction::count())->toBe(0)
        ->and(DB::transactionLevel())->toBe(0);
});
