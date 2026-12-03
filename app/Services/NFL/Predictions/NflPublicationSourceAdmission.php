<?php

namespace App\Services\NFL\Predictions;

use App\Application\Predictions\Data\CalculationReleaseData;
use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CalculationRelease;
use App\Models\CalculationRun;
use App\Models\CanonicalPrediction;
use App\Models\DatasetExportManifest;
use App\Models\EventInputSnapshot;
use App\Models\FeatureSchema;
use App\Models\ModelArtifact;
use App\Models\ModelRun;
use App\Models\NFL\Game;
use App\Models\PredictionMarket;
use App\Models\SportEvent;
use App\Services\Infrastructure\OwnedMlRuntimeRelease;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Predictions\PredictionPersistenceChecks;
use App\Services\Sports\Elo\EloWriteTargetIdentity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;

/** Materialization and frozen replay precede SQL. Admission/physical commit use only bounded current source reads. */
final class NflPublicationSourceAdmission
{
    public function __construct(private readonly NflTabularReleaseRegistrar $registered, private readonly NflTabularReleaseTransitions $transitions,
        private readonly NflFrozenInputSnapshot $snapshots, private readonly NflBaselineRecoveryRuntime $recovery,
        private readonly OwnedMlRuntimeRelease $runtime, private readonly CanonicalPayloadHasher $hashes) {}

