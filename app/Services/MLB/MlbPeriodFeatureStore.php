<?php

namespace App\Services\MLB;

use App\Models\MLB\Game;
use App\Models\MLB\PeriodFeatureSnapshot;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Support\MLB\MlbGameStart;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MlbPeriodFeatureStore
{
    public const FEATURE_VERSION = 'mlb-period-live-v2-observed-start';

    public function __construct(private readonly MlbPeriodFeatureBuilder $builder) {}

    /**
     * @param  Collection<int, Game>  $games
     * @return array<int, array<string, array<string, float|int|null>>>
     */
    public function forGames(Collection $games): array
    {
        $games = $this->validGames($games);
        if ($games->isEmpty()) {
            return [];
        }

        $features = $this->latestSnapshots($games->pluck('id')->all())
            ->mapWithKeys(fn (PeriodFeatureSnapshot $snapshot): array => [
                (int) $snapshot->game_id => array_intersect_key((array) $snapshot->features, MlbPeriodFeatureBuilder::MARKETS),
            ])
            ->all();

        return $features;
    }

    /**
     * @param  Collection<int, Game>  $games
     * @return Collection<int, PeriodFeatureSnapshot>
     */
    public function materialize(Collection $games): Collection
    {
        $games = $this->validGames($games);
        if ($games->isEmpty()) {
            return collect();
        }

        $featuresByGame = $this->builder->liveFeaturesForGames($games);
        $featureVersion = $this->featureVersion();

        return DB::transaction(function () use ($featureVersion, $games, $featuresByGame): Collection {
            return $games->map(function (Game $game) use ($featureVersion, $featuresByGame): ?PeriodFeatureSnapshot {
                $current = $game->newQuery()->lockForUpdate()->find($game->id);
                if ($current === null || MlbGameStart::for($current) === null || $current->start_context_hash !== $game->start_context_hash || ! in_array($current->status, ['STATUS_SCHEDULED', 'STATUS_DELAYED'], true)) {
                    return null;
                }
                $game = $current;
                $features = $featuresByGame[(int) $game->id] ?? null;
                if (! is_array($features) || $features === []) {
                    return null;
                }

                $prior = PeriodFeatureSnapshot::query()->where('game_id', $game->id)->where('feature_version', $featureVersion)->orderByDesc('id')->lockForUpdate()->first();
                if ($prior !== null && hash_equals((string) $prior->feature_hash, app(CanonicalPayloadHasher::class)->hash($prior->features))
                    && MlbGameStart::capturedFor($game, data_get($prior->features, '_start_observation'))
                    && app(CanonicalPayloadHasher::class)->hash(array_intersect_key($prior->features, MlbPeriodFeatureBuilder::MARKETS)) === app(CanonicalPayloadHasher::class)->hash($features)) {
                    return $prior;
                }
                $availableAt = CarbonImmutable::now('UTC');
                $legacyAvailableAt = MlbGameStart::legacyTimestamp($availableAt);
                if ($legacyAvailableAt === null) {
                    return null;
                }
                $features['_capture_id'] = (string) Str::uuid();
                $features['_start_observation'] = MlbGameStart::capture($game, $availableAt);
                $encoded = app(CanonicalPayloadHasher::class)->encode($features);
                $gameStart = MlbGameStart::for($game);
                $pregameSafe = $gameStart !== null && $availableAt->lessThan($gameStart) && MlbGameStart::observedBy($game, $availableAt);

                return PeriodFeatureSnapshot::query()->firstOrCreate(
                    [
                        'game_id' => (int) $game->id,
                        'feature_version' => $featureVersion,
                        'feature_hash' => hash('sha256', $encoded),
                    ],
                    [
                        'features' => $features,
                        'game_start_at' => MlbGameStart::canonical($game),
                        'features_available_at' => $legacyAvailableAt,
                        'pregame_safe' => $pregameSafe,
                        'availability_status' => $pregameSafe
                            ? 'observed_pregame'
                            : 'reconstructed_now',
                    ],
                );
            })->filter()->values();
        });
    }

    /**
     * @param  array<int, int>  $gameIds
     * @return Collection<int, PeriodFeatureSnapshot>
     */
    private function latestSnapshots(array $gameIds): Collection
    {
        if ($gameIds === []) {
            return collect();
        }

        $games = Game::query()->whereKey($gameIds)->get()->keyBy('id');

        return PeriodFeatureSnapshot::query()
            ->whereIn('game_id', $gameIds)
            ->where('feature_version', $this->featureVersion())
            ->orderByDesc('id')
            ->get()
            ->unique(fn (PeriodFeatureSnapshot $snapshot): int => (int) $snapshot->game_id)
            ->filter(fn (PeriodFeatureSnapshot $snapshot): bool => $snapshot->pregame_safe && isset($games[$snapshot->game_id]) && hash_equals((string) $snapshot->feature_hash, app(CanonicalPayloadHasher::class)->hash($snapshot->features)) && MlbGameStart::capturedFor($games[$snapshot->game_id], data_get($snapshot->features, '_start_observation')))
            ->values();
    }

    private function featureVersion(): string
    {
        return (string) config(
            'mlb_ml.period_models.feature_snapshot_version',
            self::FEATURE_VERSION,
        );
    }

    /** @param  Collection<int, mixed>  $games */
    private function validGames(Collection $games): Collection
    {
        foreach ($games as $game) {
            if ($game instanceof Game && ((new Game)->getConnection()->getName() !== $game->getConnection()->getName()
                || (new PeriodFeatureSnapshot)->getConnection()->getName() !== $game->getConnection()->getName())) {
                throw new \RuntimeException('MLB period captures require one coherent database connection.');
            }
        }

        return $games
            ->filter(fn (mixed $game): bool => $game instanceof Game && is_numeric($game->id))
            ->unique('id')
            ->values();
    }
}
