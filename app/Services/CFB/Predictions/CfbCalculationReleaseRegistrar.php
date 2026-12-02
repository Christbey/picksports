<?php

namespace App\Services\CFB\Predictions;

use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CalculationRelease;
use App\Services\CFB\Elo\CfbEloExecutionProfile;
use App\Services\CFB\Elo\CfbEloRuntimeConfiguration;
use App\Services\CFB\Signals\CfbFrozenSignalEvidence;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Predictions\CanonicalRulesReleaseRegistrar;
use App\Services\Predictions\ModelRunRecorder;
use App\Services\Sports\Elo\EloWriteTargetIdentity;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Throwable;

class CfbCalculationReleaseRegistrar
{
    public function __construct(
        private readonly CfbCalculationReleaseDefinition $definition,
        private readonly CanonicalRulesReleaseRegistrar $registrar,
        private readonly CfbFrozenSignalEvidence $frozenEvidence,
    ) {}

    public function register(
        string $semanticVersion = CfbCalculationReleaseDefinition::SEMANTIC_VERSION,
        bool $approve = false,
        string $actor = 'artisan',
        string $reason = 'CFB canonical rules release registration.',
        ?CarbonImmutable $effectiveAt = null,
        ?string $publicId = null,
        ?string $recoveryOrigin = null,
    ): CalculationRelease {
        if ($semanticVersion === CfbCalculationReleaseDefinition::SEMANTIC_VERSION) {
            if ($publicId !== null || $recoveryOrigin !== null) {
                throw new PredictionLifecycleException('Legacy CFB registration cannot accept prospective identity options.');
            }
            $this->frozenEvidence->resolve($this->definition->configuration(), CarbonImmutable::now());

            return $this->registrar->register($this->definition, CfbCalculator::class, CfbInputSnapshotBuilder::class, $semanticVersion, $approve, $actor, $reason, $effectiveAt);
        }
        $profile = CfbEloExecutionProfile::prospectiveFinalRecovery();
        if (! $profile->supportsReleaseVersion($semanticVersion)
            || ! is_string($publicId) || preg_match('/\A[0-7][0-9a-hjkmnp-tv-z]{25}\z/D', $publicId) !== 1
            || ($semanticVersion !== '1.11.2' && $semanticVersion !== '1.11.2+recovery.'.$publicId)
            || ($semanticVersion === '1.11.2' && $recoveryOrigin !== null)
            || ($semanticVersion !== '1.11.2' && (! is_string($recoveryOrigin)
                || preg_match('/\A[0-7][0-9a-hjkmnp-tv-z]{25}\z/D', $recoveryOrigin) !== 1 || $recoveryOrigin === $publicId))) {
            throw new PredictionLifecycleException('Explicit prospective CFB registration requires its stable lower-case public identity and separate recovery origin when applicable.');
        }
        $runtime = CfbEloRuntimeConfiguration::capture();
        $definition = CfbProspectiveCalculationReleaseDefinition::fromSource($this->definition, $semanticVersion);
        // The new baseline must fit the existing pin before any draft can be born.
        $this->frozenEvidence->resolve($definition->configuration(), CarbonImmutable::now('UTC'));
        $code = config('app.code_version');
        if (! is_string($code) || preg_match('/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/D', $code) !== 1
            || app(ModelRunRecorder::class)->codeVersion() !== $code) {
            throw new PredictionLifecycleException('Prospective CFB registration requires the configured source revision.');
        }
        $connection = DB::connection();
        $pdo = $connection->getPdo();
        if ($connection->transactionLevel() !== 0 || $pdo->inTransaction() || $connection->getTablePrefix() !== '') {
            throw new PredictionLifecycleException('Prospective CFB registration requires a fresh original owned store.');
        }
        $database = app('db');
        $defaultName = $database->getDefaultConnection();
        $connectionConfiguration = $connection->getConfig();
        $targets = app(EloWriteTargetIdentity::class);
        $target = $targets->describeOwned($connection, $pdo);
        $assertOwner = function () use ($connection, $pdo, $database, $defaultName, $connectionConfiguration, $targets, $target, $runtime): void {
            $runtime->assertUnchanged();
            if ($database->getDefaultConnection() !== $defaultName || DB::connection() !== $connection
                || $connection->getRawPdo() !== $pdo || $connection->getConfig() !== $connectionConfiguration
                || $connection->getTablePrefix() !== '' || $connection->transactionLevel() !== 1 || ! $pdo->inTransaction()
                || $targets->describeOwned($connection, $pdo) !== $target) {
                throw new PredictionLifecycleException('Prospective CFB registration changed its owned store.');
            }
        };
        try {
            $connection->beginTransaction();
            $assertOwner();
            $metadata = ['cfb_elo_execution' => [
                'write_target_fingerprint' => $target['fingerprint'], 'write_target_scope' => $target['scope'],
                'ledger_configuration_hash' => hash('sha256', json_encode($profile->ledgerConfiguration(config('cfb.elo')), JSON_THROW_ON_ERROR)),
                'execution_profile' => $profile->integrityConfiguration(),
            ]];
            if ($recoveryOrigin !== null) {
                $metadata['cfb_elo_recovery_origin_release_public_id'] = $recoveryOrigin;
            }
            $preflight = new CalculationRelease;
            $preflight->setConnection($connection->getName());
            $preflight->forceFill(['public_id' => $publicId, 'sport' => 'cfb', 'phase' => 'pregame',
                'calculator_name' => $definition->calculatorName(), 'release_type' => 'rules', 'semantic_version' => $semanticVersion,
                'configuration' => $definition->configuration(), 'configuration_hash' => app(CanonicalPayloadHasher::class)->hash($definition->configuration()),
                'input_schema_version' => $definition->inputSchemaVersion(), 'code_revision' => $code,
                'status' => 'draft', 'metadata' => $metadata]);
            app(CfbReleaseApprovalPolicy::class)->assertEvidence($preflight);
            $assertOwner();
            $release = $this->registrar->register($definition, CfbCalculator::class, CfbInputSnapshotBuilder::class,
                $semanticVersion, $approve, $actor, $reason, $effectiveAt, $metadata, $publicId);
            $assertOwner();
            $connection->commit();

            return $release;
        } catch (Throwable $error) {
            $this->abortOwned($connection, $pdo);
            throw $error;
        }
    }

    private function abortOwned(Connection $connection, \PDO $pdo): void
    {
        // Never ask Laravel to roll back a replacement PDO supplied by a callback.
        try {
            if ($connection->getRawPdo() === $pdo && $connection->transactionLevel() > 0) {
                $connection->rollBack(0);
            } elseif ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($connection->getRawPdo() === $pdo && ! $pdo->inTransaction() && $connection->transactionLevel() === 0) {
                return;
            }
        } catch (Throwable) {
            // Keep the original refusal, including when cleanup also fails.
        }
        try {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        } catch (Throwable) {
            // An explicit callback commit cannot be undone; never acknowledge the operation.
        }
        try {
            $connection->disconnect();
            if (app()->bound('db.transactions')) {
                app('db.transactions')->rollback($connection->getName(), 0);
            }
        } catch (Throwable) {
            // Framework cleanup failure cannot grant registration or approval authority.
        }
    }
}
