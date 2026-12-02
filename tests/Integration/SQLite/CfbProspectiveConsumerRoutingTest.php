<?php

use App\Actions\CFB\CalculateElo;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Models\CFB\TeamSeasonAffiliation;
use App\Services\CFB\Elo\CfbEloExecutionProfile;
use App\Services\CFB\Elo\CfbEloReceipt;
use App\Services\CFB\Elo\CfbFinalStartObservation;
use App\Services\CFB\Elo\EloRebuildService;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Support\CFB\CfbGameStart;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\StandaloneEloTestCase;
use Tests\Support\ObservedCfbGameFixture;

uses(StandaloneEloTestCase::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-02T14:00:00Z'));
    Http::preventStrayRequests();
});
afterEach(fn () => $this->travelBack());

function prospectiveConsumerFinalFixture(): array
{
    $home = Team::factory()->create(['espn_id' => '100', 'elo_rating' => 1500, 'division' => 'FBS']);
    $away = Team::factory()->create(['espn_id' => '200', 'elo_rating' => 1500, 'division' => 'FBS']);
    foreach ([$home, $away] as $team) {
        TeamSeasonAffiliation::create(['team_id' => $team->id, 'season' => 2026,
            'subdivision' => 'FBS', 'conference' => 'Synthetic', 'source' => 'synthetic_profile_control']);
    }
    $game = Game::factory()->create(['espn_event_id' => '9001', 'home_team_id' => $home->id, 'away_team_id' => $away->id,
        'season' => 2026, 'week' => 1, 'season_type' => '2', 'neutral_site' => false,
        'status' => 'STATUS_SCHEDULED', 'home_score' => 0, 'away_score' => 3]);
    $game = ObservedCfbGameFixture::observe($game, '2026-09-01T12:00:00Z');
    $game->update(['status' => 'STATUS_FINAL']);
    $source = [...$game->fresh()->getAttributes(), 'home_provider_team_id' => '100', 'away_provider_team_id' => '200'];
    $summary = ['header' => ['id' => '9001', 'season' => ['year' => 2026], 'competitions' => [[
        'date' => '2026-09-01T12:00:00Z', 'dateValid' => true, 'timeValid' => true,
        'status' => ['type' => ['name' => 'STATUS_FINAL', 'completed' => true]],
        'competitors' => [['homeAway' => 'home', 'team' => ['id' => '100'], 'score' => '0'],
            ['homeAway' => 'away', 'team' => ['id' => '200'], 'score' => '3']],
    ]]]];
    $receipt = app(CfbFinalStartObservation::class)->propose($source, $summary);
    // Fixture-only installation: this does not qualify or exercise the future owned apply command.
    expect(DB::table('cfb_games')->where('id', $game->id)->update([
        'kickoff_observation' => app(CanonicalPayloadHasher::class)->encode($receipt),
    ]))->toBe(1);

    return [$game->fresh(), $home->fresh(), $away->fresh()];
}

it('consumes late final clocks only through the explicit profile and bound participant identities while preserving pregame refusal', function (): void {
    [$game, $home, $away] = prospectiveConsumerFinalFixture();
    $old = app(CalculateElo::class);
    $next = $old->withExecutionProfile(CfbEloExecutionProfile::prospectiveFinalRecovery());
    expect(fn () => $old->observedKickoff($game))->toThrow(EloAdmissionRefused::class);
    expect(CfbGameStart::for($game))->toBeNull();
    expect(fn () => $next->observedKickoff($game))->toThrow(EloAdmissionRefused::class);
    $next->bindSourceTeams([$game], collect([$home, $away])->keyBy('id'));
    expect($next->observedKickoff($game)->toIso8601String())->toBe('2026-09-01T12:00:00+00:00');
    $fingerprint = $next->fingerprint($game);
    $game->setRawAttributes([...$game->getAttributes(), 'home_provider_team_id' => 'untrusted-caller-value'], true);
    expect($next->fingerprint($game))->toBe($fingerprint);
    $game->setRawAttributes([...$game->getAttributes(), 'away_score' => 4], true);
    expect(fn () => $next->fingerprint($game))->toThrow(EloAdmissionRefused::class);
    expect($old->executionProfile()->modelVersion)->toBe(CalculateElo::MODEL_VERSION)
        ->and(CfbGameStart::for($game))->toBeNull();
});

