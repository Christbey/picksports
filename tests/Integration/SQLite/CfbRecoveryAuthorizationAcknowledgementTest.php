<?php

use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Models\CfbFinalStartRecoveryRecord;
use App\Services\CFB\Elo\CfbFinalStartMutationPreview;
use App\Services\CFB\Elo\CfbFinalStartObservation;
use App\Services\CFB\Elo\CfbFinalStartRecoveryAuthorizations;
use App\Services\CFB\Elo\CfbFinalStartRecoveryPlanner;
use App\Services\CFB\Predictions\CfbCalculationReleaseRegistrar;
use App\Services\ESPN\CFB\EspnService;
use App\Services\Predictions\CanonicalPayloadHasher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\StandaloneEloTestCase;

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

function ackAuthorizationExpectation(): array
{
    config(['app.code_version' => str_repeat('a', 40)]);
    $release = app(CfbCalculationReleaseRegistrar::class)->register('1.11.2', true,
        'synthetic-existing-release-owner', 'Synthetic existing prospective release.', publicId: strtolower((string) Str::ulid()));

    return ['release_public_id' => $release->public_id, 'configuration_hash' => $release->configuration_hash,
        'code_revision' => $release->code_revision,
        'write_target_fingerprint' => $release->metadata['cfb_elo_execution']['write_target_fingerprint'],
        'ledger_configuration_hash' => $release->metadata['cfb_elo_execution']['ledger_configuration_hash']];
}

it('refuses an authorization insert whose physical acknowledgement was substituted', function (string $fault): void {
    $expected = ackAuthorizationExpectation();
    $this->provider->shouldReceive('getGame')->once()->with('9001')->andReturn($this->payload);
    $plan = $this->planner->fetchPlan([$this->game->id], true);
    $preview = app(CfbFinalStartMutationPreview::class)->build($plan, $plan['plan_hash']);
    $before = ($this->rows)();
    $releases = DB::table('calculation_releases')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    $mysql = DB::connection()->getDriverName() === 'mysql';
    $assignment = $fault === 'created_at'
        ? "created_at_utc = '2000-01-01 00:00:00.000000'"
        : ($mysql ? "payload = JSON_OBJECT('bad', REPEAT('x', 524289))" : "payload = '{\"bad\":\"' || replace(hex(zeroblob(262145)), '0', 'x') || '\"}'");
    $sql = $mysql
        ? "CREATE TRIGGER cfb_authorization_ack_substitute BEFORE INSERT ON cfb_final_start_recovery_records FOR EACH ROW BEGIN IF NEW.record_kind = 'authorization' THEN SET NEW.{$assignment}; END IF; END"
        : "CREATE TRIGGER cfb_authorization_ack_substitute AFTER INSERT ON cfb_final_start_recovery_records WHEN NEW.record_kind = 'authorization' BEGIN UPDATE cfb_final_start_recovery_records SET {$assignment} WHERE id = NEW.id; END";
    DB::unprepared($sql);
    try {
        expect(fn () => app(CfbFinalStartRecoveryAuthorizations::class)->authorize($preview, $preview['preview_hash'], $expected,
            'synthetic-reviewer', 'Refuse a substituted physical authorization acknowledgement.'))->toThrow(EloAdmissionRefused::class);
        expect(CfbFinalStartRecoveryRecord::count())->toBe(0)->and(($this->rows)())->toBe($before)
            ->and(DB::table('calculation_releases')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all())->toBe($releases)
            ->and(DB::transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
    } finally {
        DB::unprepared('DROP TRIGGER cfb_authorization_ack_substitute');
    }
})->with(['created_at', 'oversized_payload']);
