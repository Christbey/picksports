<?php

namespace App\Services\CFB\Elo;

use App\Exceptions\EloAdmissionRefused;
use App\Services\CFB\Predictions\CfbCalculationReleaseDefinition;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Sports\Elo\EloWriteTargetIdentity;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PDO;
use Throwable;
use WeakMap;

/** Prospective current authority only. Never approves, registers, retires or invalidates a release. */
final class CfbCurrentReleaseAuthority
{
    private WeakMap $prepared;

    public function __construct(private readonly CanonicalPayloadHasher $hasher,
        private readonly EloWriteTargetIdentity $targets, private readonly CfbEloProfileRouter $router)
    {
        $this->prepared = new WeakMap;
    }

    /** Expectations bind operator-reviewed source and target; they do not confer approval. */
    public function prepare(array $expected, CfbEloExecutionProfile $profile): object
    {
        $expected = CfbCurrentReleaseExpectation::fromArray($expected)->toArray();
        if ($profile->name !== CfbEloExecutionProfile::prospectiveFinalRecovery()->name) {
            $this->refuse('cfb_current_release_expectation_invalid');
        }
        $connection = DB::connection();
        $pdo = $connection->getPdo();
        if (! $pdo instanceof PDO || $connection->transactionLevel() !== 0 || $pdo->inTransaction()) {
            $this->refuse('cfb_current_release_requires_fresh_entry');
        }
        $state = ['connection' => $connection, 'pdo' => $pdo, 'expected' => $expected, 'profile' => $profile,
            'deadline' => hrtime(true) + 60_000_000_000,
            'runtime_configuration' => CfbEloRuntimeConfiguration::capture()];
        $this->assertRuntime($state, false);
        $target = $this->targets->describeOwned($connection, $pdo);
        if ($connection->getRawPdo() !== $pdo || ! hash_equals($expected['write_target_fingerprint'], $target['fingerprint'])) {
            $this->refuse('cfb_current_release_target_changed');
        }
        $state['target_scope'] = $target['scope'];
        $state['raw_signature'] = $this->rawSignature($state);
        $token = new \stdClass;
        $this->prepared[$token] = $state;

        return $token;
    }

    /** Cache precedes SQL; the Release shared lock precedes every callback Event/Game/source lock. */
    public function runPrepared(object $token, Closure $operation): mixed
    {
        if (! isset($this->prepared[$token])) {
            $this->refuse('cfb_current_release_preparation_missing');
        }
        $state = $this->prepared[$token];
        unset($this->prepared[$token]); // One use, including refused/failed entries.
        if (hrtime(true) > $state['deadline']) {
            $this->refuse('cfb_current_release_preparation_expired');
        }
        $this->assertRuntime($state, false);

        return Cache::lock('cfb-elo-integrity-write', 600)->block(15, function () use ($state, $operation) {
            if (hrtime(true) > $state['deadline']) {
                $this->refuse('cfb_current_release_preparation_expired');
            }
            $this->assertRuntime($state, false);
            try {
                return $state['connection']->transaction(function () use ($state, $operation) {
                    try {
                        $this->assertRuntime($state, true);
                        $before = $this->currentRelease($state);
                        $result = $operation();
                        $this->assertRuntime($state, true);
                        if ($before !== $this->currentRelease($state)) {
                            $this->refuse('cfb_current_release_changed_during_operation');
                        }

                        return $result;
                    } catch (Throwable $error) {
                        // Run before Laravel's exception handler could roll back a substituted PDO.
                        $this->abortOwned($state);
                        throw $error;
                    }
                }, $state['attempts'] ?? 1);
            } catch (Throwable $error) {
                $this->abortOwned($state);
                throw $error;
            }
        });
    }