it('keeps new initialization and history receipts model-specific and sampled at actual publication UTC', function (): void {
    $old = app(CfbEloReceipt::class);
    $next = $old->withExecutionProfile(CfbEloExecutionProfile::prospectiveFinalRecovery());
    $initialization = $next->initialization(['team_id' => 1, 'season' => 2026, 'model_version' => 'cfb-elo-2.0.3',
        'prior_rating' => 1500, 'initial_rating' => 1500, 'regression_factor' => 0.3, 'source_rating_id' => null]);
    $history = $next->history(['team_id' => 1, 'game_id' => 1, 'season' => 2026, 'week' => 1, 'season_type' => '2',
        'date' => '2026-09-01', 'elo_before' => 1500, 'elo_rating' => 1490, 'elo_change' => -10,
        'model_version' => 'cfb-elo-2.0.3', 'result_fingerprint' => str_repeat('a', 64), 'season_initialization_id' => 1]);
    $next->requireInitialization($initialization);
    $next->requireHistory($history);
    expect($history['recorded_at_utc'])->toBe('2026-09-02 14:00:00.000000')
        ->and($initialization['recorded_at_utc'])->toBe($history['recorded_at_utc']);
    expect(fn () => $old->requireHistory($history))->toThrow(EloAdmissionRefused::class);
    expect(fn () => $old->requireInitialization($initialization))->toThrow(EloAdmissionRefused::class);
    $legacy = $old->history([...$history, 'model_version' => CalculateElo::MODEL_VERSION]);
    expect(fn () => $next->requireHistory($legacy))->toThrow(EloAdmissionRefused::class);
    expect(fn () => $next->requireHistory([...$history, 'elo_rating' => 1480]))->toThrow(EloAdmissionRefused::class);
});

it('builds a prospective candidate from current locked final evidence without changing ratings or installing history', function (): void {
    [$game, $home, $away] = prospectiveConsumerFinalFixture();
    $before = DB::table('cfb_teams')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    $old = app(EloRebuildService::class);
    expect(fn () => $old->build())->toThrow(EloAdmissionRefused::class);
    $next = $old->withExecutionProfile(CfbEloExecutionProfile::prospectiveFinalRecovery());
    $result = $next->build();
    $stored = DB::table('cfb_elo_rebuilds')->where('id', $result['id'])->first();
    $payload = json_decode($stored->payload, true, 64, JSON_THROW_ON_ERROR);
    expect($stored->status)->toBe('candidate')->and($stored->model_version)->toBe('cfb-elo-2.0.3')
        ->and($result['games'])->toBe(1)->and($result['integrity_validated'])->toBeTrue()
        ->and($result['accuracy_validated'])->toBeFalse()
        ->and(array_unique(array_column($payload['rows'], 'model_version')))->toBe(['cfb-elo-2.0.3'])
        ->and($payload['elo_config']['execution_profile']['start_evidence_policy'])->toBe('cfb-elo-start-evidence-v3')
        ->and(DB::table('cfb_elo_ratings')->count())->toBe(0)
        ->and(DB::table('cfb_elo_season_initializations')->count())->toBe(0)
        ->and(DB::table('cfb_teams')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all())->toBe($before)
        ->and(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
    DB::table('cfb_teams')->where('id', $home->id)->update(['espn_id' => '999']);
    expect(fn () => $next->build())->toThrow(EloAdmissionRefused::class);
    expect(DB::table('cfb_elo_rebuilds')->count())->toBe(1)
        ->and(DB::table('cfb_games')->where('id', $game->id)->value('kickoff_observation'))->toBe($game->getRawOriginal('kickoff_observation'));
});

it('refuses prospective forward writes and activation before SQL when no current release authority has been supplied', function (): void {
    $profile = CfbEloExecutionProfile::prospectiveFinalRecovery();
    $calculator = app(CalculateElo::class)->withExecutionProfile($profile);
    $rebuild = app(EloRebuildService::class)->withExecutionProfile($profile);
    $connection = DB::connection();
    $dispatcher = $connection->getEventDispatcher();
    $connection->setEventDispatcher(clone $dispatcher);
    $queries = 0;
    $connection->listen(function () use (&$queries): void {
        $queries++;
    });
    try {
        foreach ([fn () => $calculator->execute(new Game), fn () => $rebuild->activate(1)] as $operation) {
            expect($operation)->toThrow(EloAdmissionRefused::class);
        }
        expect($queries)->toBe(0)->and($connection->transactionLevel())->toBe(0)
            ->and($connection->getPdo()->inTransaction())->toBeFalse();
    } finally {
        $connection->setEventDispatcher($dispatcher);
    }
});
