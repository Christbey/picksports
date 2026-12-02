<?php

namespace App\Actions\ESPN\Concerns;

use App\Models\SportEvent;
use App\Services\Sports\SportEventIdentitySynchronizer;
use Closure;
use Illuminate\Database\Eloquent\Model;

/** Extension points keep sport-specific authority outside shared ESPN payload parsing. */
trait CoordinatesProviderGameWrites
{
    protected function beforeProviderWork(): void {}

    protected function mutateProviderGame(Model $game, array $payload, string $producer, Closure $mutate, ?bool $reportedNeutralSite = null): SportEvent
    {
        return app(SportEventIdentitySynchronizer::class)->mutateAndSync($this->sportKey(), $game, $mutate, $reportedNeutralSite);
    }

    /** @param class-string<Model> $gameClass */
    protected function createProviderGame(string $gameClass, array $attributes, array $payload, ?bool $reportedNeutralSite = null): Model
    {
        return app(SportEventIdentitySynchronizer::class)->createAndSync($this->sportKey(), $gameClass, $attributes, $reportedNeutralSite);
    }
}
