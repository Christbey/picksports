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
