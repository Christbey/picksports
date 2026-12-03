<?php

namespace App\Services\NFL\Predictions;

use App\Application\Predictions\Data\CalculationReleaseData;
use App\Models\CalculationRelease;
use App\Models\ModelArtifact;
use App\Models\NFL\Game;
use App\Services\Infrastructure\OwnedMlRuntimeRelease;
use App\Services\NFL\NflTabularInputCapture;
use App\Services\NFL\NflTabularModelInferenceService;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Predictions\PredictionPersistenceChecks;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Standalone scientific preparation only. Publication must separately admit this source at physical commit. */
final class NflTabularInferencePreparation
{
    public function __construct(private readonly NflTabularReleaseRegistrar $sources, private readonly NflTabularInputCapture $captures,
        private readonly NflTabularModelInferenceService $inference, private readonly OwnedMlRuntimeRelease $runtime,
        private readonly CanonicalPayloadHasher $hashes) {}

    public function prepare(int $gameId, CalculationReleaseData $requested, ?string $expectedMarketHash = null): array
    {
        $connection = DB::connection();
        $pdo = $connection->getPdo();
        if ($connection->transactionLevel() !== 0 || $pdo->inTransaction()) {
            throw new RuntimeException('NFL tabular inference preparation requires standalone execution before SQL locks.');
        }
        $context = [$connection->getConfig(), $connection->getTablePrefix(), DB::getDefaultConnection(),
            config('nfl_ml'), config('ml.runtime'), config('app.code_version')];
        $assertContext = function () use ($connection, $pdo, $context): void {
            if (DB::connection() !== $connection || $connection->getRawPdo() !== $pdo
                || $connection->transactionLevel() !== 0 || $pdo->inTransaction()
                || $context !== [$connection->getConfig(), $connection->getTablePrefix(), DB::getDefaultConnection(),
                    config('nfl_ml'), config('ml.runtime'), config('app.code_version')]) {
                throw new RuntimeException('NFL tabular preparation target or configuration changed.');
            }
        };
        $command = config('nfl_ml.process.command');
        if (! is_array($command) || ! array_is_list($command) || count($command) !== 3
            || ! is_string($command[0]) || $command[1] !== '-m' || $command[2] !== 'picksports_nfl_ml'
            || ($runtime = $this->runtime->admission($command[0])) === null) {
            throw new RuntimeException('NFL canonical tabular inference requires the admitted owned runtime.');
        }
        $runtimeHash = $this->hashes->hash($runtime);
        $assertContext();
        $capacity = new NflShadowCapacity;
        if (! $capacity->claim()) {
            throw new RuntimeException('NFL tabular inference capacity is busy; retry through the existing queue policy.');
        }
        try {
            $checks = new PredictionPersistenceChecks($connection);
            $releaseId = CalculationRelease::query()->useWritePdo()->where('public_id', $requested->publicId)->soleValue('id');
            $release = $this->row(new CalculationRelease, $releaseId, $checks);
            if ($this->hashes->hash((array) CalculationReleaseData::fromModel($release)) !== $this->hashes->hash((array) $requested)
                || ! in_array($release->status, ['draft', 'approved'], true)
                || $release->invalidated_at !== null || $release->invalidated_at_utc !== null) {
                throw new RuntimeException('NFL tabular requested release differs from its admitted stored definition.');
            }
            $inspection = $this->sources->inspectRegistered($release->id);
            $binding = data_get($release->configuration, 'forecast.tabular');
            $game = $this->row(new Game, $gameId, $checks);
            $artifact = $this->row(new ModelArtifact, $binding['artifact_id'], $checks);
            $identity = $this->hashes->hash([$release->getRawOriginal(), $game->getRawOriginal(), $artifact->getRawOriginal()]);
            $capture = $this->captures->captureForCanonical($game);
            $this->assertCapture($capture, $binding);
            if ($expectedMarketHash !== null && (! preg_match('/\A[a-f0-9]{64}\z/D', $expectedMarketHash)
                || data_get($capture, 'canonical_market_binding.payload_sha256') !== $expectedMarketHash)) {
                throw new RuntimeException('NFL tabular preparation market differs from the frozen recommendation payload.');
            }
            $assertContext();
            $capacity->assertExecutionAllowed();
            $output = $this->inference->predict($artifact, $capture['features'], $capacity);
            $inferredAt = CarbonImmutable::now('UTC');
            $assertContext();
            $capacity->assertExecutionAllowed();
            if (($output['artifact_id'] ?? null) !== $binding['artifact_id']
                || ($output['model_run_id'] ?? null) !== $binding['python_model_run_id']
                || ($output['dataset_hash'] ?? null) !== $binding['dataset_sha256']
                || ! is_string($output['feature_hash'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/D', $output['feature_hash']) !== 1) {
                throw new RuntimeException('NFL tabular prepared inference lineage differs.');
            }
            // Recompute the fresh numeric frame after execution; retain the original observation clock.
            $freshGame = $this->row(new Game, $gameId, $checks);
            $freshCapture = $this->captures->captureForCanonical($freshGame);
            $this->assertCapture($freshCapture, $binding);
            $sameFrame = fn (array $frame): string => $this->hashes->hash(array_diff_key($frame, ['content_hash' => true, 'observed_at_utc' => true]));
            $again = $this->sources->inspectRegistered($release->id);
            $freshRelease = $this->row(new CalculationRelease, $releaseId, $checks);
            $freshArtifact = $this->row(new ModelArtifact, $binding['artifact_id'], $checks);
            if ($identity !== $this->hashes->hash([$freshRelease->getRawOriginal(), $freshGame->getRawOriginal(), $freshArtifact->getRawOriginal()])
                || $inspection['plan_sha256'] !== $again['plan_sha256'] || $sameFrame($capture) !== $sameFrame($freshCapture)
                || $runtimeHash !== $this->hashes->hash($this->runtime->admission($command[0]))
                || $inferredAt->lt(CarbonImmutable::parse($capture['observed_at_utc']))
                || now()->gte(CarbonImmutable::parse($capture['game_start_at_utc']))) {
                throw new RuntimeException('NFL tabular preparation source, runtime or pregame cutoff changed during inference.');
            }
            $assertContext();
            $capacity->assertExecutionAllowed();

            return ['frozen_forecast' => ['version' => NflTabularCanonicalForecast::VERSION,
                'binding_sha256' => $this->hashes->hash($binding), 'capture' => $capture, 'inference' => $output,
                'inferred_at_utc' => $inferredAt->format('Y-m-d\TH:i:s.u\Z')],
                'preparation' => ['release_id' => $release->id, 'game_id' => $gameId,
                    'registered_source_plan_sha256' => $inspection['plan_sha256'], 'source_rows_sha256' => $identity,
                    'runtime_admission_sha256' => $runtimeHash, 'publication_authorized' => false]];
        } finally {
            $capacity->release();
        }
    }

    private function assertCapture(array $capture, array $binding): void
    {
        $body = $capture;
        unset($body['content_hash']);
        if (($capture['status'] ?? null) !== 'captured' || ($capture['content_hash'] ?? null) !== $this->hashes->hash($body)
            || ($capture['feature_version'] ?? null) !== $binding['feature_version']
            || ($capture['schema_sha256'] ?? null) !== $binding['schema_file_sha256']
            || ($capture['source_hash'] ?? null) !== $binding['package_source_sha256']
            || data_get($capture, 'canonical_market_binding.version') !== 'nfl-canonical-market-binding-v1') {
            throw new RuntimeException('NFL tabular preparation requires a fresh matching canonical feature capture.');
        }
    }

    private function row(Model $model, mixed $id, PredictionPersistenceChecks $checks): Model
    {
        $row = $model->newQuery()->useWritePdo()->whereKey($id)->select($checks->existingSelection($model))->firstOrFail();
        $checks->assertHydrated($row);

        return $row;
    }
}
