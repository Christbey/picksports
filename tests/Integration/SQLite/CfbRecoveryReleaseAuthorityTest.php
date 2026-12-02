<?php

use App\Exceptions\EloAdmissionRefused;
use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CalculationRelease;
use App\Models\CFB\Team;
use App\Services\CFB\Elo\CfbCurrentReleaseAuthority;
use App\Services\CFB\Elo\CfbEloExecutionProfile;
use App\Services\CFB\Predictions\CfbCalculationReleaseDefinition;
use App\Services\Predictions\CalculationReleaseManager;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Sports\Elo\EloWriteTargetIdentity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-02T12:00:00Z'));
    config()->set('app.code_version', str_repeat('a', 40));
});
afterEach(fn () => $this->travelBack());

/** Independently approved synthetic child, never a real restore or inherited approval. */
function recoveryAuthorityFixture(string $originState = 'retired', bool $approveChild = true, bool $wrongAlias = false): array
{
    $profile = CfbEloExecutionProfile::prospectiveFinalRecovery();
    $target = app(EloWriteTargetIdentity::class)->describe(DB::connection());
    $hasher = app(CanonicalPayloadHasher::class);
    $definition = app(CfbCalculationReleaseDefinition::class)->configuration();
    $bindingFor = fn ($p) => ['write_target_fingerprint' => $target['fingerprint'], 'write_target_scope' => $target['scope'],
        'ledger_configuration_hash' => hash('sha256', json_encode($p->ledgerConfiguration(config('cfb.elo')), JSON_THROW_ON_ERROR)),
        'execution_profile' => $p->integrityConfiguration()];
    $runtimeCode = config('app.code_version');
    if ($originState === 'older_code') {
        config(['app.code_version' => str_repeat('b', 40)]);
    }
    $parentProfile = $originState === 'old_profile' ? CfbEloExecutionProfile::source147() : $profile;
    $parentConfig = $parentProfile->releaseConfiguration($definition);
    $parent = CalculationRelease::factory()->create(['sport' => 'cfb', 'phase' => 'pregame', 'calculator_name' => 'cfb-pregame-rules',
        'release_type' => 'rules', 'semantic_version' => $parentProfile->releaseVersion,
        'code_revision' => str_repeat($originState === 'older_code' ? 'b' : 'a', 40),
        'configuration' => $parentConfig, 'configuration_hash' => $hasher->hash($parentConfig),
        'input_schema_version' => 'cfb-pregame-v1', 'status' => 'draft', 'effective_at' => null,
        'approved_at' => null, 'approved_by' => null, 'approval_reason' => null, 'retired_at' => null, 'invalidated_at' => null,
        'metadata' => in_array($originState, ['missing_binding', 'old_profile'], true) ? [] : ['cfb_elo_execution' => $bindingFor($parentProfile)]]);
    $manager = app(CalculationReleaseManager::class);
    try {
        if ($originState !== 'draft') {
            $parent = $manager->approve($parent, 'synthetic-parent', 'Synthetic origin approval.',
                $originState === 'future' ? now()->addDay()->toImmutable() : null);
            if ($originState === 'invalidated') {
                $parent = $manager->invalidate($parent, 'Synthetic closed origin.');
            } elseif (! in_array($originState, ['future', 'overlap'], true)) {
                $parent = $manager->retire($parent, $originState === 'future_retirement' ? now()->addDay()->toImmutable() : null);
            }
        }
    } finally {
        // An old-source origin is genuinely approved under that source; the child needs its own current source.
        config(['app.code_version' => $runtimeCode]);
    }
    if ($originState === 'deleted_before_approval') {
        DB::table('calculation_releases')->where('id', $parent->id)->delete();
    }
    $configuration = $profile->releaseConfiguration($definition);
    $id = strtolower((string) Str::ulid());
    $aliasId = $wrongAlias ? strtolower((string) Str::ulid()) : $id;
    $child = CalculationRelease::factory()->create(['public_id' => $id, 'sport' => 'cfb', 'phase' => 'pregame',
        'calculator_name' => 'cfb-pregame-rules', 'release_type' => 'rules', 'semantic_version' => '1.11.2+recovery.'.$aliasId,
        'code_revision' => config('app.code_version'), 'configuration' => $configuration, 'configuration_hash' => $hasher->hash($configuration),
        'input_schema_version' => 'cfb-pregame-v1', 'status' => 'draft', 'effective_at' => null,
        'approved_at' => null, 'approved_by' => null, 'approval_reason' => null, 'retired_at' => null, 'invalidated_at' => null,
        'metadata' => ['cfb_elo_execution' => $bindingFor($profile), 'cfb_elo_recovery_origin_release_public_id' => $originState === 'self_origin' ? $id : $parent->public_id]]);
    if ($approveChild) {
        $child = $manager->approve($child, 'synthetic-child', 'Independent synthetic recovery approval.');
    }
    if ($originState === 'deleted') {
        DB::table('calculation_releases')->where('id', $parent->id)->delete();
    }
    $binding = $bindingFor($profile);
    $expected = ['release_public_id' => $child->public_id, 'configuration_hash' => $child->configuration_hash,
        'code_revision' => $child->code_revision, 'write_target_fingerprint' => $binding['write_target_fingerprint'],
        'ledger_configuration_hash' => $binding['ledger_configuration_hash']];

    return [app(CfbCurrentReleaseAuthority::class), $profile, $expected, $parent, $child, Team::factory()->create(['elo_rating' => 1500])];
}

