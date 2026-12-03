<?php

namespace App\Services\NFL\Predictions;

use App\Models\CalculationRelease;
use App\Models\CalculationReleaseComponent;
use App\Models\DatasetExportManifest;
use App\Models\FeatureSchema;
use App\Models\ModelArtifact;
use App\Models\ModelRun;
use App\Services\NFL\NflCanonicalTrainingLineage;
use App\Services\Predictions\CalculationReleaseManager;
use App\Services\Predictions\CalculationReleaseWindow;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Predictions\PredictionPersistenceChecks;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Registers an inspected, immutable draft only. Never promotes an artifact or approves a release. */
final class NflTabularReleaseRegistrar
{
    public const VERSION = 'nfl-bound-tabular-draft-v1';

    public function __construct(private readonly NflCanonicalTrainingLineage $lineage, private readonly CanonicalPayloadHasher $hashes, private readonly CalculationReleaseManager $manager) {}

    public function inspect(string $artifactId, string $baselinePublicId, array $markets, string $version = '1.4.0'): array
    {
        $state = $this->prepare($artifactId, $baselinePublicId, $markets, $version);

        return ['status' => 'inspection_only', 'plan' => $state['plan'], 'plan_sha256' => $state['plan_hash'],
            'existing_release_id' => $state['existing']?->id, 'model_approval_changed' => false];
    }

    /** Verify an existing immutable definition after its baseline window has closed; grants no lifecycle authority. */
    public function inspectRegistered(int $releaseId): array
    {
        $checks = new PredictionPersistenceChecks(DB::connection());
        $release = $this->row(new CalculationRelease, $releaseId, $checks);
        $binding = data_get($release->configuration, 'forecast.tabular');
        if (! is_array($binding)) {
            throw new RuntimeException('NFL registered tabular source binding is missing.');
        }
        (new NflTabularCanonicalForecast)->assertBinding($binding);
        $state = $this->prepare($binding['artifact_id'], $binding['baseline_release_public_id'], $binding['markets'], $release->semantic_version, $release);
        if ($state['existing']?->id !== $releaseId) {
            throw new RuntimeException('NFL registered tabular source identity differs.');
        }

        return ['status' => 'registered_source_inspection_only', 'plan' => $state['plan'], 'plan_sha256' => $state['plan_hash'],
            'existing_release_id' => $releaseId, 'model_approval_changed' => false];
    }