    /** Legacy writes share the same owner protocol; a started prospective cutover is irreversible. */
    public function runLegacy(Closure $operation, int $attempts = 1): mixed
    {
        $connection = DB::connection();
        $pdo = $connection->getPdo();
        if (! $pdo instanceof PDO || $connection->transactionLevel() !== 0 || $pdo->inTransaction()
            || $connection->getTablePrefix() !== '') {
            $this->refuse('cfb_current_release_requires_fresh_entry');
        }
        $configuration = CfbEloRuntimeConfiguration::capture();
        $target = $this->targets->describeOwned($connection, $pdo);
        if (! in_array($attempts, [1, 3], true)) {
            $this->refuse('cfb_legacy_retry_policy_invalid');
        }
        $state = ['connection' => $connection, 'pdo' => $pdo, 'legacy' => true, 'attempts' => $attempts,
            'expected' => ['code_revision' => config('app.code_version'), 'write_target_fingerprint' => $target['fingerprint']],
            'target_scope' => $target['scope'], 'profile' => CfbEloExecutionProfile::source147(),
            'deadline' => hrtime(true) + 60_000_000_000, 'runtime_configuration' => $configuration];
        $this->assertRuntime($state, false);
        $state['raw_signature'] = $this->rawSignature($state);
        $token = new \stdClass;
        $this->prepared[$token] = $state;

        return $this->runPrepared($token, $operation);
    }

    private function legacyRelease(array $state): string
    {
        $now = CarbonImmutable::now('UTC');
        try {
            // The negative predicate is locked before business rows, including on an empty table.
            $started = $this->releaseRows($state,
                fn ($query) => CfbEloReleaseSelection::started($query, $now), true);
            $current = $this->releaseRows($state,
                fn ($query) => CfbEloReleaseSelection::current($query, $now), true);
        } catch (\PDOException $error) {
            $this->assertRuntime($state, true);
            if (CfbEloReleaseSelection::missingPlatformTable($error, $state['connection']->getDriverName())) {
                return $this->hasher->hash(['platform' => 'absent']);
            }
            throw $error;
        }
        CfbEloReleaseSelection::assertPayloadBudget($started);
        CfbEloReleaseSelection::assertPayloadBudget($current);
        if ($started !== []) {
            $this->refuse('cfb_prospective_cutover_cannot_resume_legacy');
        }
        if (count($current) > 1) {
            $this->refuse('cfb_current_release_not_unique');
        }
        if ($current !== []) {
            $row = $current[0];
            if ($row['status'] !== 'approved' || $row['release_type'] !== 'rules') {
                $this->refuse('cfb_legacy_release_not_approved');
            }
            $configuration = json_decode($row['configuration'], true, 64, JSON_THROW_ON_ERROR);
            $projection = [...$row, 'configuration' => $configuration,
                'metadata' => json_decode($row['metadata'] ?? 'null', true, 32, JSON_THROW_ON_ERROR)];
            if (! $this->router->isPreIntegrityRelease($projection, $row['configuration_hash'])) {
                $profile = $this->router->forFrozenRelease($projection, $row['configuration_hash']);
                if ($profile->name !== CfbEloExecutionProfile::source147()->name) {
                    $this->refuse('cfb_prospective_cutover_cannot_resume_legacy');
                }
            }
        }

        return $this->hasher->hash(['current' => $current, 'started' => $started]);
    }

    private function abortOwned(array $state): void
    {
        $connection = $state['connection'];
        $pdo = $state['pdo'];
        try {
            if ($connection->getRawPdo() === $pdo && $connection->transactionLevel() > 0) {
                // PDO already resolved and identical: this cannot create a replacement connection.
                $connection->rollBack(0);
            } elseif ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($connection->getRawPdo() === $pdo && ! $pdo->inTransaction() && $connection->transactionLevel() === 0) {
                return;
            }
        } catch (Throwable) {
            // Refusal remains refusal; a broken PDO cannot prove rollback of already-ended writes.
        }
        try {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        } catch (Throwable) {
            // Preserve the first operation error.
        }
        try {
            $connection->disconnect();
            if (app()->bound('db.transactions')) {
                app('db.transactions')->rollback($connection->getName(), 0);
            }
        } catch (Throwable) {
            // Failed framework cleanup cannot turn the refused operation into an acknowledgment.
        }
    }

