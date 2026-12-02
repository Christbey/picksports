<?php

namespace App\Services\NFL;

use App\Models\NFL\Game;
use App\Models\NFL\Prediction;
use App\Models\PredictionFeatureSnapshot;
use App\Services\Predictions\ModelRunRecorder;
use App\Services\Predictions\PredictionDeliverySource;
use App\Services\Predictions\PredictionFeatureSnapshotRecorder;
use App\Services\Predictions\PredictionPersistenceChecks;
use RuntimeException;

class NflPredictionPublisher
{
    /** Append-only Game-owned training capture; the existing forecast remains frozen and reader selection is unchanged. */
    public function captureHistoricalTraining(Game $game, array $predictionData, array $snapshotData): array
    {
        if (! $game->exists || $game->isDirty() || $game->status !== 'STATUS_FINAL'
            || ($snapshotData['run_type'] ?? null) !== 'historical_reconstruction') {
            throw new RuntimeException('Training capture requires a persisted completed historical game.');
        }
        $prototype = new Prediction;
        $connection = $game->getConnection();
        $pdo = $connection->getPdo();
        if ($prototype->getConnection() !== $connection || $prototype->getConnection()->getPdo() !== $pdo) {
            throw new RuntimeException('Training capture requires one unchanged owner PDO.');
        }
        $runContext = app(ModelRunRecorder::class)->preparePredictionContext('nfl');
        $checks = new PredictionPersistenceChecks($connection, $pdo);
        $gameFrame = $checks->planExisting($game);

        return $checks->transaction(function (int $depth) use ($game, $gameFrame, $prototype, $predictionData, $snapshotData, $checks, $runContext): array {
            $owner = $game->newQuery()->select($checks->existingSelection($game))->lockForUpdate()->findOrFail($game->getKey());
            $checks->assertHydrated($owner);
            $checks->watch($gameFrame, $owner, $depth);
            $prediction = $prototype->newQuery()->select($checks->existingSelection($prototype))
                ->where('game_id', $owner->getKey())->lockForUpdate()->first();
            if ($prediction === null) {
                throw new RuntimeException('Training capture requires an existing forecast identity; no forecast is created.');
            }
            $checks->assertHydrated($prediction);
            $checks->watch($checks->planExisting($prediction), $prediction, $depth);
            $snapshotData['run_parameters'] = [...(array) ($snapshotData['run_parameters'] ?? []), 'capture_purpose' => 'training_only'];
            $snapshotData['model_metadata'] = [...(array) ($snapshotData['model_metadata'] ?? []),
                'training_capture' => ['forecast_id' => $prediction->getKey(), 'public_forecast_changed' => false]];
            $snapshot = app(PredictionFeatureSnapshotRecorder::class)->record(
                $owner, $owner, 'nfl', $predictionData, $snapshotData, $runContext, $checks,
            );
            $checks->verify($depth);

            return [$prediction, $snapshot];
        });
    }

    /** @return array{0: Prediction, 1: PredictionFeatureSnapshot} */
    public function publish(Game $game, array $predictionData, array $snapshotData): array
    {
        if ($game->status !== 'STATUS_FINAL') {
            app(PredictionDeliverySource::class)->assertLegacyWriterAvailable('nfl');
        }

        $prototype = new Prediction;
        $connection = $game->getConnection();
        $pdo = $connection->getPdo();
        if ($prototype->getConnection() !== $connection || $prototype->getConnection()->getPdo() !== $pdo) {
            throw new RuntimeException('NFL forecast publication requires one unchanged owner PDO.');
        }
        $gameId = $game->getKey();
        $runContext = app(ModelRunRecorder::class)->preparePredictionContext('nfl');
        $checks = new PredictionPersistenceChecks($connection, $pdo);

        return $checks->transaction(function (int $depth) use ($game, $gameId, $predictionData, $snapshotData, $prototype, $checks, $runContext): array {
            // Owner lock only: this does not requalify the caller's prepared historical inputs.
            $owner = $game->newQuery()->select($game->getKeyName())->lockForUpdate()->findOrFail($gameId);
            $checks->assertOwner($owner->getConnection());
            $frame = $checks->plan($prototype, [...$predictionData, 'game_id' => $gameId]);
            $prediction = $prototype->newQuery()->select($checks->existingSelection($prototype))
                ->firstOrCreate(['game_id' => $gameId], $predictionData);
            $checks->assertHydrated($prediction);
            $predictionId = $prediction->getKey();
            if (! $prediction->exists || $predictionId === null
                || (! $prediction->wasRecentlyCreated && $prediction->fill($predictionData)->save() !== true)
                || $prediction->getKey() !== $predictionId) {
                throw new RuntimeException('NFL forecast persistence was cancelled.');
            }
            $checks->watch($frame, $prediction, $depth);
            $snapshot = app(PredictionFeatureSnapshotRecorder::class)->record(
                $prediction, $game, 'nfl', $predictionData, $snapshotData, $runContext, $checks,
            );
            $checks->verify($depth);

            return [$prediction, $snapshot];
        });
    }
}
