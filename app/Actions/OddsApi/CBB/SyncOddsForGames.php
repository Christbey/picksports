<?php

namespace App\Actions\OddsApi\CBB;

use App\Actions\OddsApi\AbstractCollegeBasketballSyncOddsForGames;
use App\Models\CBB\Game;
use App\Services\CBB\CbbOddsWriteGuard;
use App\Services\OddsApi\GameOddsSnapshotRecorder;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

class SyncOddsForGames extends AbstractCollegeBasketballSyncOddsForGames
{
    protected const SPORT_KEY = 'basketball_ncaab';

    protected const GAME_MODEL_CLASS = Game::class;

    protected function persistMatchedOdds(Model $game, array $event, array $extractedOddsData): void
    {
        if (! $game instanceof Game || ! is_string($event['id'] ?? null)) {
            throw new RuntimeException('A CBB odds identity is required.');
        }
        app(CbbOddsWriteGuard::class)->persist($game, $event['id'], function (Game $locked) use ($event, $extractedOddsData): array {
            $this->gameOddsSnapshotRecorder ??= app(GameOddsSnapshotRecorder::class);
            $this->gameOddsSnapshotRecorder->record($this->snapshotSportKey(), $locked, $event, $extractedOddsData);
            $projection = ['odds_api_event_id' => $event['id'], 'odds_data' => $extractedOddsData, 'odds_updated_at' => now()->toImmutable()];
            if (! $locked->update($projection)) {
                throw new RuntimeException('CBB odds projection was refused.');
            }

            return $projection;
        });
    }
}