    public function prepare(int $predictionId): ?array
    {
        $connection = DB::connection();
        $source = $connection->getDriverName() === 'mysql'
            ? "JSON_UNQUOTE(JSON_EXTRACT(releases.configuration, '$.forecast.source'))" : "json_extract(releases.configuration, '$.forecast.source')";
        $marker = $connection->table('predictions as prediction')->useWritePdo()
            ->join('calculation_runs as run', 'run.id', '=', 'prediction.calculation_run_id')
            ->join('calculation_releases as releases', 'releases.id', '=', 'run.calculation_release_id')
            ->where('prediction.id', $predictionId)->first(['prediction.sport', 'prediction.phase', 'prediction.publication_state', 'releases.semantic_version',
                'releases.calculator_name', DB::raw('SUBSTR('.$source.', 1, 128) AS forecast_source')]);
        if ($marker === null || $marker->sport !== 'nfl' || $marker->phase !== 'pregame' || $marker->publication_state === 'published'
            || ($marker->calculator_name !== NflTabularCanonicalForecast::CALCULATOR && $marker->forecast_source !== NflTabularCanonicalForecast::SOURCE
                && preg_match('/\Av?1\.[45](?:\.|\z)/iD', $marker->semantic_version) !== 1)) {
            return null;
        }
        if ($connection->transactionLevel() !== 0 || $connection->getPdo()->inTransaction()) {
            throw new RuntimeException('NFL managed publication requires standalone source preparation before SQL locks.');
        }
        $authority = $connection->table(NflPregameReleaseAuthority::TABLE)->useWritePdo()->orderBy('id')->limit(2)->get();
        if ($authority->count() !== 1 || (int) $authority[0]->id !== 1 || (int) $authority[0]->managed !== 1) {
            throw new PredictionLifecycleException('NFL managed-definition publication requires explicit managed release authority.');
        }
        $target = $this->target();
        $checks = new PredictionPersistenceChecks($connection);
        $prediction = $this->row(new CanonicalPrediction, $predictionId, $checks);
        $run = $this->row(new CalculationRun, $prediction->calculation_run_id, $checks);
        $release = $this->row(new CalculationRelease, $run->calculation_release_id, $checks);
        $snapshot = $this->row(new EventInputSnapshot, $run->event_input_snapshot_id, $checks);
        $event = $this->row(new SportEvent, $prediction->sport_event_id, $checks);
        if ($prediction->publication_state !== 'draft' || $run->status !== 'succeeded' || $run->phase !== 'pregame'
            || $release->sport !== 'nfl' || $release->phase !== 'pregame' || $release->status !== 'approved'
            || (int) $run->sport_event_id !== (int) $event->id || (int) $snapshot->sport_event_id !== (int) $event->id
            || $event->sport !== 'nfl' || $prediction->output_hash !== $run->output_hash) {
            throw new RuntimeException('NFL publication prediction/run/release/snapshot graph differs.');
        }
        $data = $this->snapshots->restore($snapshot);
        $gameId = data_get($data->inputs, 'event.game_id');
        $game = $this->row(new Game, $gameId, $checks);
        if ((int) $game->sport_event_id !== (int) $event->id || $event->nflGame()->useWritePdo()->limit(2)->pluck('id')->all() !== [$game->id]
            || $event->starts_at === null || ! $event->starts_at->eq($data->cutoffAt) || now()->gte($data->cutoffAt)
            || (int) $event->season !== (int) $game->season || (string) $event->season_type !== (string) $game->season_type
            || ! in_array($game->status, ['STATUS_SCHEDULED', 'STATUS_DELAYED'], true)) {
            throw new RuntimeException('NFL publication game membership, season or canonical cutoff changed.');
        }
        $receipt = $this->transitions->currentReceipt();
        if ((int) $receipt['to_release_id'] !== $release->id) {
            throw new RuntimeException('NFL publication release differs from its current transition receipt.');
        }
        $envelope = json_decode($receipt['evidence'], true, 32, JSON_THROW_ON_ERROR);
        $transition = json_decode($envelope['document_json'], true, 32, JSON_THROW_ON_ERROR);
        if (($transition['to_release_id'] ?? null) !== $release->id || $this->hashes->hash($transition['database_target'] ?? null) !== $this->hashes->hash($target['identity'])) {
            throw new RuntimeException('NFL publication transition receipt belongs to another source target.');
        }
        $sources = [$release, $run, $snapshot, $event, $game];
        $tabular = data_get($release->configuration, 'forecast.source') === NflTabularCanonicalForecast::SOURCE;
        if ($tabular) {
            if (config('nfl_ml.canonical_activation.qualified_code_revision') !== config('app.code_version') || $receipt['operation'] !== 'activation') {
                throw new RuntimeException('NFL candidate publication requires its exact currently qualified code revision and activation receipt.');
            }
            $binding = data_get($release->configuration, 'forecast.tabular');
            $inspection = $this->registered->inspectRegistered($release->id);
            if (data_get($data->inputs, 'tabular_preparation.registered_source_plan_sha256') !== $inspection['plan_sha256']
                || data_get($transition, 'review.candidate_public_id') !== $release->public_id
                || data_get($transition, 'review.selected_markets') !== $binding['markets']
                || data_get($transition, 'review.assessment.report_sha256') !== $binding['evaluation_report_sha256']) {
                throw new RuntimeException('NFL publication frozen preparation or approval evidence differs from the registered candidate.');
            }
            $artifact = $this->row(new ModelArtifact, $binding['artifact_id'], $checks);
            $training = $this->row(new ModelRun, $binding['training_run_id'], $checks);
            $schema = $this->publicRow(new FeatureSchema, $binding['feature_schema_public_id'], $checks);
            $dataset = $this->publicRow(new DatasetExportManifest, $binding['dataset_manifest_public_id'], $checks);
            $baseline = $this->publicRow(new CalculationRelease, $binding['baseline_release_public_id'], $checks);
            $recovery = $this->row(new CalculationRelease, (int) $receipt['recovery_release_id'], $checks);
            $this->recovery->assertCurrent(CalculationReleaseData::fromModel($recovery));
            foreach ($binding['markets'] as $market) {
                if (! $artifact->isPromotedForMarket($market)) {
                    throw new RuntimeException('NFL publication artifact approval is missing for a selected market.');
                }
            }
            if ($this->hashes->hash([$release->getRawOriginal(), $game->getRawOriginal(), $artifact->getRawOriginal()])
                !== data_get($data->inputs, 'tabular_preparation.source_rows_sha256')) {
                throw new RuntimeException('NFL publication inference source rows changed since capture.');
            }
            $command = config('nfl_ml.process.command');
            if (! is_array($command) || count($command) !== 3 || ! is_string($command[0] ?? null)
                || array_values($command) !== [$command[0], '-m', 'picksports_nfl_ml']
                || ($runtime = $this->runtime->admission($command[0])) === null
                || $this->hashes->hash($runtime) !== data_get($data->inputs, 'tabular_preparation.runtime_admission_sha256')) {
                throw new RuntimeException('NFL publication owned runtime admission differs from inference preparation.');
            }
            $sources = [...$sources, $baseline, $recovery, $training, $artifact, $schema, $dataset];
            $componentIds = [$baseline->id, $release->id, $recovery->id];
        } else {
            $this->recovery->assertCurrent(CalculationReleaseData::fromModel($release), data_get($data->inputs, 'recommendation_context'));
            $baseline = $this->publicRow(new CalculationRelease, data_get($release->metadata, 'recovery.baseline_public_id'), $checks);
            if ($receipt['operation'] !== 'recovery' || $baseline->configuration_hash !== $release->configuration_hash
                || $baseline->invalidated_at !== null || $baseline->invalidated_at_utc !== null
                || data_get($data->inputs, 'recovery_source.version') !== 'nfl-frozen-recovery-source-v1'
                || data_get($data->inputs, 'recovery_source.game_rows_sha256') !== $this->hashes->hash($game->getRawOriginal())) {
                throw new RuntimeException('NFL recovery publication source or transition evidence differs.');
            }
            $sources[] = $baseline;
            $componentIds = [$release->id];
        }
        $components = $this->componentRows($componentIds);
        if (($tabular && $this->hashes->hash($components) !== ($transition['components_sha256'] ?? null)) || (! $tabular && $components !== [])) {
            throw new RuntimeException('NFL publication components differ from approved source authority.');
        }
        $output = (new NflCalculator)->calculate($data, CalculationReleaseData::fromModel($release));
        if ($this->hashes->hash($output->hashablePayload()) !== $prediction->output_hash) {
            throw new RuntimeException('NFL publication frozen replay differs from its successful stored output.');
        }
        $marketIds = PredictionMarket::query()->useWritePdo()->where('prediction_id', $predictionId)->orderBy('id')->limit(5)->pluck('id')->all();
        if (count($marketIds) !== 4) {
            throw new RuntimeException('NFL publication requires its exact four typed forecast rows.');
        }
        foreach ($marketIds as $id) {
            $sources[] = $this->row(new PredictionMarket, $id, $checks);
        }
        $sources = $this->uniqueSources($sources);
        foreach ([$prediction, ...$sources] as $expected) {
            $fresh = $this->row($expected->newInstance(), $expected->getKey(), $checks);
            if ($this->hashes->hash($fresh->getRawOriginal()) !== $this->hashes->hash($expected->getRawOriginal())) {
                throw new RuntimeException('NFL publication protected source changed during standalone verification.');
            }
        }
        $currentReceipt = $this->transitions->currentReceipt();
        if ($currentReceipt !== $receipt) {
            throw new RuntimeException('NFL publication managed generation changed during standalone verification.');
        }
        ($target['assert'])();

        return compact('target', 'prediction', 'sources', 'receipt', 'components', 'componentIds', 'marketIds');
    }

