<?php

namespace App\Services\Predictions\Readiness;

use App\Exceptions\EloAdmissionRefused;
use Carbon\CarbonInterface;
use Closure;
use Generator;
use Illuminate\Cache\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\LazyCollection;
use Throwable;

final class PredictionReadiness
{
    private bool $unavailable = false;

    private function cache(): ?Repository
    {
        $store = config('prediction_readiness.store');
        $driver = config("cache.stores.{$store}.driver");
        if ($this->unavailable || ! in_array(config('prediction_readiness.mode'), ['observe', 'enforce'], true)
            || ($driver !== 'redis' && ! ($driver === 'array' && app()->runningUnitTests()))) {
            return null;
        }

        return Cache::store($store);
    }

    private function degraded(Throwable $error): void
    {
        $this->unavailable = true;
        Log::warning('Prediction readiness unavailable, using normal validation', ['exception_type' => $error::class]);
    }

    private function team(string $sport, int $id): string
    {
        return "prediction:elo-revision:{$sport}:{$id}";
    }

    /** Called only after the Elo transaction commits. Never make cache availability a writer prerequisite. */
    public function receiptCommitted(string $sport, int $home, int $away): void
    {
        try {
            $this->cache()?->putMany(array_fill_keys([$this->team($sport, $home), $this->team($sport, $away)], bin2hex(random_bytes(16))), 86400);
        } catch (Throwable $error) {
            $this->degraded($error);
        }
    }

    /** @return Generator<int, array{Model, Closure}> One bounded multi-get per page, no relationship loads. */
    public function candidates(iterable $games, string $sport, string $purpose, bool $enabled = true): Generator
    {
        if (! $enabled || config('prediction_readiness.mode') === 'off') {
            foreach ($games as $game) {
                yield [$game, static fn (Closure $generate) => $generate()];
            }

            return;
        }
        foreach (LazyCollection::make(function () use ($games) {
            yield from $games;
        })->chunk(100) as $page) {
            $entries = $keys = $values = [];
            $cache = null;
            foreach ($page as $game) {
                $attributes = $game->getAttributes();
                $event = $game->relationLoaded('sportEvent') ? $game->getRelation('sportEvent') : null;
                $start = $event?->starts_at;
                $id = $game->getKey();
                $key = "prediction:blocked:v1:{$sport}:".($attributes['season'] ?? '').":{$id}:{$purpose}";
                $teams = [$this->team($sport, (int) ($attributes['home_team_id'] ?? 0)), $this->team($sport, (int) ($attributes['away_team_id'] ?? 0))];
                $identity = [config('prediction_readiness.revision'), config("elo_integrity.calculation_versions.{$sport}"),
                    array_intersect_key($attributes, array_flip(['sport_event_id', 'home_team_id', 'away_team_id', 'game_date', 'game_time', 'status', 'season_type', 'probable_home_pitcher_espn_id', 'probable_away_pitcher_espn_id', 'projected_home_pitcher_espn_id', 'projected_away_pitcher_espn_id'])),
                    $start?->getTimestamp(), $event?->getRawOriginal('status')];
                foreach (['homeTeam', 'awayTeam'] as $relation) {
                    $identity[] = $game->relationLoaded($relation) ? $game->getRelation($relation)?->getKey() : null;
                }
                $entries[] = [$game, $key, $teams, $identity, $start, "prediction:run:{$sport}:{$id}"];
                array_push($keys, $key, ...$teams);
            }
            try {
                $cache = $this->cache();
                $values = $cache?->many(array_values(array_unique($keys))) ?? [];
            } catch (Throwable $error) {
                $cache = null;
                $this->degraded($error);
            }
            foreach ($entries as [$game, $key, $teams, $identity, $start, $lockKey]) {
                // Snapshot revisions BEFORE calculation. A concurrent commit makes a late refusal stale.
                $fingerprint = hash('sha256', serialize([$identity, $values[$teams[0]] ?? null, $values[$teams[1]] ?? null]));
                yield [$game, fn (Closure $generate, ?CarbonInterface $tipoff = null) => $this->attempt($cache, $key, $lockKey, $values[$key] ?? null, $fingerprint, $tipoff ?? $start, $generate)];
            }
        }
    }

    private function attempt(?Repository $cache, string $key, string $lockKey, mixed $block, string $fingerprint, ?CarbonInterface $start, Closure $generate): mixed
    {
        if (! $cache || $this->unavailable || ! $start || $start->isPast()) {
            return $generate();
        }
        $enforce = config('prediction_readiness.mode') === 'enforce';
        $seconds = $start->getTimestamp() - now()->getTimestamp();
        $interval = match (true) {
            $seconds > 48 * 3600 => 7200,
            $seconds > 24 * 3600 => 3600,
            $seconds > 6 * 3600 => 1800,
            $seconds > 3600 => 900,
            $seconds > 900 => 300,
            default => 0,
        };
        $matches = static fn (mixed $block): bool => is_array($block) && ($block['fingerprint'] ?? null) === $fingerprint
            && is_int($block['at'] ?? null) && $block['at'] <= now()->timestamp && now()->timestamp < $block['at'] + $interval;
        $held = $matches($block);
        if ($held && $enforce) {
            throw new PredictionDeferred('Waiting for prediction inputs.');
        }
        $lock = null;
        if ($enforce) {
            try {
                $lock = $cache->lock($lockKey, 300);
                $acquired = $lock->get();
            } catch (Throwable $error) {
                $this->degraded($error);

                return $generate();
            }
            if (! $acquired) {
                throw new PredictionDeferred('Prediction already processing.');
            }
        }
        try {
            // A concurrent pass can finish between page prefetch and lease acquisition.
            // Only recheck candidates about to generate. Warm holds stay batched.
            if ($enforce && $interval > 0) {
                try {
                    $block = $cache->get($key);
                } catch (Throwable $error) {
                    $this->degraded($error);

                    return $generate();
                }
                if ($matches($block)) {
                    throw new PredictionDeferred('Waiting for prediction inputs.');
                }
            }
            try {
                $result = $generate();
            } catch (EloAdmissionRefused|MissingPredictionTeams $error) {
                $source = $error instanceof EloAdmissionRefused ? ($error->evidence['game_id'] ?? null) : null;
                $missingReceipt = $error instanceof EloAdmissionRefused
                    && $error->reason === 'unreceipted_prior_final' && is_int($source) && $source > 0;
                if ($interval && ($error instanceof MissingPredictionTeams || $missingReceipt)) {
                    try {
                        $cache->put($key, [
                            'fingerprint' => $fingerprint,
                            'at' => now()->timestamp,
                            'reason' => $error instanceof MissingPredictionTeams ? 'missing_teams' : $error->reason,
                            'source_game_id' => $source,
                        ], $interval);
                    } catch (Throwable $failure) {
                        $this->degraded($failure);
                    }
                }
                throw $error;
            }
            if ($held) {
                Log::warning('Prediction readiness observation would have skipped successful generation', ['key' => $key]);
            }
            if ($block !== null) {
                try {
                    $cache->forget($key);
                } catch (Throwable $failure) {
                    $this->degraded($failure);
                }
            }

            return $result;
        } finally {
            try {
                $lock?->release();
            } catch (Throwable $failure) {
                $this->degraded($failure);
            }
        }
    }
}