    public function register(string $artifactId, string $baselinePublicId, array $markets, string $expectedPlanHash, string $version = '1.4.0'): array
    {
        if (preg_match('/\A[a-f0-9]{64}\z/D', $expectedPlanHash) !== 1) {
            throw new RuntimeException('NFL tabular draft requires an exact inspected plan hash.');
        }
        $state = $this->prepare($artifactId, $baselinePublicId, $markets, $version);
        if (! hash_equals($state['plan_hash'], $expectedPlanHash)) {
            throw new RuntimeException('NFL tabular draft inspected source changed.');
        }
        $checks = $state['checks'];
        $final = (object) ['complete' => false, 'release_id' => null, 'components_sha256' => null];
        $this->guardComponentCommit($checks, $state['target']['connection'], $final);

        return $checks->transaction(function (int $depth) use ($state, $checks, $final): array {
            $this->assertTarget($state['target']);
            foreach ($state['sources'] as $expected) {
                $row = $this->row($expected->newInstance(), $expected->id, $checks, true);
                if ($this->hashes->hash($row->getRawOriginal()) !== $this->hashes->hash($expected->getRawOriginal())) {
                    throw new RuntimeException('NFL tabular draft locked source changed.');
                }
                $checks->watch($checks->planExisting($row), $row, $depth);
            }
            $this->assertBaseline($state['sources'][0]);
            $existing = $this->existing($state['identity'], $checks, true);
            if ($this->hashes->hash($existing?->getRawOriginal()) !== $this->hashes->hash($state['existing']?->getRawOriginal())) {
                throw new RuntimeException('NFL tabular draft appeared or changed; inspect again.');
            }
            $created = $existing === null;
            $release = $existing ?? new CalculationRelease;
            if ($created) {
                $attributes = [...$state['identity'], ...$state['definition'], 'public_id' => (string) Str::ulid(), 'status' => 'draft'];
                foreach (['effective_at', 'approved_at', 'retired_at', 'invalidated_at', 'effective_at_utc', 'approved_at_utc', 'retired_at_utc', 'invalidated_at_utc', 'approved_by', 'approval_reason', 'invalidation_reason'] as $field) {
                    $attributes[$field] = null;
                }
                $frame = $checks->plan($release, $attributes);
                $release->fill($attributes);
                $release->save();
                $checks->watch($frame, $release, $depth);
            } else {
                $checks->watch($checks->planExisting($release), $release, $depth);
            }
            $acknowledged = $this->manager->acknowledgeRegistration($release, $state['identity'], $state['definition'], $created);
            $components = $checks->context();
            $existingComponents = $this->components($release->id, $components, true);
            if ($created) {
                if ($existingComponents !== []) {
                    throw new RuntimeException('NFL tabular draft callbacks inserted unexpected components.');
                }
                foreach ($state['specifications'] as $specification) {
                    $row = new CalculationReleaseComponent;
                    $attributes = ['calculation_release_id' => $release->id, ...$specification];
                    $frame = $components->plan($row, $attributes);
                    $row->fill($attributes);
                    $row->save();
                    $components->watch($frame, $row, $depth);
                }
            } else {
                if ($this->componentFingerprint($existingComponents) !== $state['component_fingerprint']) {
                    throw new RuntimeException('NFL tabular draft components changed during preparation.');
                }
                foreach ($existingComponents as $row) {
                    $components->watch($components->planExisting($row), $row, $depth);
                }
            }
            $storedComponents = $this->components($release->id, $components, true);
            $this->assertSpecifications($storedComponents, $state['specifications']);
            $this->assertTarget($state['target']);
            $final->release_id = $release->id;
            $final->components_sha256 = $this->componentFingerprint($storedComponents);
            $final->complete = true;

            return ['status' => $created ? 'registered_draft' : 'retained', 'release_id' => $acknowledged->id,
                'release_public_id' => $acknowledged->public_id, 'release_status' => $acknowledged->status,
                'plan_sha256' => $state['plan_hash'], 'model_approval_changed' => false];
        });
    }

