<?php

use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CalculationRelease;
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
    config(['app.code_version' => str_repeat('a', 40)]);
});
afterEach(fn () => $this->travelBack());

function cfbSyntheticProspectiveApprovalDraft(?string $corruption = null): CalculationRelease
{
    $profile = CfbEloExecutionProfile::prospectiveFinalRecovery();
    $configuration = $profile->releaseConfiguration(app(CfbCalculationReleaseDefinition::class)->configuration());
    $target = app(EloWriteTargetIdentity::class)->describe(DB::connection());
    $metadata = ['cfb_elo_execution' => ['write_target_fingerprint' => $target['fingerprint'],
        'write_target_scope' => $target['scope'],
        'ledger_configuration_hash' => hash('sha256', json_encode($profile->ledgerConfiguration(config('cfb.elo')), JSON_THROW_ON_ERROR)),
        'execution_profile' => $profile->integrityConfiguration()]];
    $publicId = strtolower((string) Str::ulid());
    $version = '1.11.2';
    $code = config('app.code_version');
    switch ($corruption) {
        case 'binding_missing':
            $metadata = [];
            break;
        case 'wrong_target':
            $metadata['cfb_elo_execution']['write_target_fingerprint'] = str_repeat('b', 64);
            break;
        case 'wrong_ledger':
            $metadata['cfb_elo_execution']['ledger_configuration_hash'] = str_repeat('b', 64);
            break;
        case 'wrong_source':
            $code = str_repeat('b', 40);
            break;
        case 'oversized_configured_source':
            config(['app.code_version' => str_repeat('a', 70)]);
            $code = str_repeat('a', 64);
            break;
        case 'recovery_own_id':
            $version = '1.11.2+recovery.'.strtolower((string) Str::ulid());
            $metadata['cfb_elo_recovery_origin_release_public_id'] = strtolower((string) Str::ulid());
            break;
        case 'incompatible_pin':
            $configuration['football_signals']['frozen_evidence'] = ['schema' => 'invalid-synthetic-pin'];
            break;
    }

    return CalculationRelease::factory()->create(['public_id' => $publicId, 'sport' => 'cfb', 'phase' => 'pregame',
        'calculator_name' => 'cfb-pregame-rules', 'release_type' => 'rules', 'semantic_version' => $version,
        'code_revision' => $code, 'configuration' => $configuration, 'metadata' => $metadata,
        'configuration_hash' => app(CanonicalPayloadHasher::class)->hash($configuration),
        'input_schema_version' => 'cfb-pregame-v1', 'status' => 'draft',
        'effective_at' => null, 'approved_at' => null, 'retired_at' => null, 'invalidated_at' => null,
        'effective_at_utc' => null, 'approved_at_utc' => null, 'retired_at_utc' => null, 'invalidated_at_utc' => null,
        'approved_by' => null, 'approval_reason' => null, 'invalidation_reason' => null]);
}

it('refuses incomplete prospective CFB domain evidence before ordinary manager approval', function (string $corruption): void {
    $draft = cfbSyntheticProspectiveApprovalDraft($corruption);
    $before = (array) DB::table('calculation_releases')->where('id', $draft->id)->first();
    expect(fn () => app(CalculationReleaseManager::class)->approve($draft, 'synthetic-owner', 'Synthetic domain refusal control.'))
        ->toThrow(PredictionLifecycleException::class);
    expect((array) DB::table('calculation_releases')->where('id', $draft->id)->first())->toBe($before)
        ->and(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
})->with(['binding_missing', 'wrong_target', 'wrong_ledger', 'wrong_source', 'recovery_own_id', 'incompatible_pin', 'oversized_configured_source']);

it('approves a complete synthetic prospective CFB draft through the ordinary manager', function (): void {
    $draft = cfbSyntheticProspectiveApprovalDraft();
    $approved = app(CalculationReleaseManager::class)->approve($draft, 'synthetic-owner', 'Synthetic valid prospective approval.');
    expect($approved->status)->toBe('approved')->and($approved->configuration_hash)->toBe($draft->configuration_hash)
        ->and($approved->metadata)->toBe($draft->metadata)->and($approved->approved_by)->toBe('synthetic-owner')
        ->and($approved->effective_at_utc->equalTo(now()->utc()))->toBeTrue()
        ->and($approved->approved_at_utc->equalTo(now()->utc()))->toBeTrue()
        ->and(DB::connection()->transactionLevel())->toBe(0);
});

it('refuses configuration changes during prospective approval persistence', function (string $path): void {
    $draft = cfbSyntheticProspectiveApprovalDraft();
    $before = (array) DB::table('calculation_releases')->where('id', $draft->id)->first();
    $original = config($path);
    $dispatcher = CalculationRelease::getEventDispatcher();
    CalculationRelease::setEventDispatcher(clone $dispatcher);
    CalculationRelease::updated(function () use ($path, $original): void {
        config([$path => $path === 'app.code_version' ? str_repeat('b', 40) : (float) $original + 1]);
    });
    try {
        expect(fn () => app(CalculationReleaseManager::class)->approve($draft, 'synthetic-owner', 'Synthetic runtime persistence control.'))
            ->toThrow(PredictionLifecycleException::class);
        expect((array) DB::table('calculation_releases')->where('id', $draft->id)->first())->toBe($before)
            ->and(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
    } finally {
        CalculationRelease::setEventDispatcher($dispatcher);
        config([$path => $original]);
    }
})->with(['app.code_version', 'cfb.elo.base_k_factor']);