    private function assertRuntime(array $state, bool $active): void
    {
        $state['runtime_configuration']->assertUnchanged();
        $connection = $state['connection'];
        $pdo = $state['pdo'];
        if (DB::connection() !== $connection || $connection->getRawPdo() !== $pdo
            || $connection->getTablePrefix() !== ''
            || $connection->transactionLevel() !== ($active ? 1 : 0) || $pdo->inTransaction() !== $active
            || config('app.code_version') !== $state['expected']['code_revision']) {
            $this->refuse('cfb_current_release_runtime_or_transaction_changed');
        }
        if (! ($state['legacy'] ?? false)) {
            $configuration = $state['profile']->releaseConfiguration(app(CfbCalculationReleaseDefinition::class)->configuration());
            $ledger = $state['profile']->ledgerConfiguration(config('cfb.elo'));
            if (! hash_equals($state['expected']['configuration_hash'], $this->hasher->hash($configuration))
                || ! hash_equals($state['expected']['ledger_configuration_hash'], hash('sha256', json_encode($ledger, JSON_THROW_ON_ERROR)))) {
                $this->refuse('cfb_current_release_runtime_configuration_changed');
            }
        }
        if (isset($state['raw_signature']) && $state['raw_signature'] !== $this->rawSignature($state)) {
            $this->refuse('cfb_current_release_target_or_session_changed');
        }
    }

    /** All repeat observations use the captured raw PDO, which cannot reconnect. */
    private function rawSignature(array $state): string
    {
        $connection = $state['connection'];
        $pdo = $state['pdo'];
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $environment = config('app.env');
        if ($driver !== $connection->getDriverName() || ! is_string($environment) || trim($environment) === '') {
            $this->refuse('cfb_current_release_target_unavailable');
        }
        if ($driver === 'mysql') {
            $row = $pdo->query('SELECT @@server_uuid AS server_uuid, DATABASE() AS database_name, @@transaction_isolation AS isolation_level, @@session.time_zone AS session_timezone')->fetch(PDO::FETCH_ASSOC);
            if (! is_array($row) || ! is_string($row['server_uuid'] ?? null)
                || preg_match('/\A[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/iD', $row['server_uuid']) !== 1
                || ! is_string($row['database_name'] ?? null) || $row['database_name'] === ''
                || ($row['isolation_level'] ?? null) !== 'REPEATABLE-READ'
                || ! is_string($row['session_timezone'] ?? null) || $row['session_timezone'] === '' || strlen($row['session_timezone']) > 128) {
                $this->refuse('cfb_current_release_target_or_isolation_unsupported');
            }
            $physical = $this->hasher->hash(['driver' => $driver, 'server_uuid' => strtolower($row['server_uuid']),
                'database' => $row['database_name'], 'environment' => $environment]);
            if (! hash_equals($state['expected']['write_target_fingerprint'], $physical)) {
                $this->refuse('cfb_current_release_target_changed');
            }
        } elseif ($driver === 'sqlite' && $environment === 'testing') {
            $rows = $pdo->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC);
            $row = collect($rows)->first(fn ($item) => ($item['name'] ?? null) === 'main');
            if (! is_array($row) || ! is_string($row['file'] ?? null)) {
                $this->refuse('cfb_current_release_target_unavailable');
            }
        } else {
            $this->refuse('cfb_current_release_driver_unsupported');
        }

