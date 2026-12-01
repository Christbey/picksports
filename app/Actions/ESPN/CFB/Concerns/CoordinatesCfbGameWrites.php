<?php

namespace App\Actions\ESPN\CFB\Concerns;

use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\Game;
use App\Models\SportEvent;
use App\Services\CFB\Elo\CfbGameProducerCoordinator;
use Closure;
use Illuminate\Database\Eloquent\Model;

trait CoordinatesCfbGameWrites
{
    protected function beforeProviderWork(): void
    {
        app(CfbGameProducerCoordinator::class)->preflight();
    }

    protected function mutateProviderGame(Model $game, array $payload, string $producer, Closure $mutate, ?bool $reportedNeutralSite = null): SportEvent
    {
        if (! $game instanceof Game) {
            throw new EloAdmissionRefused('cfb_clock_producer_wrong_game_type', [], []);
        }

        return app(CfbGameProducerCoordinator::class)->mutateAndSync($game, $payload, $producer, $mutate, $reportedNeutralSite);
    }

    protected function createProviderGame(string $gameClass, array $attributes, array $payload, ?bool $reportedNeutralSite = null): Model
    {
        if ($gameClass !== Game::class) {
            throw new EloAdmissionRefused('cfb_clock_producer_wrong_game_type', [], []);
        }

        return app(CfbGameProducerCoordinator::class)->createAndSync($attributes, $reportedNeutralSite);
    }
}
