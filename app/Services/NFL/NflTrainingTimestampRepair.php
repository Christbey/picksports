<?php

namespace App\Services\NFL;

use App\Models\ModelRun;
use App\Models\NFL\Game;
use App\Models\NFL\Prediction;
use App\Models\PredictionFeatureSnapshot;
use App\Services\Predictions\PredictionFeatureSnapshotArchive;
use App\Services\Predictions\PredictionPersistenceChecks;
use App\Services\Predictions\SnapshotProvenanceResolver;
use App\Support\Json\JsonAllocationBudget;
use App\Support\Sports\LegacyTimestampCarrier;
use Ramsey\Uuid\Uuid;
use RuntimeException;

/** Repairs only the demonstrated UTC-clock/application-wall defect; never recalculates inputs. */
final class NflTrainingTimestampRepair
{
    public const POLICY = 'nfl-training-timestamp-repair-v1';

    public function inspect(int $id, int $season): array
    {
        return $this->prepare($id, $season)['plan'];
    }

    public function apply(array $expected): array
    {
        $prepared = $this->prepare((int) $expected['source_snapshot_id'], (int) $expected['season']);
        if ($prepared['plan'] !== $expected) {
            throw new RuntimeException('Timestamp repair plan changed; inspect again before applying.');
        }
        ['source' => $source, 'game' => $game, 'checks' => $checks, 'plan' => $plan, 'lineage' => $lineage, 'run' => $run] = $prepared;
        $sourceFrame = $checks->planExisting($source);
        $gameFrame = $checks->planExisting($game);
        $runFrame = $checks->planExisting($run);
        $attributes = array_intersect_key($source->getRawOriginal(), array_flip($source->getFillable()));
        $attributes['prediction_table'] = 'nfl_games';
        $attributes['prediction_id'] = $game->id;
        $attributes['canonical_prediction_id'] = null;
        $attributes['snapshot_run_id'] = $plan['repair_snapshot_run_id'];
        $attributes['features_available_at'] = $plan['corrected_availability'];
        $attributes['generated_at'] = LegacyTimestampCarrier::forInstant(now()->toImmutable())?->format('Y-m-d H:i:s')
            ?? throw new RuntimeException('Repair generation time cannot be represented.');
        $lineage['timestamp_repair'] = $plan;
        $attributes['lineage_metadata'] = json_encode($lineage, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);

        return $checks->transaction(function (int $depth) use ($source, $game, $run, $checks, $sourceFrame, $gameFrame, $runFrame, $attributes, $plan): array {
            $currentGame = $game->newQuery()->select($checks->existingSelection($game))->lockForUpdate()->findOrFail($game->id);
            $checks->assertHydrated($currentGame);
            $checks->watch($gameFrame, $currentGame, $depth);
            $prediction = Prediction::query()->select($checks->existingSelection(new Prediction))
                ->where('game_id', $game->id)->lockForUpdate()->firstOrFail();
            $checks->assertHydrated($prediction);
            if ((int) $prediction->id !== (int) $source->prediction_id) {
                throw new RuntimeException('Parent forecast identity changed.');
            }
            $checks->watch($checks->planExisting($prediction), $prediction, $depth);
            $currentRun = $run->newQuery()->select($checks->existingSelection($run))->lockForUpdate()->findOrFail($run->id);
            $checks->assertHydrated($currentRun);
            $checks->watch($runFrame, $currentRun, $depth);
            $parent = $source->newQuery()->without('metadataPayload')->select($checks->existingSelection($source))->lockForUpdate()->findOrFail($source->id);
            $checks->assertHydrated($parent);
            $checks->watch($sourceFrame, $parent, $depth);
            $prototype = new PredictionFeatureSnapshot;
            $existing = $prototype->newQuery()->without('metadataPayload')->select($checks->existingSelection($prototype))
                ->where('snapshot_run_id', $plan['repair_snapshot_run_id'])->lockForUpdate()->first();
            $expectedAttributes = $attributes;
            if ($existing !== null) {
                $checks->assertHydrated($existing);
                $expectedAttributes['generated_at'] = $existing->getRawOriginal('generated_at');
            }
            // Raw copy preserves JSON scalar types and archive-free original bytes through native SQL JSON encoding.
            $candidate = (new PredictionFeatureSnapshot)->setConnection($game->getConnectionName());
            $candidate->setRawAttributes($expectedAttributes, true);
            $frame = $checks->planExisting($candidate);
            if ($existing === null) {
                if (! $candidate->save()) {
                    throw new RuntimeException('Timestamp repair capture was cancelled.');
                }
                $existing = $candidate;
            }
            $checks->watch($frame, $existing, $depth);
            $checks->verify($depth);

            return ['source_snapshot_id' => $source->id, 'snapshot_id' => $existing->id,
                'snapshot_run_id' => $existing->snapshot_run_id, 'status' => $existing->wasRecentlyCreated ? 'created' : 'existing'];
        });
    }

