<?php

use App\Exceptions\EloAdmissionRefused;
use App\Models\CalculationRelease;
use App\Models\CFB\Team;
use App\Services\CFB\Elo\CfbEloContextResolver;
use App\Services\CFB\Elo\CfbEloExecutionProfile;
use App\Services\CFB\Elo\CfbGameProducerCoordinator;
use App\Services\CFB\Predictions\CfbCalculationReleaseDefinition;
use App\Services\Predictions\CalculationReleaseManager;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Sports\Elo\EloWriteTargetIdentity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

beforeEach(function (): void {
    config()->set('app.timezone', 'America/Chicago');
    config()->set('app.code_version', str_repeat('a', 40));
    $this->travelTo(CarbonImmutable::parse('2026-11-01T05:00:00Z'));
});
afterEach(fn () => $this->travelBack());

function routingRelease(bool $prospective, bool $approve = true, ?CarbonImmutable $effectiveAt = null): CalculationRelease
{
    $profile = $prospective ? CfbEloExecutionProfile::prospectiveFinalRecovery() : CfbEloExecutionProfile::source147();
    $configuration = $profile->releaseConfiguration(app(CfbCalculationReleaseDefinition::class)->configuration());
    $target = app(EloWriteTargetIdentity::class)->describe(DB::connection());
    $metadata = $prospective ? ['cfb_elo_execution' => [
        'write_target_fingerprint' => $target['fingerprint'], 'write_target_scope' => $target['scope'],
        'ledger_configuration_hash' => hash('sha256', json_encode($profile->ledgerConfiguration(config('cfb.elo')), JSON_THROW_ON_ERROR)),
        'execution_profile' => $profile->integrityConfiguration(),
    ]] : [];
    $release = CalculationRelease::factory()->create([
        'sport' => 'cfb', 'phase' => 'pregame', 'calculator_name' => 'cfb-pregame-rules',
        'release_type' => 'rules', 'semantic_version' => $profile->releaseVersion,
        'configuration' => $configuration, 'configuration_hash' => app(CanonicalPayloadHasher::class)->hash($configuration),
        'input_schema_version' => 'cfb-pregame-v1', 'code_revision' => config('app.code_version'),
        'metadata' => $metadata, 'status' => 'draft',
    ]);

    return $approve ? app(CalculationReleaseManager::class)->approve($release, 'synthetic-routing-owner',
        'Synthetic routing lifecycle control.', $effectiveAt) : $release;
}

it('retains legacy routing without an active prospective release', function (string $fixture): void {
    if ($fixture === 'legacy') {
        routingRelease(false);
    } elseif ($fixture === 'draft') {
        routingRelease(true, false);
    } elseif ($fixture === 'old_retired') {
        // Historical synthetic2.0.1, never an actual current approval or UTC backfill.
        $configuration = ['inputs' => ['elo_integrity' => ['model_version' => 'cfb-elo-2.0.1']]];
        CalculationRelease::factory()->approved()->create([
            'sport' => 'cfb', 'phase' => 'pregame', 'semantic_version' => '1.11.0', 'status' => 'retired',
            'effective_at' => '2026-10-01 00:00:00', 'retired_at' => '2026-10-02 00:00:00',
            'configuration' => $configuration, 'configuration_hash' => app(CanonicalPayloadHasher::class)->hash($configuration),
        ]);
    }
    expect(app(CfbEloContextResolver::class)->resolve())->toBeNull()
        ->and(DB::connection()->transactionLevel())->toBe(0);
})->with(['empty', 'legacy', 'draft', 'old_retired']);

it('returns a current genuinely approved immutable prospective context after releasing its preflight transaction', function (): void {
    $release = routingRelease(true);
    $before = $release->fresh()->getAttributes();
    $context = app(CfbEloContextResolver::class)->resolve();
    expect($context?->profile->modelVersion)->toBe('cfb-elo-2.0.3')
        ->and($context?->expectation->releasePublicId)->toBe($release->public_id)
        ->and($release->fresh()->getAttributes())->toBe($before)
        ->and(DB::connection()->transactionLevel())->toBe(0)
        ->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
});

it('does not start an approved future cutover before the actual UTC boundary', function (string $queryAt, bool $current): void {
    $release = routingRelease(true, effectiveAt: CarbonImmutable::parse('2026-11-01T06:30:00Z'));
    $this->travelTo(CarbonImmutable::parse($queryAt));
    $context = app(CfbEloContextResolver::class)->resolve();
    expect($context?->expectation->releasePublicId === $release->public_id)->toBe($current);
})->with([
    'before first repeated-hour boundary' => ['2026-11-01T06:15:00Z', false],
    'after first repeated-hour boundary' => ['2026-11-01T06:45:00Z', true],
]);