    private function prepare(string $artifactId, string $baselinePublicId, array $markets, string $version, ?CalculationRelease $registered = null): array
    {
        $connection = DB::connection();
        if ($connection->transactionLevel() !== 0 || $connection->getPdo()->inTransaction()) {
            throw new RuntimeException('NFL tabular draft requires standalone source preparation.');
        }
        $code = config('app.code_version');
        if (! is_string($code) || preg_match('/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/D', $code) !== 1) {
            throw new RuntimeException('NFL tabular draft requires an explicit qualified source revision.');
        }
        $target = ['connection' => $connection, 'pdo' => $connection->getPdo(), 'name' => DB::getDefaultConnection(),
            'configuration' => $connection->getConfig(), 'prefix' => $connection->getTablePrefix(), 'code' => $code];
        $checks = new PredictionPersistenceChecks($connection);
        $checks->guardContext(fn () => $this->assertTarget($target));
        $inspection = $this->lineage->inspect($artifactId);
        if (! is_int($inspection['existing_schema_id']) || ! is_int($inspection['existing_dataset_manifest_id'])) {
            throw new RuntimeException('NFL tabular draft requires registered verified feature and dataset lineage.');
        }
        $ids = CalculationRelease::query()->useWritePdo()->where('public_id', $baselinePublicId)->limit(2)->pluck('id');
        if ($ids->count() !== 1) {
            throw new RuntimeException('NFL tabular draft baseline identity is missing or ambiguous.');
        }
        $baseline = $this->row(new CalculationRelease, $ids[0], $checks);
        $this->assertBaseline($baseline, $registered === null);
        $artifact = $this->row(new ModelArtifact, $artifactId, $checks);
        $training = $this->row(new ModelRun, $artifact->training_run_id, $checks);
        $schema = $this->row(new FeatureSchema, $inspection['existing_schema_id'], $checks);
        $dataset = $this->row(new DatasetExportManifest, $inspection['existing_dataset_manifest_id'], $checks);
        if ($this->hashes->hash([$artifact->getRawOriginal(), $training->getRawOriginal()]) !== $inspection['plan']['source_fingerprint']) {
            throw new RuntimeException('NFL tabular draft source changed after verified inspection.');
        }
        $binding = ['version' => NflTabularCanonicalForecast::VERSION, 'markets' => $markets,
            'artifact_id' => $artifact->id, 'artifact_sha256' => $artifact->artifact_hash,
            'training_run_id' => $training->id, 'python_model_run_id' => data_get($training->metadata, 'python_model_run_id'),
            'model_version' => $artifact->model_version, 'feature_version' => $artifact->feature_version,
            'dataset_sha256' => $artifact->dataset_hash, 'evaluation_report_sha256' => $artifact->evaluation_report_hash,
            'schema_hash' => $schema->schema_hash, 'schema_file_sha256' => $inspection['plan']['requested_schema_sha256'],
            'artifact_schema_sha256' => data_get($schema->metadata, 'schema_file_sha256'),
            'ordered_feature_hash' => data_get($schema->metadata, 'ordered_feature_hash'),
            'package_source_sha256' => $inspection['plan']['package_source_hash'],
            'producer_sha256' => NflPrivateShadowCollector::producerHash(), 'training_config_sha256' => $training->config_hash,
            'feature_schema_public_id' => $schema->public_id, 'dataset_manifest_public_id' => $dataset->public_id,
            'baseline_release_public_id' => $baseline->public_id];
        $specification = new NflTabularReleaseDefinition($binding, $baseline->configuration, $version);
        $configuration = $specification->configuration();
        $identity = ['sport' => 'nfl', 'phase' => 'pregame', 'calculator_name' => $specification->calculatorName(), 'semantic_version' => $version];
        $definition = ['release_type' => 'hybrid', 'code_revision' => $registered?->code_revision ?? $code, 'input_schema_version' => $specification->inputSchemaVersion(),
            'configuration' => $configuration, 'configuration_hash' => $this->hashes->hash($configuration),
            'metadata' => ['registration_authority' => self::VERSION, 'calculator_class' => NflCalculator::class,
                'snapshot_builder_class' => NflInputSnapshotBuilder::class]];
        $specifications = $specification->componentSpecifications();
        $existing = $this->existing($identity, $checks);
        $existingComponents = $existing === null ? [] : $this->components($existing->id, $checks);
        if ($existing !== null) {
            foreach ([...$identity, ...array_diff_key($definition, ['metadata' => true])] as $field => $value) {
                if ($this->hashes->hash($existing->getAttribute($field)) !== $this->hashes->hash($value)) {
                    throw new RuntimeException('NFL tabular draft existing immutable definition conflicts.');
                }
            }
            foreach ($definition['metadata'] as $field => $value) {
                if ($this->hashes->hash(data_get($existing->metadata, $field)) !== $this->hashes->hash($value)) {
                    throw new RuntimeException('NFL tabular draft implementation metadata conflicts.');
                }
            }
            $this->assertSpecifications($existingComponents, $specifications);
        }
        $sources = [$baseline, $training, $artifact, $schema, $dataset];
        $plan = ['version' => self::VERSION, 'identity' => $identity, 'definition' => $definition,
            'lineage' => array_intersect_key($inspection['plan'], array_flip(['dataset_sha256', 'rows', 'seasons', 'source_identifier_digest'])),
            'components' => $specifications, 'source_fingerprint' => $this->hashes->hash(array_map(fn ($row) => $row->getRawOriginal(), $sources)),
            'lineage_plan_sha256' => $inspection['plan_sha256'], 'database_target' => [$connection->getDriverName(), $connection->getDatabaseName(), $target['prefix']]];
        $state = compact('target', 'checks', 'sources', 'identity', 'definition', 'specifications', 'existing');
        $state += ['plan' => $plan, 'plan_hash' => $this->hashes->hash($plan), 'component_fingerprint' => $this->componentFingerprint($existingComponents)];
        if (hash_file('sha256', config('nfl_ml.weekly_training.schema_path')) !== $binding['schema_file_sha256']
            || NflPrivateShadowCollector::producerHash() !== $binding['producer_sha256']) {
            throw new RuntimeException('NFL tabular draft compiled source changed during preparation.');
        }
        $this->assertTarget($target);

        return $state;
    }