it('uses an independently approved recovery child and retains the closed origin as historical provenance', function (string $state): void {
    [$guard, $profile, $expected, $parent, $child, $team] = recoveryAuthorityFixture($state);
    $oldStatus = $parent->status;
    expect($guard->runPrepared($guard->prepare($expected, $profile), function () use ($team): string {
        DB::table('cfb_teams')->where('id', $team->id)->update(['elo_rating' => 1510]);

        return 'independent-child-ack';
    }))->toBe('independent-child-ack')->and($parent->fresh()->status)->toBe($oldStatus)
        ->and($child->fresh()->status)->toBe('approved')->and((float) $team->fresh()->elo_rating)->toBe(1510.0)
        ->and(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
})->with(['retired', 'invalidated', 'older_code']);

it('does not inherit an origin approval while the new recovery child remains a draft', function (): void {
    [$guard, $profile, $expected, $parent, $child] = recoveryAuthorityFixture(approveChild: false);
    expect(fn () => $guard->runPrepared($guard->prepare($expected, $profile), fn () => null))
        ->toThrow(EloAdmissionRefused::class, 'cfb_current_release_not_unique');
    expect($child->fresh()->status)->toBe('draft')->and($parent->fresh()->status)->toBe('retired');
});

it('refuses missing self-referential or nonexistent recovery origins', function (string $case): void {
    [$guard, $profile, $expected, $parent, $child] = recoveryAuthorityFixture();
    $metadata = $child->metadata;
    if ($case === 'missing') {
        unset($metadata['cfb_elo_recovery_origin_release_public_id']);
    } else {
        $metadata['cfb_elo_recovery_origin_release_public_id'] = $case === 'self' ? $child->public_id : strtolower((string) Str::ulid());
    }
    DB::table('calculation_releases')->where('id', $child->id)->update(['metadata' => json_encode($metadata, JSON_THROW_ON_ERROR)]);
    expect(fn () => $guard->runPrepared($guard->prepare($expected, $profile), fn () => null))
        ->toThrow(EloAdmissionRefused::class, $case === 'unknown' ? 'cfb_recovery_origin_missing' : 'cfb_recovery_release_identity_invalid');
})->with(['missing', 'self', 'unknown']);

it('requires an existing closed approved origin on the same supported profile and refuses current overlaps', function (string $state): void {
    [$guard, $profile, $expected, $parent, $child] = recoveryAuthorityFixture();
    // Controlled post-approval corruption keeps writer admission coverage separate from new approval refusals.
    $attributes = match ($state) {
        'draft' => ['status' => 'draft'],
        'future' => ['effective_at_utc' => now()->addDay()->utc()->format('Y-m-d H:i:s.u')],
        'old_profile' => ['semantic_version' => '1.11.1'],
        'missing_binding' => ['metadata' => json_encode([], JSON_THROW_ON_ERROR)],
        'future_retirement' => ['retired_at_utc' => now()->addDay()->utc()->format('Y-m-d H:i:s.u')],
        default => [],
    };
    if ($attributes !== []) {
        DB::table('calculation_releases')->where('id', $parent->id)->update($attributes);
    }
    if ($state === 'deleted') {
        DB::table('calculation_releases')->where('id', $parent->id)->delete();
    }
    if ($state === 'overlap') {
        $id = strtolower((string) Str::ulid());
        $other = CalculationRelease::factory()->create([
            ...$child->only(['sport', 'phase', 'calculator_name', 'release_type', 'code_revision', 'configuration_hash', 'configuration', 'input_schema_version']),
            'public_id' => $id, 'semantic_version' => '1.11.2+recovery.'.$id, 'status' => 'draft',
            'effective_at' => null, 'approved_at' => null, 'retired_at' => null, 'invalidated_at' => null,
            'effective_at_utc' => null, 'approved_at_utc' => null, 'retired_at_utc' => null, 'invalidated_at_utc' => null,
            'approved_by' => null, 'approval_reason' => null, 'invalidation_reason' => null,
            'metadata' => $child->metadata,
        ]);
        app(CalculationReleaseManager::class)->approve($other, 'synthetic-other', 'Independent genuine overlapping child.');
    }
    $reason = match ($state) {
        'overlap', 'future_retirement' => 'cfb_current_release_not_unique',
        'deleted' => 'cfb_recovery_origin_missing',
        'missing_binding' => 'cfb_recovery_origin_binding_invalid',
        default => 'cfb_recovery_origin_not_closed_approved_profile',
    };
    expect(fn () => $guard->runPrepared($guard->prepare($expected, $profile), fn () => null))
        ->toThrow(EloAdmissionRefused::class, $reason);
    expect(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
})->with(['draft', 'future', 'old_profile', 'missing_binding', 'deleted', 'overlap', 'future_retirement']);

it('binds the recovery suffix to the actual new release public identity', function (): void {
    [$guard, $profile, $expected, $parent, $child] = recoveryAuthorityFixture();
    // Deliberate definition corruption after genuine approval, never a substituted approval flag.
    DB::table('calculation_releases')->where('id', $child->id)->update(['semantic_version' => '1.11.2+recovery.'.strtolower((string) Str::ulid())]);
    expect(fn () => $guard->runPrepared($guard->prepare($expected, $profile), fn () => null))
        ->toThrow(EloAdmissionRefused::class, 'cfb_recovery_release_identity_invalid');
});

it('refuses a same-transaction change of the historical origin and rolls back the owned business write', function (): void {
    [$guard, $profile, $expected, $parent, $child, $team] = recoveryAuthorityFixture();
    $before = $parent->getRawOriginal('metadata');
    expect(fn () => $guard->runPrepared($guard->prepare($expected, $profile), function () use ($parent, $team): void {
        DB::table('cfb_teams')->where('id', $team->id)->update(['elo_rating' => 1510]);
        DB::table('calculation_releases')->where('id', $parent->id)->update([
            'metadata' => json_encode([...(array) $parent->metadata, 'synthetic_callback' => true], JSON_THROW_ON_ERROR),
        ]);
    }))->toThrow(EloAdmissionRefused::class, 'cfb_current_release_changed_during_operation');
    expect($parent->fresh()->getRawOriginal('metadata'))->toBe($before)->and($child->fresh()->status)->toBe('approved')
        ->and((float) $team->fresh()->elo_rating)->toBe(1500.0)->and(DB::connection()->transactionLevel())->toBe(0);
});

it('validates the actual frozen origin configuration instead of trusting its declared hash', function (): void {
    [$guard, $profile, $expected, $parent] = recoveryAuthorityFixture();
    DB::table('calculation_releases')->where('id', $parent->id)->update(['configuration' => '{"synthetic_corruption":true}']);
    expect(fn () => $guard->runPrepared($guard->prepare($expected, $profile), fn () => null))
        ->toThrow(EloAdmissionRefused::class, 'cfb_execution_profile_frozen_release_mismatch');
});

it('keeps the prepared release identity frozen when a caller-owned reference changes after a real lifecycle rollover', function (): void {
    [$guard, $profile, $expected, $parent, $child] = recoveryAuthorityFixture();
    $callerReleaseId = $child->public_id;
    $expected['release_public_id'] = &$callerReleaseId;
    $token = $guard->prepare($expected, $profile);
    $manager = app(CalculationReleaseManager::class);
    $manager->retire($child);
    $id = strtolower((string) Str::ulid());
    $next = CalculationRelease::factory()->create([
        ...$child->only(['sport', 'phase', 'calculator_name', 'release_type', 'code_revision', 'configuration_hash', 'configuration', 'input_schema_version']),
        'public_id' => $id, 'semantic_version' => '1.11.2+recovery.'.$id, 'status' => 'draft',
        'metadata' => ['cfb_elo_execution' => $child->metadata['cfb_elo_execution'],
            'cfb_elo_recovery_origin_release_public_id' => $child->public_id],
    ]);
    $next = $manager->approve($next, 'synthetic-next', 'Independent synthetic next release approval.');
    $callerReleaseId = $next->public_id;
    $called = false;
    expect(fn () => $guard->runPrepared($token, function () use (&$called): void {
        $called = true;
    }))
        ->toThrow(EloAdmissionRefused::class, 'cfb_current_release_not_approved_for_runtime');
    expect($called)->toBeFalse()->and($next->fresh()->status)->toBe('approved');
});

it('refuses invalid recovery provenance during ordinary approval before any child can become approved', function (string $state): void {
    $reason = match ($state) {
        'missing_binding' => 'incomplete or conflicting execution bindings',
        'deleted_before_approval' => 'origin is unavailable',
        'wrong_alias', 'self_origin' => 'own release identity and a separate origin',
        default => 'closed genuinely approved supported origin',
    };
    expect(fn () => $state === 'wrong_alias' ? recoveryAuthorityFixture(wrongAlias: true) : recoveryAuthorityFixture($state))
        ->toThrow(PredictionLifecycleException::class, $reason);
    $children = DB::table('calculation_releases')->where('semantic_version', 'like', '1.11.2+recovery.%')->get();
    foreach ($children as $child) {
        expect($child->status)->toBe('draft')->and($child->approved_at_utc)->toBeNull()->and($child->approved_by)->toBeNull();
    }
    expect(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
})->with(['draft', 'future', 'old_profile', 'missing_binding', 'overlap', 'future_retirement', 'deleted_before_approval', 'wrong_alias', 'self_origin']);
