<?php

use App\Exceptions\EloAdmissionRefused;
use App\Models\CalculationRelease;
use App\Services\CFB\Elo\CfbCurrentReleaseAuthority;
use App\Services\CFB\Elo\CfbEloExecutionProfile;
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
    $this->travelTo(CarbonImmutable::parse('2026-11-01T06:15:00Z'));
});
afterEach(fn () => $this->travelBack());

function legacyBarrierDraft(bool $prospective): CalculationRelease
{
    $profile = $prospective ? CfbEloExecutionProfile::prospectiveFinalRecovery() : CfbEloExecutionProfile::source147();
    $configuration = $profile->releaseConfiguration(app(CfbCalculationReleaseDefinition::class)->configuration());
    $target = app(EloWriteTargetIdentity::class)->describe(DB::connection());

    return CalculationRelease::factory()->create([
        'sport' => 'cfb', 'phase' => 'pregame', 'calculator_name' => 'cfb-pregame-rules',
        'release_type' => 'rules', 'semantic_version' => $profile->releaseVersion,
        'configuration' => $configuration, 'configuration_hash' => app(CanonicalPayloadHasher::class)->hash($configuration),
        'input_schema_version' => 'cfb-pregame-v1', 'code_revision' => config('app.code_version'),
        'metadata' => $prospective ? ['cfb_elo_execution' => [
            'write_target_fingerprint' => $target['fingerprint'], 'write_target_scope' => $target['scope'],
            'ledger_configuration_hash' => hash('sha256', json_encode($profile->ledgerConfiguration(config('cfb.elo')), JSON_THROW_ON_ERROR)),
            'execution_profile' => $profile->integrityConfiguration(),
        ]] : [], 'status' => 'draft',
    ]);
}

it('allows an owned legacy callback before prospective cutover', function (string $fixture): void {
    if ($fixture !== 'empty') {
        $draft = legacyBarrierDraft($fixture === 'future');
        app(CalculationReleaseManager::class)->approve($draft, 'synthetic-owner', 'Legacy barrier control.',
            $fixture === 'future' ? CarbonImmutable::parse('2026-11-01T06:30:00Z') : null);
    }
    $result = app(CfbCurrentReleaseAuthority::class)->runLegacy(function (): string {
        expect(DB::connection()->transactionLevel())->toBe(1)->and(DB::connection()->getPdo()->inTransaction())->toBeTrue();

        return 'owned';
    });
    expect($result)->toBe('owned')->and(DB::connection()->transactionLevel())->toBe(0)
        ->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
})->with(['empty', 'legacy', 'future']);

it('never enters a legacy callback after a prospective release has started', function (string $status): void {
    $manager = app(CalculationReleaseManager::class);
    $release = $manager->approve(legacyBarrierDraft(true), 'synthetic-owner', 'Sticky lifecycle control.');
    if ($status === 'retired') {
        $manager->retire($release);
    } elseif ($status === 'invalidated') {
        $manager->invalidate($release, 'Sticky invalidation control.');
    }
    $entered = false;
    expect(fn () => app(CfbCurrentReleaseAuthority::class)->runLegacy(function () use (&$entered): void {
        $entered = true;
    }))->toThrow(EloAdmissionRefused::class, 'cfb_prospective_cutover_cannot_resume_legacy');
    expect($entered)->toBeFalse()->and(DB::connection()->transactionLevel())->toBe(0);
})->with(['approved', 'retired', 'invalidated']);

it('rolls back an actual Manager approval and callback writes when cutover starts inside legacy ownership', function (): void {
    $release = legacyBarrierDraft(true);
    $before = $release->fresh()->getAttributes();
    expect(fn () => app(CfbCurrentReleaseAuthority::class)->runLegacy(function () use ($release): void {
        app(CalculationReleaseManager::class)->approve($release, 'synthetic-owner', 'Actual callback approval control.');
        DB::table('calculation_releases')->where('id', $release->id)->update(['metadata' => json_encode(['synthetic_write' => true])]);
    }))->toThrow(EloAdmissionRefused::class, 'cfb_prospective_cutover_cannot_resume_legacy');
    expect($release->fresh()->getAttributes())->toBe($before)
        ->and(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
});

it('refuses a future cutover becoming current during the legacy callback', function (): void {
    $release = app(CalculationReleaseManager::class)->approve(legacyBarrierDraft(true), 'synthetic-owner',
        'Future boundary control.', CarbonImmutable::parse('2026-11-01T06:30:00Z'));
    $before = $release->fresh()->getAttributes();
    expect(fn () => app(CfbCurrentReleaseAuthority::class)->runLegacy(function () use ($release): void {
        DB::table('calculation_releases')->where('id', $release->id)->update(['approval_reason' => 'Uncommitted callback write.']);
        $this->travelTo(CarbonImmutable::parse('2026-11-01T06:45:00Z'));
    }))->toThrow(EloAdmissionRefused::class, 'cfb_prospective_cutover_cannot_resume_legacy');
    expect($release->fresh()->getAttributes())->toBe($before)->and(DB::connection()->transactionLevel())->toBe(0);
});

it('only accepts the genuinely absent release table as pre-platform legacy mode', function (): void {
    Schema::rename('calculation_releases', 'synthetic_absent_release_platform');
    try {
        expect(app(CfbCurrentReleaseAuthority::class)->runLegacy(fn () => 'pre-platform'))->toBe('pre-platform');
    } finally {
        Schema::rename('synthetic_absent_release_platform', 'calculation_releases');
    }
    expect(DB::connection()->transactionLevel())->toBe(0);
});

it('propagates a missing UTC column without entering the legacy callback', function (): void {
    Schema::table('calculation_releases', fn ($table) => $table->renameColumn('effective_at_utc', 'synthetic_missing_utc'));
    $entered = false;
    try {
        expect(fn () => app(CfbCurrentReleaseAuthority::class)->runLegacy(function () use (&$entered): void {
            $entered = true;
        }))->toThrow(PDOException::class);
    } finally {
        Schema::table('calculation_releases', fn ($table) => $table->renameColumn('synthetic_missing_utc', 'effective_at_utc'));
    }
    expect($entered)->toBeFalse()->and(DB::connection()->transactionLevel())->toBe(0);
});
