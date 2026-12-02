<?php

namespace App\Services\CFB\Predictions;

use App\Exceptions\EloAdmissionRefused;
use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CalculationRelease;
use App\Services\CFB\Elo\CfbEloExecutionProfile;
use App\Services\CFB\Elo\CfbEloProfileRouter;
use App\Services\CFB\Elo\CfbEloReleaseClock;
use App\Services\CFB\Elo\CfbEloReleaseReadStore;
use App\Services\CFB\Elo\CfbEloRuntimeConfiguration;
use App\Services\CFB\Signals\CfbFrozenSignalEvidence;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Predictions\ModelRunRecorder;
use App\Services\Sports\Elo\EloWriteTargetIdentity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Domain admission for an ordinary Manager approval; never supplies lifecycle authority. */
final class CfbReleaseApprovalPolicy
{
    public function __construct(
        private readonly CanonicalPayloadHasher $hasher,
        private readonly CfbEloProfileRouter $router,
        private readonly CfbFrozenSignalEvidence $signals,
        private readonly EloWriteTargetIdentity $targets,
        private readonly ModelRunRecorder $recorder,
    ) {}

    public function assertContext(?CfbEloRuntimeConfiguration $context): void
    {
        if ($context === null) {
            $this->refuse('CFB approval runtime context is unavailable.');
        }
        try {
            $context->assertUnchanged();
        } catch (EloAdmissionRefused $error) {
            throw new PredictionLifecycleException('CFB approval runtime configuration changed.', previous: $error);
        }
    }

    public function assertEvidence(CalculationRelease $release): void
    {
        if ($release->sport !== 'cfb' || $release->phase !== 'pregame') {
            return;
        }
        $configuration = $release->configuration ?? [];
        $metadata = $release->metadata ?? [];
        $marked = data_get($configuration, 'inputs.elo_integrity.model_version') === 'cfb-elo-2.0.3'
            || array_key_exists('start_evidence_policy', data_get($configuration, 'inputs.elo_integrity', []))
            || array_key_exists('cfb_elo_execution', $metadata)
            || array_key_exists('cfb_elo_recovery_origin_release_public_id', $metadata)
            || str_starts_with($release->semantic_version, '1.11.2');
        if (! $marked && ($release->calculator_name !== 'cfb-pregame-rules' || $release->release_type !== 'rules')) {
            return;
        }
        try {
            $row = ['sport' => $release->sport, 'phase' => $release->phase,
                'calculator_name' => $release->calculator_name, 'semantic_version' => $release->semantic_version,
                'configuration_hash' => $release->configuration_hash, 'configuration' => $configuration];
            if ($release->release_type !== 'rules' || $release->input_schema_version !== 'cfb-pregame-v1') {
                $this->refuse('CFB canonical approval requires its supported rules calculator and schema.');
            }
            $profile = $this->router->forFrozenRelease($row, $release->configuration_hash);
            $this->signals->resolve($configuration, CarbonImmutable::now('UTC'));
            if (! $marked && $profile->name === 'source147-v1-clock') {
                return;
            }
            if ($profile->name !== 'prospective-final-recovery-v3') {
                $this->refuse('CFB prospective approval requires the exact supported profile.');
            }
            $code = config('app.code_version');
            if (! is_string($code) || preg_match('/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/D', $code) !== 1
                || $this->recorder->codeVersion() !== $code || $release->code_revision !== $code) {
                $this->refuse('CFB prospective approval requires the configured source revision.');
            }
            $compiled = $profile->releaseConfiguration(app(CfbCalculationReleaseDefinition::class)->configuration());
            if (! hash_equals($release->configuration_hash, $this->hasher->hash($compiled))) {
                $this->refuse('CFB prospective approval differs from the compiled frozen configuration.');
            }
            $connection = $release->getConnection();
            $pdo = $connection->getPdo();
            $depth = $connection->transactionLevel();
            if ($depth < 1 || DB::connection() !== $connection || $connection->getTablePrefix() !== '' || ! $pdo->inTransaction()) {
                $this->refuse('CFB prospective approval requires the original owned store.');
            }
            $target = $this->targets->describeOwned($connection, $pdo);
            $expected = ['write_target_fingerprint' => $target['fingerprint'], 'write_target_scope' => $target['scope'],
                'ledger_configuration_hash' => hash('sha256', json_encode($profile->ledgerConfiguration(config('cfb.elo')), JSON_THROW_ON_ERROR)),
                'execution_profile' => $profile->integrityConfiguration()];
            if (! is_array($metadata['cfb_elo_execution'] ?? null)
                || $this->hasher->encode($metadata['cfb_elo_execution']) !== $this->hasher->encode($expected)) {
                $this->refuse('CFB prospective approval has incomplete or conflicting execution bindings.');
            }
            if ($release->semantic_version === '1.11.2') {
                if (array_key_exists('cfb_elo_recovery_origin_release_public_id', $metadata)) {
                    $this->refuse('A first prospective CFB release cannot claim a recovery origin.');
                }
            } else {
                $origin = $metadata['cfb_elo_recovery_origin_release_public_id'] ?? null;
                if (substr($release->semantic_version, strlen('1.11.2+recovery.')) !== $release->public_id
                    || ! is_string($origin) || preg_match('/\A[0-7][0-9a-hjkmnp-tv-z]{25}\z/D', $origin) !== 1
                    || $origin === $release->public_id) {
                    $this->refuse('CFB recovery approval requires its own release identity and a separate origin.');
                }
                $this->assertOrigin($release, $origin, $profile);
            }
            if ($connection->getRawPdo() !== $pdo || $connection->transactionLevel() !== $depth || ! $pdo->inTransaction()
                || $this->targets->describeOwned($connection, $pdo) !== $target) {
                $this->refuse('CFB prospective approval store changed.');
            }
        } catch (EloAdmissionRefused|\InvalidArgumentException|\JsonException $error) {
            throw new PredictionLifecycleException('CFB release approval evidence is invalid: '.$error->getMessage(), previous: $error);
        }
    }