    private function prepare(int $id, int $season): array
    {
        $connection = (new PredictionFeatureSnapshot)->getConnection();
        if ($connection->transactionLevel() !== 0 || $id < 1 || $season < 2000 || $season > 2100) {
            throw new RuntimeException('Timestamp repair requires a standalone bounded source inspection.');
        }
        $checks = new PredictionPersistenceChecks($connection, $connection->getPdo());
        $source = PredictionFeatureSnapshot::query()->without('metadataPayload')->select($checks->existingSelection(new PredictionFeatureSnapshot))->findOrFail($id);
        $checks->assertHydrated($source);
        $game = Game::query()->select($checks->existingSelection(new Game))->findOrFail($source->game_id);
        $checks->assertHydrated($game);
        $metadata = $this->inlineObject($source->getRawOriginal('model_metadata'));
        $features = $this->inlineObject($source->getRawOriginal('features'));
        $lineage = $this->inlineObject($source->getRawOriginal('lineage_metadata'));
        if ($source->sport !== 'nfl' || $source->prediction_table !== 'nfl_predictions' || $source->model_run_id === null || $source->generated_at === null
            || ! Uuid::isValid((string) $source->snapshot_run_id) || preg_match('/^[a-f0-9]{64}$/D', (string) $source->feature_hash) !== 1
            || $game->status !== 'STATUS_FINAL' || (int) $game->season !== $season || ! in_array((string) $game->season_type, ['2', 'regular'], true)
            || ! $source->pregame_safe || $source->availability_status !== 'verified_reconstruction'
            || ($lineage['historical_profile'] ?? null) !== 'full-historical' || ($lineage['point_in_time_verified'] ?? null) !== true
            || ($lineage['run_type'] ?? null) !== 'historical_reconstruction'
            || ($lineage['verification_method'] ?? null) !== 'profile_contract_uses_only_sources_as_of_game_start'
            || data_get($metadata, 'qb_form.applied') !== false || isset($features[PredictionFeatureSnapshotArchive::MARKER])
            || isset($metadata[PredictionFeatureSnapshotArchive::MARKER]) || isset($lineage['timestamp_repair'])) {
            throw new RuntimeException('Snapshot is not an eligible verified inline timestamp-defect parent.');
        }
        $clock = $game->getRawOriginal('game_time');
        $start = app(SnapshotProvenanceResolver::class)->gameStartAt($game);
        $carrier = $start === null ? null : LegacyTimestampCarrier::forInstant($start);
        $corrected = $carrier?->format('Y-m-d H:i:s');
        $oldWall = substr((string) $game->getRawOriginal('game_date'), 0, 10).' '.$clock;
        if (! is_string($clock) || preg_match('/^\d{2}:\d{2}:\d{2}$/D', $clock) !== 1 || $corrected === null
            || $source->getRawOriginal('game_start_at') !== $corrected || $source->getRawOriginal('features_available_at') !== $oldWall
            || $oldWall <= $corrected || $source->generated_at->lt($start)) {
            throw new RuntimeException('Snapshot does not match the exact historical clock-offset defect.');
        }
        if (! Prediction::query()->where('game_id', $game->id)->whereKey($source->prediction_id)->exists()) {
            throw new RuntimeException('Parent forecast identity does not belong to its completed Game.');
        }
        $run = ModelRun::query()->select($checks->existingSelection(new ModelRun))->findOrFail($source->model_run_id);
        $checks->assertHydrated($run);
        if ($run->sport !== 'nfl' || $run->status !== 'completed' || $run->model_version !== $source->model_version
            || $run->feature_version !== $source->feature_version || $run->blend_version !== $source->blend_version) {
            throw new RuntimeException('Parent model-run context does not match the verified snapshot.');
        }
        $sourceHash = hash('sha256', json_encode($source->getRawOriginal(), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        $context = [$game->id, $game->season, $game->season_type, $game->status, $game->getRawOriginal('game_date'), $clock,
            $game->home_team_id, $game->away_team_id, $game->home_score, $game->away_score];
        $plan = ['policy' => self::POLICY, 'season' => $season, 'source_snapshot_id' => $source->id,
            'source_snapshot_run_id' => $source->snapshot_run_id,
            'model_run_context_sha256' => hash('sha256', json_encode($run->only(['id', 'sport', 'status', 'model_version', 'feature_version', 'blend_version', 'config_hash', 'code_version']), JSON_THROW_ON_ERROR)), 'game_id' => $game->id, 'source_sha256' => $sourceHash,
            'game_context_sha256' => hash('sha256', json_encode($context, JSON_THROW_ON_ERROR)),
            'original_availability' => $oldWall, 'corrected_availability' => $corrected,
            'repair_snapshot_run_id' => Uuid::uuid5(Uuid::NAMESPACE_URL, self::POLICY.':'.$source->id.':'.$source->snapshot_run_id.':'.$corrected)->toString()];

        return compact('source', 'game', 'run', 'checks', 'plan', 'lineage');
    }

    private function inlineObject(mixed $raw): array
    {
        if (! is_string($raw)) {
            throw new RuntimeException('Timestamp repair requires an existing inline JSON object.');
        }
        JsonAllocationBudget::inspect($raw, 8388608, 20000, 32, 'Timestamp repair source');
        $value = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($value) || array_is_list($value)) {
            throw new RuntimeException('Timestamp repair requires an existing inline JSON object.');
        }

        return $value;
    }
}