    /** Shared authority is already held. No artifact I/O or inference belongs in this method. */
    public function admit(array $state, PredictionPersistenceChecks $checks, int $depth, array $authority): void
    {
        ($state['target']['assert'])();
        $run = collect($state['sources'])->first(fn ($row) => $row instanceof CalculationRun);
        if ((int) $authority['managed'] !== 1 || (int) $authority['generation'] !== (int) $state['receipt']['generation']
            || (int) $authority['calculation_release_id'] !== (int) $run?->calculation_release_id) {
            throw new RuntimeException('NFL publication authority changed after source preparation.');
        }
        $checks->guardContext($state['target']['assert']);
        $rows = [...$state['sources'], $state['prediction']];
        $order = ['calculation_releases' => 0, 'model_runs' => 1, 'model_artifacts' => 2, 'feature_schemas' => 3,
            'dataset_export_manifests' => 4, 'nfl_games' => 5, 'calculation_runs' => 6, 'event_input_snapshots' => 7,
            'sport_events' => 8, 'predictions' => 9, 'prediction_markets' => 10];
        usort($rows, fn ($left, $right) => [$order[$left->getTable()], (string) $left->getKey()] <=> [$order[$right->getTable()], (string) $right->getKey()]);
        $context = $checks->context();
        $count = 0;
        foreach ($rows as $expected) {
            $actual = $this->row($expected->newInstance(), $expected->getKey(), $context, true);
            if ($this->hashes->hash($actual->getRawOriginal()) !== $this->hashes->hash($expected->getRawOriginal())) {
                throw new RuntimeException('NFL publication locked source differs from its standalone admission.');
            }
            if (! $actual instanceof CanonicalPrediction) {
                if ($count > 0 && $count % 8 === 0) {
                    $context = $checks->context();
                }
                $count++;
                $context->watch($context->planExisting($actual), $actual, $depth);
            }
        }
        $connection = DB::connection();
        $receiptLength = $connection->getDriverName() === 'mysql' ? 'OCTET_LENGTH(evidence)' : 'length(CAST(evidence AS BLOB))';
        $receiptQuery = $connection->table(NflTabularReleaseTransitions::RECEIPTS)->where('id', $state['receipt']['id'])
            ->whereRaw($receiptLength.' <= 2097152')->limit(2)->lockForUpdate();
        $componentQuery = $this->componentQuery($state['componentIds'])->lockForUpdate();
        $marketQuery = $connection->table('prediction_markets')->where('prediction_id', $state['prediction']->id)->orderBy('id')->limit(5)->select('id')->lockForUpdate();
        $predictionQuery = $connection->table('predictions')->where('id', $state['prediction']->id)->limit(2)
            ->select($checks->existingSelection(new CanonicalPrediction))->lockForUpdate();
        $queries = [];
        foreach ([$receiptQuery, $componentQuery, $marketQuery, $predictionQuery] as $query) {
            $queries[] = [$query->toSql(), $connection->prepareBindings($query->getBindings())];
        }
        $static = $this->predictionIdentity($state['prediction']->getRawOriginal());
        $checks->guardCommit(function (PDO $pdo) use ($state, $queries, $static): void {
            $results = [];
            foreach ($queries as [$sql, $bindings]) {
                $statement = $pdo->prepare($sql);
                $statement->execute($bindings);
                $results[] = $statement->fetchAll(PDO::FETCH_ASSOC);
            }
            if (count($results[0]) !== 1 || $this->hashes->hash($results[0][0]) !== $this->hashes->hash($state['receipt'])
                || $this->hashes->hash($results[1]) !== $this->hashes->hash($state['components'])
                || array_map('intval', array_column($results[2], 'id')) !== $state['marketIds']
                || count($results[3]) !== 1 || ! in_array($results[3][0]['__prediction_payload_oversized'] ?? null, [0, '0'], true)
                || $this->predictionIdentity($results[3][0]) !== $static
                || $results[3][0]['publication_state'] !== 'published') {
                throw new RuntimeException('NFL publication receipt, source inventory or frozen prediction changed at physical commit.');
            }
        });
    }