        return $this->hasher->hash(['driver' => $driver, 'environment' => $environment, 'target' => $row]);
    }

    private function currentRelease(array $state): string
    {
        $this->assertRuntime($state, true);
        if ($state['legacy'] ?? false) {
            return $this->legacyRelease($state);
        }
        $now = CarbonImmutable::now('UTC');
        $rows = $this->releaseRows($state, function ($query) use ($now): void {
            $query->where('sport', 'cfb')->where('phase', 'pregame')
                ->whereIn('status', ['approved', 'retired'])->whereNull('invalidated_at')->whereNull('invalidated_at_utc');
            CfbEloReleaseClock::possiblyCurrent($query, $now, (string) config('app.timezone', 'UTC'));
            $query->orderBy('id')->limit(3);
        }, true);
        if (count($rows) !== 1) {
            $this->refuse('cfb_current_release_not_unique');
        }
        $row = $rows[0];
        foreach (CfbEloReleaseReadStore::BYTE_LIMITS as $field => $cap) {
            if (($row['guard_bytes_'.$field] ?? 0) > $cap) {
                $this->refuse('cfb_current_release_payload_budget');
            }
        }
        if ($row['public_id'] !== $state['expected']['release_public_id'] || $row['status'] !== 'approved'
            || $row['calculator_name'] !== 'cfb-pregame-rules' || $row['release_type'] !== 'rules'
            || ! $state['profile']->supportsReleaseVersion($row['semantic_version']) || $row['input_schema_version'] !== 'cfb-pregame-v1'
            || $row['code_revision'] !== $state['expected']['code_revision']
            || $row['configuration_hash'] !== $state['expected']['configuration_hash']
            || $row['retired_at'] !== null || $row['retired_at_utc'] !== null
            || $row['invalidated_at'] !== null || $row['invalidated_at_utc'] !== null || $row['approved_at'] === null
            || ! CfbEloReleaseClock::knownPast($row['effective_at_utc'], $now)
            || ! CfbEloReleaseClock::knownPast($row['approved_at_utc'], $now)
            || ! is_string($row['approved_by']) || trim($row['approved_by']) === ''
            || ! is_string($row['approval_reason']) || trim($row['approval_reason']) === '') {
            $this->refuse('cfb_current_release_not_approved_for_runtime');
        }
        try {
            $metadata = is_string($row['metadata']) ? json_decode($row['metadata'], true, 32, JSON_THROW_ON_ERROR) : null;
        } catch (\JsonException) {
            $this->refuse('cfb_current_release_approval_binding_changed');
        }
        $binding = is_array($metadata) ? ($metadata['cfb_elo_execution'] ?? null) : null;
        $expectedBinding = ['write_target_fingerprint' => $state['expected']['write_target_fingerprint'],
            'write_target_scope' => $state['target_scope'],
            'ledger_configuration_hash' => $state['expected']['ledger_configuration_hash'],
            'execution_profile' => $state['profile']->integrityConfiguration()];
        if (! is_array($binding) || count($binding) !== count($expectedBinding)
            || $this->hasher->encode($binding) !== $this->hasher->encode($expectedBinding)) {
            $this->refuse('cfb_current_release_approval_binding_changed');
        }
        $configuration = json_decode($row['configuration'], true, 64, JSON_THROW_ON_ERROR);
        $profile = $this->router->forFrozenRelease([...$row, 'configuration' => $configuration], $state['expected']['configuration_hash']);
        if ($profile->name !== $state['profile']->name) {
            $this->refuse('cfb_current_release_profile_changed');
        }

        if ($row['semantic_version'] === '1.11.2') {
            if (array_key_exists('cfb_elo_recovery_origin_release_public_id', $metadata)) {
                $this->refuse('cfb_recovery_release_identity_invalid');
            }

            return $this->hasher->hash($row);
        }
        $suffix = substr($row['semantic_version'], strlen('1.11.2+recovery.'));
        $originId = $metadata['cfb_elo_recovery_origin_release_public_id'] ?? null;
        if ($suffix !== $row['public_id'] || ! is_string($originId)
            || preg_match('/\A[0-7][0-9a-hjkmnp-tv-z]{25}\z/D', $originId) !== 1 || $originId === $row['public_id']) {
            $this->refuse('cfb_recovery_release_identity_invalid');
        }
        $origin = $this->recoveryOrigin($state, $originId, $now);

        return $this->hasher->hash(['release' => $row, 'historical_origin' => $origin]);
    }

    /** The independently approved child owns current authority; origin is immutable historical provenance. */
    private function recoveryOrigin(array $state, string $publicId, CarbonImmutable $now): array
    {
        // No parent lock: childS -> originS could invert an existing atomic Manager oldX -> newX cutover.
        // First origin observation precedes the callback; later reads retain historical semantics.
        // Retired -> invalidated is monotonic and does not lend current authority to the child.
        $rows = $this->releaseRows($state, fn ($query) => $query->where('public_id', $publicId)->orderBy('id')->limit(2), false);
        if (count($rows) !== 1) {
            $this->refuse('cfb_recovery_origin_missing');
        }
        $row = $rows[0];
        foreach (CfbEloReleaseReadStore::BYTE_LIMITS as $field => $cap) {
            if (($row['guard_bytes_'.$field] ?? 0) > $cap) {
                $this->refuse('cfb_current_release_payload_budget');
            }
        }
        $past = static fn ($value): bool => CfbEloReleaseClock::knownPast($value, $now);
        $closed = ($row['status'] === 'retired' && $row['retired_at'] !== null && $past($row['retired_at_utc'])
            && $row['invalidated_at'] === null && $row['invalidated_at_utc'] === null)
            || ($row['status'] === 'invalidated' && $row['invalidated_at'] !== null && $past($row['invalidated_at_utc']));
        if (! $closed || $row['sport'] !== 'cfb' || $row['phase'] !== 'pregame'
            || $row['calculator_name'] !== 'cfb-pregame-rules' || $row['release_type'] !== 'rules'
            || $row['input_schema_version'] !== 'cfb-pregame-v1' || ! $past($row['effective_at_utc']) || ! $past($row['approved_at_utc'])
            || ! is_string($row['approved_by']) || trim($row['approved_by']) === ''
            || ! is_string($row['approval_reason']) || trim($row['approval_reason']) === ''
            || ! is_string($row['code_revision']) || preg_match('/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/D', $row['code_revision']) !== 1
            || ! $state['profile']->supportsReleaseVersion($row['semantic_version'])
            || ($row['semantic_version'] !== '1.11.2' && substr($row['semantic_version'], strlen('1.11.2+recovery.')) !== $row['public_id'])) {
            $this->refuse('cfb_recovery_origin_not_closed_approved_profile');
        }
        try {
            $metadata = is_string($row['metadata']) ? json_decode($row['metadata'], true, 32, JSON_THROW_ON_ERROR) : null;
            $configuration = is_string($row['configuration']) ? json_decode($row['configuration'], true, 64, JSON_THROW_ON_ERROR) : null;
        } catch (\JsonException) {
            $this->refuse('cfb_recovery_origin_binding_invalid');
        }
        $binding = is_array($metadata) ? ($metadata['cfb_elo_execution'] ?? null) : null;
        $scopes = config('app.env') === 'testing' ? ['physical_database', 'process_local_memory'] : ['physical_database'];
        if (! is_array($binding) || count($binding) !== 4
            || ! is_string($binding['write_target_fingerprint'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/D', $binding['write_target_fingerprint']) !== 1
            || ! is_string($binding['ledger_configuration_hash'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/D', $binding['ledger_configuration_hash']) !== 1
            || ! in_array($binding['write_target_scope'] ?? null, $scopes, true)
            || $this->hasher->encode($binding['execution_profile'] ?? null) !== $this->hasher->encode($state['profile']->integrityConfiguration())) {
            $this->refuse('cfb_recovery_origin_binding_invalid');
        }
        $profile = $this->router->forFrozenRelease([...$row, 'configuration' => $configuration], $row['configuration_hash']);
        if ($profile->name !== $state['profile']->name) {
            $this->refuse('cfb_recovery_origin_binding_invalid');
        }

        return $row;
    }

    /** Bounded current/shared or immutable-historical reads; no ORM or query-event callbacks. */
    private function releaseRows(array $state, Closure $configure, bool $shared): array
    {
        $this->assertRuntime($state, true);
        $rows = app(CfbEloReleaseReadStore::class)->rows($state['connection'], $state['pdo'], $configure, $shared, 1);
        $this->assertRuntime($state, true);

        return $rows;
    }

    private function refuse(string $reason): never
    {
        throw new EloAdmissionRefused($reason, [], []);
    }
}