    private function assertBaseline(CalculationRelease $baseline, bool $requireCurrent = true): void
    {
        if ($baseline->sport !== 'nfl' || $baseline->phase !== 'pregame' || ! in_array($baseline->status, ['approved', 'retired'], true)
            || $baseline->invalidated_at !== null || $baseline->invalidated_at_utc !== null
            || data_get($baseline->configuration, 'forecast.source') !== NflFullModelReleaseDefinition::FORECAST_SOURCE
            || $baseline->configuration_hash !== $this->hashes->hash($baseline->configuration)) {
            throw new RuntimeException('NFL tabular draft requires an admitted frozen full-model baseline.');
        }
        if (! $requireCurrent) {
            return;
        }
        $query = CalculationRelease::query()->useWritePdo()->where('sport', 'nfl')->where('phase', 'pregame')
            ->whereIn('status', ['approved', 'retired'])->whereNull('invalidated_at')->whereNull('invalidated_at_utc');
        CalculationReleaseWindow::constrain($query, now('UTC')->toImmutable());
        if ($baseline->getConnection()->transactionLevel() > 0) {
            $query->lockForUpdate();
        }
        $ids = $query->limit(2)->pluck('id')->all();
        if ($ids !== [$baseline->id]) {
            throw new RuntimeException('NFL tabular draft baseline is not the unique current release.');
        }
    }

    private function row(Model $model, mixed $id, PredictionPersistenceChecks $checks, bool $lock = false): Model
    {
        $query = $model->newQuery()->useWritePdo()->whereKey($id)->select($checks->existingSelection($model));
        $this->boundJson($query, $model);
        $row = $query->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if ($row === null) {
            throw new RuntimeException('NFL tabular draft source is missing or oversized.');
        }
        $checks->assertHydrated($row);

        return $row;
    }

    private function existing(array $identity, PredictionPersistenceChecks $checks, bool $lock = false): ?CalculationRelease
    {
        $query = CalculationRelease::query()->useWritePdo()->where($identity)->select($checks->existingSelection(new CalculationRelease));
        $this->boundJson($query, new CalculationRelease);
        $row = $query->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if ($row !== null) {
            $checks->assertHydrated($row);
        }

        return $row;
    }

    private function components(int $releaseId, PredictionPersistenceChecks $checks, bool $lock = false): array
    {
        $model = new CalculationReleaseComponent;
        $checks->assertOwner($model->getConnection());
        $query = $model->newQuery()->useWritePdo()->where('calculation_release_id', $releaseId)
            ->selectRaw($this->componentProjection($model->getConnection()))->orderBy('market_type')->orderBy('id')->limit(4);
        $rows = $query->when($lock, fn ($query) => $query->lockForUpdate())->get()->all();
        foreach ($rows as $row) {
            $checks->assertHydrated($row);
        }

        return $rows;
    }

    private function assertSpecifications(array $rows, array $specifications): void
    {
        $expected = [];
        foreach ($specifications as $specification) {
            $expected[$specification['market_type']] = $specification;
        }
        if (count($rows) !== count($expected)) {
            throw new RuntimeException('NFL tabular draft requires its exact three primary components.');
        }
        foreach ($rows as $row) {
            $specification = $expected[$row->market_type] ?? null;
            if ($specification === null) {
                throw new RuntimeException('NFL tabular draft component market conflicts.');
            }
            foreach ($specification as $field => $value) {
                $actual = $field === 'weight' ? (float) $row->weight : $row->getAttribute($field);
                if ($this->hashes->hash($actual) !== $this->hashes->hash($value)) {
                    throw new RuntimeException('NFL tabular draft immutable component conflicts.');
                }
            }
        }
    }

