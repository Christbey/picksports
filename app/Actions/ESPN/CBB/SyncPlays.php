<?php

namespace App\Actions\ESPN\CBB;

use App\Actions\ESPN\AbstractSyncPlays;
use App\DataTransferObjects\ESPN\CbbPlayData;
use App\Models\CBB\Game;
use App\Models\CBB\Play;
use App\Models\CBB\Team;
use App\Services\ESPN\CBB\EspnService;
use App\Support\ScoreObservation;
use Illuminate\Database\Eloquent\Model;

class SyncPlays extends AbstractSyncPlays
{
    protected const GAME_MODEL_CLASS = Game::class;

    public function __construct(EspnService $espnService)
    {
        parent::__construct($espnService);
    }

    protected const PLAY_MODEL_CLASS = Play::class;

    protected const TEAM_MODEL_CLASS = Team::class;

    protected const PLAY_DTO_CLASS = CbbPlayData::class;

    protected const SKIP_UNCHANGED_REFRESH = true;

    protected function validatePlayBatchForGame(Model $game, array $dtos): void
    {
        if ($game->status !== config('cbb.statuses.final')) {
            return;
        }
        $last = $dtos[array_key_last($dtos)];
        if ($last->homeScore === null || $last->awayScore === null
            || $last->homeScore !== ScoreObservation::known($game->home_score)
            || $last->awayScore !== ScoreObservation::known($game->away_score)) {
            throw new \RuntimeException('CBB play feed does not reach the stored final score; preserving stored plays.');
        }
    }
}
