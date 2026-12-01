<?php

use App\Exceptions\EloAdmissionRefused;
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

/** Synthetic lifecycle fixtures only; never register or approve a real deployment release. */
function currentAuthorityFixture(bool $approve = true, bool $bindTarget = true): array
{
    $profile = CfbEloExecutionProfile::prospectiveFinalRecovery();
    $configuration = $profile->releaseConfiguration(app(CfbCalculationReleaseDefinition::class)->configuration());
    $target = app(EloWriteTargetIdentity::class)->describe(DB::connection());
    $ledgerHash = hash('sha256', json_encode($profile->ledgerConfiguration(config('cfb.elo')), JSON_THROW_ON_ERROR));
    $metadata = $bindTarget ? ['cfb_elo_execution' => [
        'write_target_fingerprint' => $target['fingerprint'], 'write_target_scope' => $target['scope'],
        'ledger_configuration_hash' => $ledgerHash, 'execution_profile' => $profile->integrityConfiguration(),
    ]] : [];
    $release = CalculationRelease::factory()->create(['sport' => 'cfb', 'phase' => 'pregame',
        'calculator_name' => 'cfb-pregame-rules', 'release_type' => 'rules', 'semantic_version' => '1.11.2',
        'code_revision' => config('app.code_version'), 'configuration' => $configuration, 'metadata' => $metadata,
        'configuration_hash' => app(CanonicalPayloadHasher::class)->hash($configuration),
        'input_schema_version' => 'cfb-pregame-v1', 'status' => 'draft', 'effective_at' => null,
        'approved_at' => null, 'approved_by' => null, 'approval_reason' => null,
        'retired_at' => null, 'invalidated_at' => null]);
    if ($approve) {
        $release = app(CalculationReleaseManager::class)->approve($release, 'synthetic-test', 'Synthetic current authority control.');
    }
    $expected = ['release_public_id' => $release->public_id, 'configuration_hash' => $release->configuration_hash,
        'code_revision' => $release->code_revision,
        'write_target_fingerprint' => $target['fingerprint'],
        'ledger_configuration_hash' => $ledgerHash];

    return [app(CfbCurrentReleaseAuthority::class), $profile, $expected, $release, Team::factory()->create(['elo_rating' => 1500])];
}

it('admits a current genuinely manager-approved synthetic release and consumes its preparation only once', function (): void {
    [$guard, $profile, $expected, $release, $team] = currentAuthorityFixture();
    $token = $guard->prepare($expected, $profile);
    expect($guard->runPrepared($token, function () use ($team): string {
        DB::table('cfb_teams')->where('id', $team->id)->update(['elo_rating' => 1510]);

        return 'synthetic-ack';
    }))->toBe('synthetic-ack')->and((float) $team->fresh()->elo_rating)->toBe(1510.0)
        ->and($release->fresh()->status)->toBe('approved')->and(DB::connection()->transactionLevel())->toBe(0)
        ->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
    expect(fn () => $guard->runPrepared($token, fn () => null))->toThrow(EloAdmissionRefused::class, 'cfb_current_release_preparation_missing');
});