    /** Read immutable closed provenance without child-X -> origin-S lock inversion. */
    private function assertOrigin(CalculationRelease $child, string $publicId, CfbEloExecutionProfile $profile): void
    {
        $connection = $child->getConnection();
        $pdo = $connection->getPdo();
        $depth = $connection->transactionLevel();
        $fields = ['id', 'public_id', 'sport', 'phase', 'calculator_name', 'release_type', 'semantic_version',
            'code_revision', 'configuration_hash', 'input_schema_version', 'status', 'effective_at', 'approved_at',
            'retired_at', 'invalidated_at', 'effective_at_utc', 'approved_at_utc', 'retired_at_utc', 'invalidated_at_utc', 'approved_by'];
        $fields = array_map(fn (string $field): string => 'calculation_releases.'.$field.' as '.$field, $fields);
        foreach (CfbEloReleaseReadStore::BYTE_LIMITS as $field => $cap) {
            $column = $connection->getQueryGrammar()->wrap('calculation_releases.'.$field);
            $length = $connection->getDriverName() === 'sqlite' ? 'length(CAST('.$column.' AS BLOB))' : 'LENGTH('.$column.')';
            $fields[] = $connection->raw('CASE WHEN '.$length.' <= '.$cap.' THEN '.$column.' ELSE NULL END AS '.$connection->getQueryGrammar()->wrap($field));
            $fields[] = $connection->raw($length.' AS '.$connection->getQueryGrammar()->wrap('guard_bytes_'.$field));
        }
        $query = $connection->table('calculation_releases')->select($fields)->where('public_id', $publicId)->limit(2);
        $statement = $pdo->prepare($query->toSql());
        $statement->execute($connection->prepareBindings($query->getBindings()));
        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
        if ($connection->getRawPdo() !== $pdo || $connection->transactionLevel() !== $depth || ! $pdo->inTransaction() || count($rows) !== 1) {
            $this->refuse('CFB recovery origin is unavailable on the owned store.');
        }
        $row = $rows[0];
        foreach (CfbEloReleaseReadStore::BYTE_LIMITS as $field => $cap) {
            if (($row['guard_bytes_'.$field] ?? 0) > $cap) {
                $this->refuse('CFB recovery origin exceeds its evidence budget.');
            }
        }
        $now = CarbonImmutable::now('UTC');
        $past = static fn ($value): bool => CfbEloReleaseClock::knownPast($value, $now);
        $closed = ($row['status'] === 'retired' && $row['retired_at'] !== null && $past($row['retired_at_utc'])
            && $row['invalidated_at'] === null && $row['invalidated_at_utc'] === null)
            || ($row['status'] === 'invalidated' && $row['invalidated_at'] !== null && $past($row['invalidated_at_utc']));
        if (! $closed || $row['sport'] !== 'cfb' || $row['phase'] !== 'pregame' || $row['release_type'] !== 'rules'
            || $row['calculator_name'] !== 'cfb-pregame-rules' || $row['input_schema_version'] !== 'cfb-pregame-v1'
            || ! $profile->supportsReleaseVersion($row['semantic_version']) || ! $past($row['effective_at_utc']) || ! $past($row['approved_at_utc'])
            || ! is_string($row['approved_by']) || trim($row['approved_by']) === ''
            || ! is_string($row['approval_reason']) || trim($row['approval_reason']) === ''
            || ! is_string($row['code_revision']) || preg_match('/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/D', $row['code_revision']) !== 1
            || ($row['semantic_version'] !== '1.11.2' && substr($row['semantic_version'], strlen('1.11.2+recovery.')) !== $row['public_id'])) {
            $this->refuse('CFB recovery requires a closed genuinely approved supported origin.');
        }
        $configuration = json_decode($row['configuration'], true, 64, JSON_THROW_ON_ERROR);
        $metadata = json_decode($row['metadata'], true, 32, JSON_THROW_ON_ERROR);
        $binding = $metadata['cfb_elo_execution'] ?? null;
        if (! is_array($binding) || count($binding) !== 4
            || ! is_string($binding['write_target_fingerprint'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/D', $binding['write_target_fingerprint']) !== 1
            || ! is_string($binding['ledger_configuration_hash'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/D', $binding['ledger_configuration_hash']) !== 1
            || ! in_array($binding['write_target_scope'] ?? null, config('app.env') === 'testing' ? ['physical_database', 'process_local_memory'] : ['physical_database'], true)
            || $this->hasher->encode($binding['execution_profile'] ?? null) !== $this->hasher->encode($profile->integrityConfiguration())
            || $this->router->forFrozenRelease([...$row, 'configuration' => $configuration], $row['configuration_hash'])->name !== $profile->name) {
            $this->refuse('CFB recovery origin has invalid immutable bindings.');
        }
        $this->signals->resolve($configuration, CarbonImmutable::parse($row['approved_at_utc'], 'UTC'));
    }

    private function refuse(string $reason): never
    {
        throw new PredictionLifecycleException($reason);
    }
}
