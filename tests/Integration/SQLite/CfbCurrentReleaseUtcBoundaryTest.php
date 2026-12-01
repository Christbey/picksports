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

afterEach(fn () => $this->travelBack());

function utcAuthorityDraft(?CalculationRelease $origin = null): array
{
    $profile = CfbEloExecutionProfile::prospectiveFinalRecovery();
    $hasher = app(CanonicalPayloadHasher::class);
    $configuration = $profile->releaseConfiguration(app(CfbCalculationReleaseDefinition::class)->configuration());
    $target = app(EloWriteTargetIdentity::class)->describe(DB::connection());
    $ledger = hash('sha256', json_encode($profile->ledgerConfiguration(config('cfb.elo')), JSON_THROW_ON_ERROR));
    $id = strtolower((string) Str::ulid());
    $metadata = ['cfb_elo_execution' => [
        'write_target_fingerprint' => $target['fingerprint'], 'write_target_scope' => $target['scope'],
        'ledger_configuration_hash' => $ledger, 'execution_profile' => $profile->integrityConfiguration(),
    ]];
    if ($origin !== null) {
        $metadata['cfb_elo_recovery_origin_release_public_id'] = $origin->public_id;
    }
    $release = CalculationRelease::factory()->create([
        'public_id' => $id, 'sport' => 'cfb', 'phase' => 'pregame',
        'calculator_name' => 'cfb-pregame-rules', 'release_type' => 'rules',
        'semantic_version' => $origin === null ? '1.11.2' : '1.11.2+recovery.'.$id,
        'code_revision' => config('app.code_version'), 'input_schema_version' => 'cfb-pregame-v1',
        'configuration' => $configuration, 'configuration_hash' => $hasher->hash($configuration),
        'metadata' => $metadata, 'status' => 'draft',
    ]);
    $expected = ['release_public_id' => $release->public_id, 'configuration_hash' => $release->configuration_hash,
        'code_revision' => $release->code_revision, 'write_target_fingerprint' => $target['fingerprint'],
        'ledger_configuration_hash' => $ledger];

    return [$release, $profile, $expected];
}

it('uses actual UTC activation approval and closed-origin instants through the repeated Chicago hour', function (string $boundary, bool $past, bool $admitted): void {
    config()->set('app.timezone', 'America/Chicago');
    config()->set('app.code_version', str_repeat('a', 40));
    $early = CarbonImmutable::parse('2026-11-01T05:00:00Z');
    $boundaryAt = CarbonImmutable::parse($past ? '2026-11-01T06:30:00Z' : '2026-11-01T07:30:00Z');
    $queryAt = CarbonImmutable::parse($past ? '2026-11-01T07:15:00Z' : '2026-11-01T06:45:00Z');
    $this->travelTo($boundary === 'approval' ? $boundaryAt : $early);
    [$draft, $profile, $expected] = utcAuthorityDraft();
    $manager = app(CalculationReleaseManager::class);
    $release = $manager->approve($draft, 'synthetic-utc-owner', 'Synthetic UTC authority control.',
        $boundary === 'activation' ? $boundaryAt : $early);
    if ($boundary === 'origin_retirement') {
        // Observe closure and independently approve the child only once that closure is real.
        $this->travelTo($boundaryAt);
        $parent = $manager->retire($release, $boundaryAt);
        [$child, $profile, $expected] = utcAuthorityDraft($parent);
        $release = $manager->approve($child, 'synthetic-utc-child', 'Independent synthetic child approval.', $early);
    }
    $team = Team::factory()->create(['elo_rating' => 1500]);
    $before = $release->fresh()->getAttributes();
    $this->travelTo($queryAt);
    $guard = app(CfbCurrentReleaseAuthority::class);
    $called = false;
    $reason = null;
    try {
        $guard->runPrepared($guard->prepare($expected, $profile), function () use ($team, &$called): void {
            $called = true;
            DB::table('cfb_teams')->where('id', $team->id)->update(['elo_rating' => 1510]);
        });
    } catch (EloAdmissionRefused $error) {
        $reason = $error->reason;
    }
    expect($called)->toBe($admitted)
        ->and((float) $team->fresh()->elo_rating)->toBe($admitted ? 1510.0 : 1500.0)
        ->and($release->fresh()->getAttributes())->toBe($before)
        ->and(DB::connection()->transactionLevel())->toBe(0)
        ->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
    if (! $admitted) {
        expect($reason)->toBe($boundary === 'approval' ? 'cfb_current_release_not_approved_for_runtime' : 'cfb_current_release_not_unique');
    } else {
        expect($reason)->toBeNull();
    }
})->with([
    'past activation' => ['activation', true, true],
    'future activation' => ['activation', false, false],
    'past approval observation' => ['approval', true, true],
    'future approval observation' => ['approval', false, false],
    'past recovery-origin retirement' => ['origin_retirement', true, true],
    'future recovery-origin retirement' => ['origin_retirement', false, false],
]);