it('never resumes an old approved profile after a prospective cutover is retired or invalidated', function (string $state): void {
    routingRelease(false);
    $release = routingRelease(true);
    $manager = app(CalculationReleaseManager::class);
    $state === 'retired' ? $manager->retire($release) : $manager->invalidate($release, 'Synthetic sticky cutover.');
    expect(fn () => app(CfbEloContextResolver::class)->resolve())
        ->toThrow(EloAdmissionRefused::class, 'cfb_prospective_cutover_cannot_resume_legacy');
    expect($release->fresh()->status)->toBe($state);
})->with(['retired', 'invalidated']);

it('refuses overlapping current releases before routing an old or new writer', function (): void {
    routingRelease(false);
    routingRelease(true);
    expect(fn () => app(CfbEloContextResolver::class)->resolve())
        ->toThrow(EloAdmissionRefused::class, 'cfb_current_release_not_unique');
});

it('does not treat an unsupported current version as a legacy fallback', function (): void {
    $release = routingRelease(false);
    // Explicit fixture-only corruption after genuine approval.
    DB::table('calculation_releases')->where('id', $release->id)->update(['semantic_version' => '1.11.3']);
    expect(fn () => app(CfbEloContextResolver::class)->resolve())
        ->toThrow(EloAdmissionRefused::class, 'cfb_execution_profile_release_version_unsupported');
});

it('does not hide wrong-target or oversized prospective evidence behind legacy routing', function (string $case): void {
    $release = routingRelease(true);
    $metadata = $release->metadata;
    if ($case === 'target') {
        $metadata['cfb_elo_execution']['write_target_fingerprint'] = str_repeat('b', 64);
    } else {
        $metadata['synthetic_oversize'] = str_repeat('x', 65537);
    }
    DB::table('calculation_releases')->where('id', $release->id)->update(['metadata' => json_encode($metadata, JSON_THROW_ON_ERROR)]);
    expect(fn () => app(CfbEloContextResolver::class)->resolve())->toThrow(EloAdmissionRefused::class,
        $case === 'target' ? 'cfb_current_release_target_changed' : 'cfb_current_release_payload_budget');
})->with(['target', 'oversize']);

it('allows only the actual missing platform table to retain pre-platform legacy routing', function (): void {
    Schema::rename('calculation_releases', 'synthetic_missing_release_platform');
    try {
        expect(app(CfbEloContextResolver::class)->resolve())->toBeNull()
            ->and(DB::connection()->transactionLevel())->toBe(0);
    } finally {
        Schema::rename('synthetic_missing_release_platform', 'calculation_releases');
    }
});

it('propagates an actual missing UTC column rather than assuming a legacy schema', function (): void {
    Schema::table('calculation_releases', fn ($table) => $table->renameColumn('effective_at_utc', 'synthetic_missing_utc_column'));
    try {
        expect(fn () => app(CfbEloContextResolver::class)->resolve())->toThrow(PDOException::class);
    } finally {
        Schema::table('calculation_releases', fn ($table) => $table->renameColumn('synthetic_missing_utc_column', 'effective_at_utc'));
    }
});

it('keeps the existing approved 1.11.0 release writable without changing or upgrading it', function (): void {
    $configuration = ['inputs' => ['point_in_time_elo' => true, 'personnel_evidence' => true]];
    $release = CalculationRelease::factory()->approved()->create([
        'sport' => 'cfb', 'phase' => 'pregame', 'calculator_name' => 'cfb-pregame-rules',
        'release_type' => 'rules', 'semantic_version' => '1.11.0',
        'effective_at' => '2026-10-01 00:00:00', 'approved_at' => '2026-10-01 00:00:00',
        'effective_at_utc' => null, 'approved_at_utc' => null,
        'configuration' => $configuration, 'configuration_hash' => app(CanonicalPayloadHasher::class)->hash($configuration),
        'metadata' => null,
    ]);
    $before = $release->fresh()->getAttributes();
    expect(app(CfbEloContextResolver::class)->resolve())->toBeNull();
    $coordinator = app(CfbGameProducerCoordinator::class);
    $coordinator->preflight();
    $game = $coordinator->createAndSync([
        'espn_event_id' => '401999001', 'season' => 2026, 'season_type' => 2, 'week' => 14,
        'home_team_id' => Team::factory()->create()->id,
        'away_team_id' => Team::factory()->create()->id,
        'game_date' => '2026-12-05', 'game_time' => '18:00:00', 'status' => 'STATUS_SCHEDULED',
    ]);
    expect($game->fresh()->sport_event_id)->not->toBeNull()
        ->and($release->fresh()->getAttributes())->toBe($before)
        ->and(DB::connection()->transactionLevel())->toBe(0);
});
