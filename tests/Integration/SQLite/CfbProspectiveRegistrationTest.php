<?php

use App\Exceptions\EloAdmissionRefused;
use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CalculationRelease;
use App\Models\CFB\Team;
use App\Services\CFB\Elo\CfbEloExecutionProfile;
use App\Services\CFB\Predictions\CfbCalculationReleaseDefinition;
use App\Services\CFB\Predictions\CfbCalculationReleaseRegistrar;
use App\Services\CFB\Predictions\CfbProspectiveCalculationReleaseDefinition;
use App\Services\CFB\Signals\CfbFootballSignalEvidence;
use App\Services\CFB\Signals\CfbFootballSignalModel;
use App\Services\CFB\Signals\CfbFrozenSignalEvidence;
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

it('preserves the old default draft and configuration without prospective bindings', function (): void {
    $definition = app(CfbCalculationReleaseDefinition::class);
    $before = $definition->configuration();
    $release = app(CfbCalculationReleaseRegistrar::class)->register();
    expect($release->semantic_version)->toBe('1.11.1')->and($release->status)->toBe('draft')
        ->and(app(CanonicalPayloadHasher::class)->encode($release->configuration))->toBe(app(CanonicalPayloadHasher::class)->encode($before))->and($release->metadata)->not->toHaveKey('cfb_elo_execution')
        ->and($definition->configuration())->toBe($before)->and($release->approved_at_utc)->toBeNull();
});

it('binds a prospective draft before birth and preserves the exact row on idempotent retry', function (): void {
    $id = strtolower((string) Str::ulid());
    $definition = app(CfbCalculationReleaseDefinition::class);
    $legacy = $definition->configuration();
    $release = app(CfbCalculationReleaseRegistrar::class)->register('1.11.2', publicId: $id);
    $row = (array) DB::table('calculation_releases')->where('id', $release->id)->first();
    $repeat = app(CfbCalculationReleaseRegistrar::class)->register('1.11.2', publicId: $id);
    $profile = CfbEloExecutionProfile::prospectiveFinalRecovery();
    $target = app(EloWriteTargetIdentity::class)->describe(DB::connection());
    expect($repeat->id)->toBe($release->id)->and($release->status)->toBe('draft')
        ->and($release->public_id)->toBe($id)->and($release->approved_by)->toBeNull()
        ->and($release->configuration_hash)->toBe(app(CanonicalPayloadHasher::class)->hash($profile->releaseConfiguration($legacy)))
        ->and($release->metadata['cfb_elo_execution'])->toBe([
            'write_target_fingerprint' => $target['fingerprint'], 'write_target_scope' => $target['scope'],
            'ledger_configuration_hash' => hash('sha256', json_encode($profile->ledgerConfiguration(config('cfb.elo')), JSON_THROW_ON_ERROR)),
            'execution_profile' => $profile->integrityConfiguration(),
        ])->and((array) DB::table('calculation_releases')->where('id', $release->id)->first())->toBe($row)
        ->and($definition->configuration())->toBe($legacy)->and(DB::connection()->transactionLevel())->toBe(0);
});