it('does not hide a potentially current legacy release during either repeated hour', function (string $asOf, bool $admitted): void {
    config()->set('app.timezone', 'America/Chicago');
    config()->set('app.code_version', str_repeat('a', 40));
    $this->travelTo(CarbonImmutable::parse('2026-11-01T05:00:00Z'));
    [$draft, $profile, $expected] = utcAuthorityDraft();
    app(CalculationReleaseManager::class)->approve($draft, 'synthetic-current', 'Known UTC authority.');
    $legacy = CalculationRelease::factory()->approved()->create([
        'sport' => 'cfb', 'phase' => 'pregame', 'semantic_version' => '1.11.1',
        'effective_at' => '2026-11-01 01:30:00', 'approved_at' => '2026-11-01 00:00:00',
    ]);
    $before = $legacy->fresh()->getAttributes();
    $this->travelTo(CarbonImmutable::parse($asOf));
    $guard = app(CfbCurrentReleaseAuthority::class);
    $called = false;
    $reason = null;
    try {
        $guard->runPrepared($guard->prepare($expected, $profile), function () use (&$called): void {
            $called = true;
        });
    } catch (EloAdmissionRefused $error) {
        $reason = $error->reason;
    }
    expect($called)->toBe($admitted)
        ->and($reason)->toBe($admitted ? null : 'cfb_current_release_not_unique')
        ->and($legacy->fresh()->getAttributes())->toBe($before)
        ->and($legacy->getRawOriginal('effective_at_utc'))->toBeNull();
})->with([
    'both legacy starts future' => ['2026-11-01T06:15:00Z', true],
    'legacy start uncertain first hour' => ['2026-11-01T06:45:00Z', false],
    'legacy start uncertain second hour' => ['2026-11-01T07:15:00Z', false],
    'both legacy starts past' => ['2026-11-01T07:45:00Z', false],
]);

it('requires known UTC facts without inventing replacements for a corrupted prospective release', function (string $field): void {
    config()->set('app.timezone', 'America/Chicago');
    config()->set('app.code_version', str_repeat('a', 40));
    $this->travelTo(CarbonImmutable::parse('2026-11-01T05:00:00Z'));
    [$draft, $profile, $expected] = utcAuthorityDraft();
    $release = app(CalculationReleaseManager::class)->approve($draft, 'synthetic-current', 'Known UTC proof control.');
    expect($release->getRawOriginal($field))->not->toBeNull();
    DB::table('calculation_releases')->where('id', $release->id)->update([$field => null]);
    $before = $release->fresh()->getAttributes();
    $called = false;
    $guard = app(CfbCurrentReleaseAuthority::class);
    expect(fn () => $guard->runPrepared($guard->prepare($expected, $profile), function () use (&$called): void {
        $called = true;
    }))->toThrow(EloAdmissionRefused::class, 'cfb_current_release_not_approved_for_runtime');
    expect($called)->toBeFalse()->and($release->fresh()->getAttributes())->toBe($before);
})->with(['effective_at_utc', 'approved_at_utc']);

it('compares approval observations to the exact microsecond', function (bool $future): void {
    config()->set('app.timezone', 'America/Chicago');
    config()->set('app.code_version', str_repeat('a', 40));
    $approvedAt = CarbonImmutable::parse('2026-11-01T06:30:00.500002Z');
    $this->travelTo($approvedAt);
    [$draft, $profile, $expected] = utcAuthorityDraft();
    app(CalculationReleaseManager::class)->approve($draft, 'synthetic-current', 'Exact observation control.',
        CarbonImmutable::parse('2026-11-01T05:00:00Z'));
    $this->travelTo($future ? $approvedAt->subMicrosecond() : $approvedAt);
    $called = false;
    $reason = null;
    $guard = app(CfbCurrentReleaseAuthority::class);
    try {
        $guard->runPrepared($guard->prepare($expected, $profile), function () use (&$called): void {
            $called = true;
        });
    } catch (EloAdmissionRefused $error) {
        $reason = $error->reason;
    }
    expect($called)->toBe(! $future)
        ->and($reason)->toBe($future ? 'cfb_current_release_not_approved_for_runtime' : null);
})->with([false, true]);