    private function componentFingerprint(array $rows): string
    {
        return $this->hashes->hash(array_map(fn ($row) => $row->getRawOriginal(), $rows));
    }

    private function guardComponentCommit(PredictionPersistenceChecks $checks, Connection $connection, \stdClass $final): void
    {
        $query = $connection->table('calculation_release_components')->selectRaw($this->componentProjection($connection))
            ->where('calculation_release_id', 0)->orderBy('market_type')->orderBy('id')->limit(4);
        if ($connection->getDriverName() === 'mysql') {
            $query->lockForUpdate();
        }
        $sql = $query->toSql();
        $checks->guardCommit(function (\PDO $pdo) use ($final, $sql): void {
            if (! $final->complete || ! is_int($final->release_id) || ! is_string($final->components_sha256)) {
                throw new RuntimeException('NFL tabular draft cannot commit an incomplete component cohort.');
            }
            $statement = $pdo->prepare($sql);
            $statement->execute([$final->release_id]);
            $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
            foreach ($rows as &$row) {
                if (! in_array($row['__prediction_payload_oversized'], [0, '0'], true)) {
                    throw new RuntimeException('NFL tabular draft final component body exceeds its bound.');
                }
                unset($row['__prediction_payload_oversized']);
            }
            unset($row);
            if ($this->hashes->hash($rows) !== $final->components_sha256) {
                throw new RuntimeException('NFL tabular draft final component set changed.');
            }
        });
    }

    private function componentProjection(Connection $connection): string
    {
        $grammar = $connection->getQueryGrammar();
        $field = $grammar->wrap('configuration');
        $length = $connection->getDriverName() === 'mysql' ? 'OCTET_LENGTH('.$field.')' : 'length(CAST('.$field.' AS BLOB))';
        $columns = ['id', 'calculation_release_id', 'model_artifact_id', 'component_type', 'role', 'market_type', 'weight', 'configuration', 'created_at', 'updated_at'];
        $projection = array_map(fn ($column) => $column === 'configuration'
            ? 'CASE WHEN '.$field.' IS NULL OR '.$length.'<=65536 THEN '.$field.' ELSE NULL END AS '.$field
            : $grammar->wrap($column), $columns);
        $projection[] = 'CASE WHEN '.$field.' IS NULL OR '.$length.'<=65536 THEN 0 ELSE 1 END AS '.$grammar->wrap('__prediction_payload_oversized');

        return implode(',', $projection);
    }

    private function boundJson(Builder $query, Model $model): void
    {
        $limits = match (true) {
            $model instanceof ModelArtifact => ['metrics' => 2097152, 'promotion_criteria' => 65536, 'promotion_decision' => 2097152],
            $model instanceof ModelRun => ['parameters' => 65536, 'metadata' => 2097152],
            $model instanceof CalculationRelease => ['configuration' => 1048576, 'metadata' => 65536],
            $model instanceof CalculationReleaseComponent => ['configuration' => 65536],
            $model instanceof FeatureSchema => ['definition' => 65536, 'metadata' => 65536],
            default => ['metadata' => 65536],
        };
        foreach ($limits as $field => $maximum) {
            $length = $model->getConnection()->getDriverName() === 'mysql' ? "OCTET_LENGTH($field)" : "length(CAST($field AS BLOB))";
            $query->where(fn ($query) => $query->whereNull($field)->orWhereRaw($length.' <= ?', [$maximum]));
        }
    }

    private function assertTarget(array $target): void
    {
        $connection = $target['connection'];
        if (DB::getDefaultConnection() !== $target['name'] || DB::connection() !== $connection
            || $connection->getRawPdo() !== $target['pdo'] || $connection->getConfig() !== $target['configuration']
            || $connection->getTablePrefix() !== $target['prefix'] || config('app.code_version') !== $target['code']) {
            throw new RuntimeException('NFL tabular draft database or source context changed.');
        }
    }
}