it('uses ordinary independent approval for a prospective release and its recovery child', function (): void {
    $registrar = app(CfbCalculationReleaseRegistrar::class);
    $parent = $registrar->register('1.11.2', true, 'synthetic-owner', 'Synthetic reviewed prospective release.', publicId: strtolower((string) Str::ulid()));
    expect($parent->status)->toBe('approved')->and($parent->approved_at_utc)->not->toBeNull();
    app(CalculationReleaseManager::class)->retire($parent);
    $id = strtolower((string) Str::ulid());
    $child = $registrar->register('1.11.2+recovery.'.$id, publicId: $id, recoveryOrigin: $parent->public_id);
    expect($child->status)->toBe('draft')->and($child->approved_by)->toBeNull()
        ->and($child->metadata['cfb_elo_recovery_origin_release_public_id'])->toBe($parent->public_id);
    $child = $registrar->register('1.11.2+recovery.'.$id, true, 'synthetic-child-owner', 'Independent reviewed recovery.', publicId: $id, recoveryOrigin: $parent->public_id);
    expect($child->status)->toBe('approved')->and($child->approved_by)->toBe('synthetic-child-owner')
        ->and($child->id)->not->toBe($parent->id)->and($parent->fresh()->status)->toBe('retired')
        ->and(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
});

it('refuses invalid prospective registration before any row is persisted', function (string $state): void {
    $id = strtolower((string) Str::ulid());
    $origin = null;
    $version = '1.11.2';
    if ($state === 'missing_id') {
        $id = null;
    }
    if ($state === 'upper_id') {
        $id = strtoupper($id);
    }
    if ($state === 'wrong_version') {
        $version = '1.11.3';
    }
    if ($state === 'missing_origin') {
        $version = '1.11.2+recovery.'.$id;
    }
    if ($state === 'self_origin') {
        $version = '1.11.2+recovery.'.$id;
        $origin = $id;
    }
    if ($state === 'unknown_origin') {
        $version = '1.11.2+recovery.'.$id;
        $origin = strtolower((string) Str::ulid());
    }
    if ($state === 'unexpected_origin') {
        $origin = strtolower((string) Str::ulid());
    }
    if ($state === 'missing_code') {
        config(['app.code_version' => null]);
    }
    if ($state === 'truncated_code') {
        config(['app.code_version' => str_repeat('a', 70)]);
    }
    if ($state === 'legacy_options') {
        $version = '1.11.1';
    }
    expect(fn () => app(CfbCalculationReleaseRegistrar::class)->register($version, publicId: $id, recoveryOrigin: $origin))->toThrow(PredictionLifecycleException::class);
    expect(CalculationRelease::count())->toBe(0)->and(DB::connection()->transactionLevel())->toBe(0)
        ->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
})->with(['missing_id', 'upper_id', 'wrong_version', 'missing_origin', 'self_origin', 'unknown_origin', 'unexpected_origin', 'missing_code', 'truncated_code', 'legacy_options']);

it('refuses an unusable frozen pin before creating a prospective draft', function (): void {
    config(['cfb.predictions.football_signals.frozen_evidence' => ['schema' => 'bad-synthetic-pin']]);
    expect(fn () => app(CfbCalculationReleaseRegistrar::class)->register('1.11.2', publicId: strtolower((string) Str::ulid())))
        ->toThrow(InvalidArgumentException::class);
    expect(CalculationRelease::count())->toBe(0)->and(DB::connection()->transactionLevel())->toBe(0);
});

it('freezes the explicit definition without changing the published source definition', function (): void {
    $source = app(CfbCalculationReleaseDefinition::class);
    $legacy = $source->configuration();
    $frozen = CfbProspectiveCalculationReleaseDefinition::fromSource($source, '1.11.2');
    $configuration = $frozen->configuration();
    $copy = $configuration;
    $copy['inputs']['elo_integrity']['model_version'] = 'corrupt-local-copy';
    expect($frozen->configuration())->toBe($configuration)->and($source->configuration())->toBe($legacy)
        ->and($frozen->semanticVersion())->toBe('1.11.2');
});

it('refuses callback runtime drift and rolls back the newly born draft', function (): void {
    $dispatcher = CalculationRelease::getEventDispatcher();
    CalculationRelease::setEventDispatcher(clone $dispatcher);
    $original = config('cfb.elo.base_k_factor');
    CalculationRelease::created(fn () => config(['cfb.elo.base_k_factor' => (float) $original + 1]));
    try {
        expect(fn () => app(CfbCalculationReleaseRegistrar::class)->register('1.11.2', publicId: strtolower((string) Str::ulid())))
            ->toThrow(EloAdmissionRefused::class, 'cfb_elo_configuration_changed_during_operation');
        expect(CalculationRelease::count())->toBe(0)->and(DB::connection()->transactionLevel())->toBe(0)
            ->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
    } finally {
        CalculationRelease::setEventDispatcher($dispatcher);
        config(['cfb.elo.base_k_factor' => $original]);
    }
});

it('does not reuse or retag a genuine frozen artifact from the old baseline', function (): void {
    $configuration = app(CfbCalculationReleaseDefinition::class)->configuration();
    $evidence = ['version' => CfbFootballSignalModel::VERSION,
        'baseline_hash' => CfbFootballSignalEvidence::baselineHash($configuration),
        'catalog_hash' => CfbFootballSignalEvidence::catalogHash($configuration['football_signals']['catalog']),
        'feature_policy' => $configuration['football_signals']['feature_policy'],
        'training_policy' => $configuration['football_signals']['training_policy'],
        'as_of' => now()->subDay()->toIso8601String(), 'latest_source_observed_at' => null,
        'signals' => [], 'joint_models' => ['spread' => ['status' => 'insufficient_evidence', 'coefficients' => []]]];
    $artifact = app(CfbFrozenSignalEvidence::class)->freeze($evidence, $configuration, now()->subHour()->toImmutable(), 'synthetic-stored-source');
    config(['cfb.predictions.football_signals.frozen_evidence' => $artifact]);
    $legacy = app(CfbCalculationReleaseRegistrar::class)->register();
    $row = (array) DB::table('calculation_releases')->where('id', $legacy->id)->first();
    expect(fn () => app(CfbCalculationReleaseRegistrar::class)->register('1.11.2', publicId: strtolower((string) Str::ulid())))
        ->toThrow(InvalidArgumentException::class);
    expect(CalculationRelease::count())->toBe(1)->and((array) DB::table('calculation_releases')->where('id', $legacy->id)->first())->toBe($row)
        ->and(config('cfb.predictions.football_signals.frozen_evidence'))->toBe($artifact);
});

it('keeps the CLI default draft and permits explicit prospective draft registration', function (): void {
    $this->artisan('cfb:register-calculation-release')->assertSuccessful();
    $id = strtolower((string) Str::ulid());
    $this->artisan('cfb:register-calculation-release', ['--release-version' => '1.11.2', '--release-public-id' => $id])->assertSuccessful();
    expect(CalculationRelease::where('semantic_version', '1.11.1')->sole()->status)->toBe('draft')
        ->and(CalculationRelease::where('public_id', $id)->sole()->status)->toBe('draft');
});

it('retains explicit CLI approval and contradictory option refusal', function (): void {
    $id = strtolower((string) Str::ulid());
    $this->artisan('cfb:register-calculation-release', ['--release-version' => '1.11.2', '--release-public-id' => $id,
        '--approve' => true, '--draft' => true])->assertExitCode(2);
    expect(CalculationRelease::count())->toBe(0);
    $this->artisan('cfb:register-calculation-release', ['--release-version' => '1.11.2', '--release-public-id' => $id,
        '--approve' => true, '--actor' => 'synthetic-cli-owner', '--reason' => 'Reviewed synthetic CLI release.'])->assertSuccessful();
    expect(CalculationRelease::where('public_id', $id)->sole()->approved_by)->toBe('synthetic-cli-owner');
});

it('refuses a caller transaction without changing its business row or transaction', function (): void {
    $connection = DB::connection();
    $connection->beginTransaction();
    try {
        $team = Team::factory()->create(['elo_rating' => 1500]);
        $before = $team->fresh()->getAttributes();
        expect(fn () => app(CfbCalculationReleaseRegistrar::class)->register('1.11.2', publicId: strtolower((string) Str::ulid())))
            ->toThrow(PredictionLifecycleException::class, 'fresh original owned store');
        expect($team->fresh()->getAttributes())->toBe($before)->and(CalculationRelease::count())->toBe(0)
            ->and($connection->transactionLevel())->toBe(1)->and($connection->getPdo()->inTransaction())->toBeTrue();
    } finally {
        $connection->rollBack();
    }
});

it('rolls back a new draft when callbacks leak a frame or redirect the namespace', function (string $state): void {
    $dispatcher = CalculationRelease::getEventDispatcher();
    CalculationRelease::setEventDispatcher(clone $dispatcher);
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    CalculationRelease::created(function () use ($state, $connection): void {
        if ($state === 'frame') {
            $connection->beginTransaction();
        } else {
            $connection->setTablePrefix('synthetic_redirect_');
        }
    });
    try {
        expect(fn () => app(CfbCalculationReleaseRegistrar::class)->register('1.11.2', publicId: strtolower((string) Str::ulid())))
            ->toThrow(PredictionLifecycleException::class);
    } finally {
        CalculationRelease::setEventDispatcher($dispatcher);
        $connection->setTablePrefix('');
    }
    expect((int) $pdo->query('SELECT COUNT(*) FROM calculation_releases')->fetchColumn())->toBe(0)
        ->and($connection->getRawPdo())->toBe($pdo)->and($connection->transactionLevel())->toBe(0)
        ->and($pdo->inTransaction())->toBeFalse();
})->with(['frame', 'namespace']);