it('rolls back the full business row when the application timezone changes during authority', function (): void {
    config()->set('app.timezone', 'America/Chicago');
    config()->set('app.code_version', str_repeat('a', 40));
    $this->travelTo(CarbonImmutable::parse('2026-11-01T06:30:00Z'));
    [$draft, $profile, $expected] = utcAuthorityDraft();
    $release = app(CalculationReleaseManager::class)->approve($draft, 'synthetic-current', 'Timezone drift control.');
    $team = Team::factory()->create(['elo_rating' => 1500]);
    $teamBefore = $team->fresh()->getAttributes();
    $releaseBefore = $release->fresh()->getAttributes();
    $guard = app(CfbCurrentReleaseAuthority::class);
    try {
        expect(fn () => $guard->runPrepared($guard->prepare($expected, $profile), function () use ($team): void {
            DB::table('cfb_teams')->where('id', $team->id)->update(['elo_rating' => 1510]);
            config()->set('app.timezone', 'America/New_York');
        }))->toThrow(EloAdmissionRefused::class, 'cfb_elo_configuration_changed_during_operation');
    } finally {
        config()->set('app.timezone', 'America/Chicago');
    }
    expect($team->fresh()->getAttributes())->toBe($teamBefore)
        ->and($release->fresh()->getAttributes())->toBe($releaseBefore)
        ->and(DB::connection()->transactionLevel())->toBe(0);
});

it('keeps the current raw authority and repeated-hour cohort reads free of query callbacks after preparation', function (): void {
    config()->set('app.timezone', 'America/Chicago');
    config()->set('app.code_version', str_repeat('a', 40));
    $this->travelTo(CarbonImmutable::parse('2026-11-01T06:30:00Z'));
    [$draft, $profile, $expected] = utcAuthorityDraft();
    app(CalculationReleaseManager::class)->approve($draft, 'synthetic-current', 'Raw authority event control.');
    $guard = app(CfbCurrentReleaseAuthority::class);
    $token = $guard->prepare($expected, $profile);
    $events = 0;
    DB::listen(function () use (&$events): void {
        $events++;
    });
    expect($guard->runPrepared($token, fn () => 'raw-ack'))->toBe('raw-ack')->and($events)->toBe(0);
});

it('rolls back the actual row before a callback can redirect later owned observations to another table namespace', function (): void {
    config()->set('app.timezone', 'America/Chicago');
    config()->set('app.code_version', str_repeat('a', 40));
    $this->travelTo(CarbonImmutable::parse('2026-11-01T06:30:00Z'));
    [$draft, $profile, $expected] = utcAuthorityDraft();
    $release = app(CalculationReleaseManager::class)->approve($draft, 'synthetic-current', 'Namespace ownership control.');
    $team = Team::factory()->create(['elo_rating' => 1500]);
    $teamBefore = $team->fresh()->getAttributes();
    $releaseBefore = $release->fresh()->getAttributes();
    $connection = DB::connection();
    $prefix = $connection->getTablePrefix();
    $guard = app(CfbCurrentReleaseAuthority::class);
    try {
        expect(fn () => $guard->runPrepared($guard->prepare($expected, $profile), function () use ($team, $connection): void {
            DB::table('cfb_teams')->where('id', $team->id)->update(['elo_rating' => 1510]);
            $connection->setTablePrefix('synthetic_redirect_');
        }))->toThrow(EloAdmissionRefused::class, 'cfb_current_release_runtime_or_transaction_changed');
    } finally {
        $connection->setTablePrefix($prefix);
    }
    expect($team->fresh()->getAttributes())->toBe($teamBefore)
        ->and($release->fresh()->getAttributes())->toBe($releaseBefore)
        ->and($connection->transactionLevel())->toBe(0)
        ->and($connection->getPdo()->inTransaction())->toBeFalse();
});
