<?php

namespace App\Services\Predictions;

use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CalculationRelease;
use App\Models\DatasetExportManifest;
use App\Models\FeatureSchema;
use App\Services\CFB\Elo\CfbEloRuntimeConfiguration;
use App\Services\CFB\Predictions\CfbReleaseApprovalPolicy;
use App\Services\NFL\Predictions\NflBaselineRecoveryReleaseDefinition;
use App\Services\NFL\Predictions\NflPregameReleaseAuthority;
use App\Services\NFL\Predictions\NflTabularReleaseReadiness;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class CalculationReleaseManager
{
    public function __construct(private readonly CanonicalPayloadHasher $hasher) {}

    /** Validate registration against the locked store, including callbacks that changed only the model. */
    public function acknowledgeRegistration(
        CalculationRelease $input,
        array $identity,
        array $definition,
        bool $expectNeutralDraft,
    ): CalculationRelease {
        $release = $this->lockedRelease($input);
        foreach ([$input, $release] as $candidate) {
            foreach ([...$identity, ...array_diff_key($definition, array_flip(['configuration', 'metadata']))] as $field => $expected) {
                if ($candidate->{$field} !== $expected) {
                    throw new PredictionLifecycleException("Calculation release registration has conflicting {$field} evidence.");
                }
            }
            if (! hash_equals($definition['configuration_hash'], $this->hasher->hash($candidate->configuration ?? []))) {
                throw new PredictionLifecycleException('Calculation release registration has conflicting frozen configuration evidence.');
            }
            foreach ($definition['metadata'] as $field => $expected) {
                $metadata = $candidate->metadata;
                if (! is_array($metadata) || ! array_key_exists($field, $metadata)
                    || $this->hasher->encode($metadata[$field]) !== $this->hasher->encode($expected)) {
                    throw new PredictionLifecycleException('Calculation release registration has conflicting implementation evidence.');
                }
            }
            if ($expectNeutralDraft || $candidate->status === 'draft') {
                if ($candidate->status !== 'draft') {
                    throw new PredictionLifecycleException('A new calculation release must be registered as a neutral draft.');
                }
                foreach (['effective_at', 'approved_at', 'retired_at', 'invalidated_at', 'effective_at_utc', 'approved_at_utc', 'retired_at_utc', 'invalidated_at_utc', 'approved_by', 'approval_reason', 'invalidation_reason'] as $field) {
                    if ($candidate->getAttribute($field) !== null) {
                        throw new PredictionLifecycleException('A new calculation release cannot carry lifecycle approval evidence.');
                    }
                }
            }
        }
        if ($input->status !== $release->status) {
            throw new PredictionLifecycleException('Calculation release registration status changed during hydration.');
        }
        // The retrieved listener has finished. Observe its SQL effects without another model event.
        $connection = $release->getConnection();
        $pdo = $connection->getPdo();
        $depth = $connection->transactionLevel();
        $query = $connection->table('calculation_releases')->where('id', $release->getKey())->lockForUpdate()->limit(2);
        $statement = $pdo->prepare($query->toSql());
        $statement->execute($connection->prepareBindings($query->getBindings()));
        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
        if (count($rows) !== 1 || $rows[0] !== $release->getAttributes()
            || $connection->getRawPdo() !== $pdo || $connection->transactionLevel() !== $depth
            || $depth < 1 || ! $pdo->inTransaction()) {
            throw new PredictionLifecycleException('Calculation release registration changed during persistence.');
        }

        return $release;
    }

    public function approve(
        CalculationRelease $release,
        string $actor,
        string $reason,
        ?CarbonImmutable $effectiveAt = null,
    ): CalculationRelease {
        if (blank($actor) || blank($reason)) {
            throw new PredictionLifecycleException('Calculation release approval requires an actor and reason.');
        }

        $cfbRuntime = $release->sport === 'cfb' && $release->phase === 'pregame' ? CfbEloRuntimeConfiguration::capture() : null;

        // Preserve legacy application-wall columns; new DATETIME(6) fields retain actual UTC instants.
        $timezone = (string) config('app.timezone', 'UTC');
        $effectiveAt = ($effectiveAt ?? now()->toImmutable())->setTimezone($timezone);

        return $this->withinTransition($release, function () use ($release, $actor, $reason, $effectiveAt, $timezone, $cfbRuntime): CalculationRelease {
            $release = $this->lockedRelease($release);

            if ($release->status !== 'draft') {
                throw new PredictionLifecycleException('Only draft calculation releases can be approved.');
            }

            if (! hash_equals($release->configuration_hash, $this->hasher->hash($release->configuration ?? []))) {
                throw new PredictionLifecycleException('Calculation release configuration hash does not match its frozen configuration.');
            }

            if (blank($release->code_revision) || blank($release->input_schema_version)) {
                throw new PredictionLifecycleException('Calculation releases require code and input-schema versions.');
            }

            // A source/report assessment is not serialized publication/activation authority.
            if (NflTabularReleaseReadiness::marked($release)) {
                throw new PredictionLifecycleException('NFL tabular approval requires bound activation and publication authority; readiness assessment is not approval.');
            }

            if (NflBaselineRecoveryReleaseDefinition::marked($release)) {
                throw new PredictionLifecycleException('NFL recovery approval requires its bound activation and recovery coordinator.');
            }

            $cfbPolicy = app(CfbReleaseApprovalPolicy::class);
            if ($release->sport === 'cfb' && $release->phase === 'pregame') {
                $cfbPolicy->assertContext($cfbRuntime);
            }
            $cfbPolicy->assertEvidence($release);

            if (in_array($release->release_type, ['ml', 'hybrid'], true)) {
                $this->assertMachineLearningEvidence($release);
            }

            $approvedAt = CarbonImmutable::now('UTC');

            $approved = $this->persistTransition($release, [
                'status' => 'approved',
                'effective_at' => $effectiveAt,
                'effective_at_utc' => $effectiveAt->utc(),
                'approved_at' => $approvedAt->setTimezone($timezone),
                'approved_at_utc' => $approvedAt,
                'approved_by' => trim($actor),
                'approval_reason' => trim($reason),
            ], ['components.modelArtifact']);
            if ($approved->sport === 'cfb' && $approved->phase === 'pregame') {
                $cfbPolicy->assertContext($cfbRuntime);
                $cfbPolicy->assertEvidence($approved);
                $cfbPolicy->assertContext($cfbRuntime);
            }

            return $approved;
        });
    }

    public function retire(CalculationRelease $release, ?CarbonImmutable $retiredAt = null): CalculationRelease
    {
        $retiredAt = ($retiredAt ?? now()->toImmutable())->setTimezone((string) config('app.timezone', 'UTC'));

        return $this->withinTransition($release, function () use ($release, $retiredAt): CalculationRelease {
            $release = $this->lockedRelease($release);

            if ($release->status !== 'approved') {
                throw new PredictionLifecycleException('Only approved calculation releases can be retired.');
            }

            return $this->persistTransition($release, [
                'status' => 'retired',
                'retired_at' => $retiredAt,
                'retired_at_utc' => $retiredAt->utc(),
            ]);
        });
    }

    public function invalidate(CalculationRelease $release, string $reason): CalculationRelease
    {
        if (blank($reason)) {
            throw new PredictionLifecycleException('Calculation release invalidation requires a reason.');
        }

        return $this->withinTransition($release, function () use ($release, $reason): CalculationRelease {
            $release = $this->lockedRelease($release);

            if (! in_array($release->status, ['approved', 'retired'], true)) {
                throw new PredictionLifecycleException('Only approved or retired calculation releases can be invalidated.');
            }

            $invalidatedAt = CarbonImmutable::now('UTC');

            return $this->persistTransition($release, [
                'status' => 'invalidated',
                'invalidated_at' => $invalidatedAt->setTimezone((string) config('app.timezone', 'UTC')),
                'invalidated_at_utc' => $invalidatedAt,
                'invalidation_reason' => trim($reason),
            ]);
        });
    }

    /** Retain the caller's entry frame when a model callback leaks an additional savepoint. */
    private function withinTransition(CalculationRelease $release, \Closure $operation): CalculationRelease
    {
        $connection = $release->getConnection();
        $pdo = $connection->getPdo();
        $entryDepth = $connection->transactionLevel();
        if ($pdo->inTransaction() !== ($entryDepth > 0)) {
            throw new PredictionLifecycleException('Calculation release transaction ownership is invalid.');
        }
        $query = $connection->table('calculation_releases')->where('id', $release->getKey())->limit(2)->select(['sport', 'phase']);
        $statement = $pdo->prepare($query->toSql());
        $statement->execute($connection->prepareBindings($query->getBindings()));
        $identities = $statement->fetchAll(\PDO::FETCH_OBJ);
        $identity = count($identities) === 1 ? $identities[0] : null;
        $nfl = $identity?->sport === 'nfl' && $identity?->phase === 'pregame';
        $checks = $nfl ? new PredictionPersistenceChecks($connection, $pdo) : null;
        $write = function () use ($connection, $operation, $checks, $identity, $release): CalculationRelease {
            $fence = null;
            if ($checks !== null) {
                $authority = app(NflPregameReleaseAuthority::class);
                $authority->guardContext($connection, $checks);
                $locked = $authority->lock($connection);
                $authority->assertOrdinaryTransition($locked);
                $fence = $authority->guardOrdinaryTransition($connection, $checks, $locked);
            }
            $current = $connection->table('calculation_releases')->where('id', $release->getKey())->lockForUpdate()->first(['sport', 'phase']);
            if ($current?->sport !== $identity?->sport || $current?->phase !== $identity?->phase) {
                throw new PredictionLifecycleException('Calculation release scope changed during transition admission.');
            }
            $result = $operation();
            if ($fence !== null) {
                $checks->watch($checks->planExisting($result), $result, $connection->transactionLevel());
                $fence->complete = true;
            }

            return $result;
        };
        try {
            if ($checks === null) {
                return $connection->transaction($write);
            }
            $completed = (object) ['value' => false];
            $checks->guardCommit(function () use ($completed): void {
                if (! $completed->value) {
                    throw new PredictionLifecycleException('NFL transition cannot physically commit before its owning operation completes.');
                }
            });

            return $checks->transaction(function () use ($write, $completed): CalculationRelease {
                $result = $write();
                $completed->value = true;

                return $result;
            });
        } catch (\Throwable $error) {
            // Laravel unwinds one frame. Extra callback frames must also end before the caller resumes.
            // Do not issue rollback against a substituted PDO or below the caller's original depth.
            if ($connection->getRawPdo() === $pdo && $pdo->inTransaction()
                && $connection->transactionLevel() > $entryDepth) {
                try {
                    $connection->rollBack($entryDepth);
                } catch (\Throwable) {
                    // Cleanup failure cannot turn the refused transition into acknowledgment.
                }
            }
            throw $error;
        }
    }

    private function lockedRelease(CalculationRelease $input): CalculationRelease
    {
        $model = new CalculationRelease;
        if (! $input->exists || $input->getTable() !== $model->getTable() || $input->getKeyName() !== $model->getKeyName()) {
            throw new PredictionLifecycleException('Calculation release store identity is invalid.');
        }
        $connection = $input->getConnection();
        $model->setConnection($connection->getName());
        if ($model->getConnection() !== $connection) {
            throw new PredictionLifecycleException('Calculation release connection changed.');
        }
        $pdo = $connection->getPdo();
        $depth = $connection->transactionLevel();
        $query = $connection->table('calculation_releases')->where('id', $input->getKey())->lockForUpdate()->limit(2);
        $statement = $pdo->prepare($query->toSql());
        $statement->execute($connection->prepareBindings($query->getBindings()));
        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
        if ($connection->getRawPdo() !== $pdo || $connection->transactionLevel() !== $depth
            || $depth < 1 || ! $pdo->inTransaction()) {
            throw new PredictionLifecycleException('Calculation release transaction changed during persistence.');
        }
        if (count($rows) !== 1) {
            throw (new ModelNotFoundException)->setModel(CalculationRelease::class, [$input->getKey()]);
        }
        // Hydration may notify listeners, but their attributes cannot replace the actual locked draft.
        $locked = $model->newFromBuilder($rows[0], $connection->getName());
        if ($locked->getConnection() !== $connection || $locked->getTable() !== 'calculation_releases'
            || $locked->getKeyName() !== 'id' || $locked->getAttributes() !== $rows[0]) {
            throw new PredictionLifecycleException('Calculation release definition changed during persistence.');
        }
        if ($connection->getRawPdo() !== $pdo || $connection->transactionLevel() !== $depth || ! $pdo->inTransaction()) {
            throw new PredictionLifecycleException('Calculation release transaction changed during persistence.');
        }

        return $locked;
    }

    /** @param array<string, mixed> $attributes */
    private function persistTransition(CalculationRelease $release, array $attributes, array $relations = []): CalculationRelease
    {
        $connection = $release->getConnection();
        $pdo = $connection->getPdo();
        $depth = $connection->transactionLevel();
        $id = $release->getKey();
        $release->fill($attributes);
        $expected = $release->getAttributes();
        unset($expected['updated_at']);
        if ($release->save() !== true) {
            throw new PredictionLifecycleException('Calculation release transition was not persisted.');
        }
        if ($release->getConnection() !== $connection || $release->getTable() !== 'calculation_releases'
            || $release->getKeyName() !== 'id' || $release->getKey() !== $id) {
            throw new PredictionLifecycleException('Calculation release definition changed during persistence.');
        }
        if ($connection->getRawPdo() !== $pdo || $connection->transactionLevel() !== $depth
            || $depth < 1 || ! $pdo->inTransaction()) {
            throw new PredictionLifecycleException('Calculation release transaction changed during persistence.');
        }
        // Finish all Eloquent/relation callbacks before the final event-free observation.
        $stored = $release->fresh($relations);
        if ($connection->getRawPdo() !== $pdo || $connection->transactionLevel() !== $depth
            || $depth < 1 || ! $pdo->inTransaction()) {
            throw new PredictionLifecycleException('Calculation release transaction changed during persistence.');
        }
        $query = $connection->table('calculation_releases')->where('id', $id)->lockForUpdate()->limit(2);
        $statement = $pdo->prepare($query->toSql());
        $statement->execute($connection->prepareBindings($query->getBindings()));
        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
        if ($connection->getRawPdo() !== $pdo || $connection->transactionLevel() !== $depth || ! $pdo->inTransaction()) {
            throw new PredictionLifecycleException('Calculation release transaction changed during persistence.');
        }
        $actual = count($rows) === 1 ? $rows[0] : [];
        if (array_intersect_key($actual, $attributes) !== array_intersect_key($expected, $attributes)) {
            throw new PredictionLifecycleException('Calculation release transition changed during persistence.');
        }
        unset($actual['updated_at']);
        $hydrated = $stored?->getAttributes() ?? [];
        unset($hydrated['updated_at']);
        // SQL JSON wire formatting is retained from the actual locked draft; no definition field is intentionally rewritten.
        if ($actual !== $expected || $hydrated !== $expected
            || $stored->getConnection() !== $connection || $stored->getTable() !== 'calculation_releases'
            || $stored->getKeyName() !== 'id' || $stored->getKey() !== $id) {
            throw new PredictionLifecycleException('Calculation release definition changed during persistence.');
        }

        return $stored;
    }

    private function assertMachineLearningEvidence(CalculationRelease $release): void
    {
        $components = $release->components()->with('modelArtifact.trainingRun')->get();
        $modelComponents = $components->whereIn('component_type', ['ml', 'model']);

        if ($modelComponents->isEmpty()) {
            throw new PredictionLifecycleException('ML and hybrid releases require at least one model component.');
        }

        foreach ($modelComponents as $component) {
            $artifact = $component->modelArtifact;

            if ($artifact === null
                || $artifact->status !== 'promoted'
                || blank($artifact->artifact_hash)
                || blank($artifact->dataset_hash)
                || blank($artifact->evaluation_report_hash)
                || $artifact->trainingRun === null) {
                throw new PredictionLifecycleException('Every ML release component requires a promoted artifact with training, dataset, artifact, and evaluation evidence.');
            }

            $hasFeatureSchema = FeatureSchema::on($release->getConnectionName())
                ->where('sport', $release->sport)
                ->where('version', $artifact->feature_version)
                ->exists();
            $hasDataset = DatasetExportManifest::on($release->getConnectionName())
                ->where('sport', $release->sport)
                ->where('sha256', $artifact->dataset_hash)
                ->exists();

            if (! $hasFeatureSchema || ! $hasDataset) {
                throw new PredictionLifecycleException('ML release artifacts must resolve to registered feature schemas and dataset manifests.');
            }
        }
    }
}