it('refuses releases that are not currently approved before invoking the operation', function (string $case): void {
    [$guard, $profile, $expected, $release, $team] = currentAuthorityFixture($case !== 'draft' && $case !== 'future');
    $manager = app(CalculationReleaseManager::class);
    if ($case === 'retired') {
        $manager->retire($release);
    }
    if ($case === 'invalidated') {
        $manager->invalidate($release, 'Synthetic invalidation.');
    }
    if ($case === 'future') {
        $manager->approve($release, 'synthetic-test', 'Synthetic future control.', now()->addDay()->toImmutable());
    }
    $called = false;
    $token = $guard->prepare($expected, $profile);
    expect(fn () => $guard->runPrepared($token, function () use (&$called): void {
        $called = true;
    }))
        ->toThrow(EloAdmissionRefused::class);
    expect($called)->toBeFalse()->and((float) $team->fresh()->elo_rating)->toBe(1500.0)
        ->and(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
})->with(['draft', 'retired', 'invalidated', 'future']);

it('refuses mismatched source-bound expectations without producing a token', function (string $case): void {
    [$guard, $profile, $expected] = currentAuthorityFixture();
    match ($case) {
        'code' => $expected['code_revision'] = str_repeat('b', 40),
        'configuration' => $expected['configuration_hash'] = str_repeat('b', 64),
        'ledger' => $expected['ledger_configuration_hash'] = str_repeat('b', 64),
        'target' => $expected['write_target_fingerprint'] = str_repeat('b', 64),
    };
    $reason = match ($case) {
        'code' => 'cfb_current_release_runtime_or_transaction_changed',
        'configuration', 'ledger' => 'cfb_current_release_runtime_configuration_changed',
        'target' => 'cfb_current_release_target_changed',
    };
    expect(fn () => $guard->prepare($expected, $profile))->toThrow(EloAdmissionRefused::class, $reason);
    expect(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
})->with(['code', 'configuration', 'ledger', 'target']);

it('rolls back the operation when the actual lifecycle changes during the owned transaction', function (string $case): void {
    [$guard, $profile, $expected, $release, $team] = currentAuthorityFixture();
    $token = $guard->prepare($expected, $profile);
    expect(fn () => $guard->runPrepared($token, function () use ($release, $team, $case): void {
        DB::table('cfb_teams')->where('id', $team->id)->update(['elo_rating' => 1510]);
        $manager = app(CalculationReleaseManager::class);
        if ($case === 'retire') {
            $manager->retire($release);
        } else {
            $manager->invalidate($release, 'Synthetic callback invalidation.');
        }
    }))->toThrow(EloAdmissionRefused::class);
    expect($release->fresh()->status)->toBe('approved')->and((float) $team->fresh()->elo_rating)->toBe(1500.0)
        ->and(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
})->with(['retire', 'invalidate']);

it('unwinds a leaked savepoint and discards its after-commit callback before a clean retry', function (): void {
    [$guard, $profile, $expected, $release, $team] = currentAuthorityFixture();
    $callbacks = 0;
    $token = $guard->prepare($expected, $profile);
    expect(fn () => $guard->runPrepared($token, function () use ($team, &$callbacks): void {
        DB::connection()->afterCommit(function () use (&$callbacks): void {
            $callbacks++;
        });
        DB::connection()->beginTransaction();
        DB::table('cfb_teams')->where('id', $team->id)->update(['elo_rating' => 1510]);
    }))->toThrow(EloAdmissionRefused::class);
    expect((float) $team->fresh()->elo_rating)->toBe(1500.0)->and($callbacks)->toBe(0)
        ->and(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
    $guard->runPrepared($guard->prepare($expected, $profile), fn () => 'retry');
    expect($callbacks)->toBe(0)->and($release->fresh()->status)->toBe('approved');
});

it('does not roll back a replacement PDO or reconnect after the original owned PDO is substituted', function (): void {
    [$guard, $profile, $expected, $release, $team] = currentAuthorityFixture();
    $connection = DB::connection();
    $original = $connection->getPdo();
    $replacement = new PDO('sqlite::memory:');
    $replacement->exec('CREATE TABLE unrelated_fixture (id INTEGER)');
    $replacement->beginTransaction();
    $replacement->exec('INSERT INTO unrelated_fixture VALUES (1)');
    $reconnects = 0;
    $connection->setReconnector(function () use (&$reconnects): void {
        $reconnects++;
        throw new RuntimeException('No reconnect permitted.');
    });
    try {
        $token = $guard->prepare($expected, $profile);
        expect(fn () => $guard->runPrepared($token, function () use ($team, $connection, $replacement): void {
            DB::table('cfb_teams')->where('id', $team->id)->update(['elo_rating' => 1510]);
            $connection->setPdo($replacement);
        }))->toThrow(EloAdmissionRefused::class);
        expect($reconnects)->toBe(0)->and($replacement->inTransaction())->toBeTrue()
            ->and($original->inTransaction())->toBeFalse()->and($connection->getRawPdo())->toBeNull()
            ->and((float) $original->query('SELECT elo_rating FROM cfb_teams WHERE id = '.(int) $team->id)->fetchColumn())->toBe(1500.0);
    } finally {
        $replacement->rollBack();
        $connection->setPdo($original);
    }
});

it('refuses a second currently approved release even when its configuration and code match', function (): void {
    [$guard, $profile, $expected, $origin, $team] = currentAuthorityFixture();
    $manager = app(CalculationReleaseManager::class);
    $manager->retire($origin);
    // Each supported child receives its own real Manager approval from closed immutable provenance.
    // Neither an unsupported version nor a hand-set approved flag establishes this overlap control.
    $children = [];
    for ($i = 0; $i < 2; $i++) {
        $publicId = strtolower((string) Str::ulid());
        $child = CalculationRelease::factory()->create([
            ...$origin->only(['sport', 'phase', 'calculator_name', 'release_type', 'code_revision', 'configuration_hash', 'configuration', 'input_schema_version']),
            'public_id' => $publicId, 'semantic_version' => '1.11.2+recovery.'.$publicId,
            'metadata' => [...$origin->metadata, 'cfb_elo_recovery_origin_release_public_id' => $origin->public_id],
            'status' => 'draft', 'effective_at' => null, 'approved_at' => null, 'retired_at' => null, 'invalidated_at' => null,
            'effective_at_utc' => null, 'approved_at_utc' => null, 'retired_at_utc' => null, 'invalidated_at_utc' => null,
            'approved_by' => null, 'approval_reason' => null, 'invalidation_reason' => null,
        ]);
        $children[] = $manager->approve($child, 'synthetic-test', 'Independent genuine supported overlap approval.');
    }
    $expected['release_public_id'] = $children[0]->public_id;
    expect(fn () => $guard->runPrepared($guard->prepare($expected, $profile), fn () => null))
        ->toThrow(EloAdmissionRefused::class, 'cfb_current_release_not_unique');
    expect((float) $team->fresh()->elo_rating)->toBe(1500.0)->and(DB::connection()->transactionLevel())->toBe(0);
});

it('refuses controlled corrupt or oversized approved evidence before entering the operation', function (string $case): void {
    [$guard, $profile, $expected, $release] = currentAuthorityFixture();
    // Deliberate fixture-only SQL corruption after real lifecycle approval, never a production repair.
    $attributes = match ($case) {
        'approval' => ['approved_by' => ''],
        'metadata' => ['metadata' => json_encode(['synthetic' => str_repeat('x', 65537)], JSON_THROW_ON_ERROR)],
        'configuration' => ['configuration' => json_encode(['different' => true], JSON_THROW_ON_ERROR)],
    };
    DB::table('calculation_releases')->where('id', $release->id)->update($attributes);
    $reason = match ($case) {
        'approval' => 'cfb_current_release_not_approved_for_runtime',
        'metadata' => 'cfb_current_release_payload_budget',
        'configuration' => 'cfb_execution_profile_frozen_release_mismatch',
    };
    $called = false;
    expect(fn () => $guard->runPrepared($guard->prepare($expected, $profile), function () use (&$called): void {
        $called = true;
    }))
        ->toThrow(EloAdmissionRefused::class, $reason);
    expect($called)->toBeFalse()->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
})->with(['approval', 'metadata', 'configuration']);

it('rolls back business writes when runtime code ledger or environment drifts during the callback', function (string $case): void {
    [$guard, $profile, $expected, $release, $team] = currentAuthorityFixture();
    $key = match ($case) {
        'code' => 'app.code_version', 'ledger' => 'cfb.elo.default_rating', 'environment' => 'app.env'
    };
    $previous = config($key);
    try {
        expect(fn () => $guard->runPrepared($guard->prepare($expected, $profile), function () use ($team, $case, $key): void {
            DB::table('cfb_teams')->where('id', $team->id)->update(['elo_rating' => 1510]);
            config()->set($key, match ($case) {
                'code' => str_repeat('b', 40), 'ledger' => 1501, 'environment' => 'untrusted-synthetic-environment'
            });
        }))->toThrow(EloAdmissionRefused::class);
    } finally {
        config()->set($key, $previous);
    }
    expect((float) $team->fresh()->elo_rating)->toBe(1500.0)->and($release->fresh()->status)->toBe('approved')
        ->and(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
})->with(['code', 'ledger', 'environment']);

it('rechecks the full bounded release postimage after the operation and rolls back controlled metadata corruption', function (): void {
    [$guard, $profile, $expected, $release, $team] = currentAuthorityFixture();
    $before = $release->getRawOriginal('metadata');
    expect(fn () => $guard->runPrepared($guard->prepare($expected, $profile), function () use ($release, $team): void {
        DB::table('cfb_teams')->where('id', $team->id)->update(['elo_rating' => 1510]);
        DB::table('calculation_releases')->where('id', $release->id)->update(['metadata' => json_encode([...(array) $release->metadata, 'synthetic_callback' => true], JSON_THROW_ON_ERROR)]);
    }))->toThrow(EloAdmissionRefused::class, 'cfb_current_release_changed_during_operation');
    expect($release->fresh()->getRawOriginal('metadata'))->toBe($before)->and((float) $team->fresh()->elo_rating)->toBe(1500.0);
});

it('refuses acknowledgment after a physical callback commit without pretending committed writes were undone', function (): void {
    [$guard, $profile, $expected, $release, $team] = currentAuthorityFixture();
    expect(fn () => $guard->runPrepared($guard->prepare($expected, $profile), function () use ($team): void {
        DB::table('cfb_teams')->where('id', $team->id)->update(['elo_rating' => 1510]);
        DB::connection()->getPdo()->commit();
    }))->toThrow(EloAdmissionRefused::class, 'cfb_current_release_runtime_or_transaction_changed');
    expect((float) $team->fresh()->elo_rating)->toBe(1510.0)->and(DB::connection()->transactionLevel())->toBe(0)
        ->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
});

it('refuses an expired one-use preparation before invoking the operation without waiting on the wall clock', function (): void {
    [$guard, $profile, $expected] = currentAuthorityFixture();
    $token = $guard->prepare($expected, $profile);
    // Test-only passage of the monotonic admission deadline; no persisted observation time is rewritten.
    $property = new ReflectionProperty($guard, 'prepared');
    $map = $property->getValue($guard);
    $state = $map[$token];
    $state['deadline'] = hrtime(true) - 1;
    $map[$token] = $state;
    $called = false;
    expect(fn () => $guard->runPrepared($token, function () use (&$called): void {
        $called = true;
    }))
        ->toThrow(EloAdmissionRefused::class, 'cfb_current_release_preparation_expired');
    expect($called)->toBeFalse()->and(DB::connection()->transactionLevel())->toBe(0);
    expect(fn () => $guard->runPrepared($token, fn () => null))->toThrow(EloAdmissionRefused::class, 'cfb_current_release_preparation_missing');
});

it('does not infer approved target authority from a caller expectation when the approved release has no immutable target binding', function (): void {
    [$guard, $profile, $expected, $release] = currentAuthorityFixture();
    // Deliberate SQL corruption after genuine valid approval; approval itself now refuses missing bindings.
    DB::table('calculation_releases')->where('id', $release->id)->update(['metadata' => json_encode([], JSON_THROW_ON_ERROR)]);
    $called = false;
    expect(fn () => $guard->runPrepared($guard->prepare($expected, $profile), function () use (&$called): void {
        $called = true;
    }))
        ->toThrow(EloAdmissionRefused::class, 'cfb_current_release_approval_binding_changed');
    expect($called)->toBeFalse();
});

it('refuses immutable approved execution bindings for another target scope ledger or profile', function (string $case): void {
    [$guard, $profile, $expected, $release] = currentAuthorityFixture();
    $metadata = $release->metadata;
    match ($case) {
        'target' => $metadata['cfb_elo_execution']['write_target_fingerprint'] = str_repeat('b', 64),
        'scope' => $metadata['cfb_elo_execution']['write_target_scope'] = 'physical_database',
        'ledger' => $metadata['cfb_elo_execution']['ledger_configuration_hash'] = str_repeat('b', 64),
        'profile' => $metadata['cfb_elo_execution']['execution_profile']['fingerprint_policy'] = 'other',
    };
    // Controlled fixture corruption; no real release target is edited or reapproved.
    DB::table('calculation_releases')->where('id', $release->id)->update(['metadata' => json_encode($metadata, JSON_THROW_ON_ERROR)]);
    $called = false;
    expect(fn () => $guard->runPrepared($guard->prepare($expected, $profile), function () use (&$called): void {
        $called = true;
    }))
        ->toThrow(EloAdmissionRefused::class, 'cfb_current_release_approval_binding_changed');
    expect($called)->toBeFalse()->and(DB::connection()->transactionLevel())->toBe(0);
})->with(['target', 'scope', 'ledger', 'profile']);