    private function target(): array
    {
        $connection = DB::connection();
        $pdo = $connection->getPdo();
        $identity = app(EloWriteTargetIdentity::class)->describeOwned($connection, $pdo);
        $clock = $connection->getDriverName() === 'mysql'
            ? $pdo->query('SELECT @@session.time_zone AS tz, @@session.transaction_isolation AS isolation_mode')->fetch(PDO::FETCH_ASSOC) : null;
        $configuration = [$connection->getConfig(), $connection->getTablePrefix(), DB::getDefaultConnection(), config('app.code_version'),
            config('app.timezone'), config('nfl'), config('nfl_ml.canonical_activation'), config('nfl_ml.process')];
        $assert = function () use ($connection, $pdo, $identity, $configuration, $clock): void {
            if (DB::connection() !== $connection || $connection->getRawPdo() !== $pdo
                || app(EloWriteTargetIdentity::class)->describeOwned($connection, $pdo) !== $identity
                || ($clock !== null && $pdo->query('SELECT @@session.time_zone AS tz, @@session.transaction_isolation AS isolation_mode')->fetch(PDO::FETCH_ASSOC) !== $clock)
                || $configuration !== [$connection->getConfig(), $connection->getTablePrefix(), DB::getDefaultConnection(), config('app.code_version'),
                    config('app.timezone'), config('nfl'), config('nfl_ml.canonical_activation'), config('nfl_ml.process')]) {
                throw new RuntimeException('NFL publication physical source, qualified configuration or owner changed.');
            }
        };

        return compact('identity', 'assert');
    }

    private function predictionIdentity(array $row): string
    {
        return $this->hashes->hash(array_diff_key($row, array_flip(['publication_state', 'published_at', 'superseded_at', 'updated_at', '__prediction_payload_oversized'])));
    }

    private function uniqueSources(array $rows): array
    {
        $unique = [];
        foreach ($rows as $row) {
            $unique[$row->getTable().':'.$row->getKey()] = $row;
        }

        return array_values($unique);
    }

    private function row(Model $model, mixed $id, PredictionPersistenceChecks $checks, bool $lock = false): Model
    {
        $row = $model->newQuery()->useWritePdo()->whereKey($id)->select($checks->existingSelection($model))
            ->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail();
        $checks->assertHydrated($row);

        return $row;
    }

    private function publicRow(Model $model, string $publicId, PredictionPersistenceChecks $checks): Model
    {
        return $this->row($model, $model->newQuery()->useWritePdo()->where('public_id', $publicId)->soleValue('id'), $checks);
    }

    private function componentQuery(array $ids): Builder
    {
        $length = DB::connection()->getDriverName() === 'mysql' ? 'OCTET_LENGTH(configuration)' : 'length(CAST(configuration AS BLOB))';

        return DB::table('calculation_release_components')->useWritePdo()->whereIn('calculation_release_id', array_values(array_unique($ids)))
            ->select(['id', 'calculation_release_id', 'model_artifact_id', 'component_type', 'role', 'market_type', 'weight', 'created_at', 'updated_at'])
            ->selectRaw('CASE WHEN '.$length.' <= 65536 THEN configuration ELSE NULL END AS configuration')
            ->orderBy('calculation_release_id')->orderBy('id')->limit(5);
    }

    private function componentRows(array $ids): array
    {
        $rows = $this->componentQuery($ids)->get()->map(fn ($row) => (array) $row)->all();
        if (count($rows) > 3 || collect($rows)->contains(fn ($row) => $row['configuration'] === null)) {
            throw new RuntimeException('NFL publication component inventory is unsupported.');
        }

        return $rows;
    }
}
