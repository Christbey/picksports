<?php

namespace App\Services\NFL;

use App\Actions\NFL\GeneratePredictionFromHistoricalElo;
use App\Models\NFL\Game;
use App\Services\Api\V2\CanonicalSportPredictionQuery;
use App\Services\ML\RemoteTrainingPreparation;
use App\Services\MLB\MlbTabularJsonBudget;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Predictions\CanonicalShadowInputs;
use App\Services\Predictions\SnapshotProvenanceResolver;
use App\Support\Json\JsonAllocationBudget;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use Throwable;

/** Optional current observation only; canonical publication still owns provenance authority. */
final class NflTabularInputCapture
{
    public const VERSION = 'nfl-tabular-input-capture-v1';

    public function __construct(private readonly GeneratePredictionFromHistoricalElo $calculator, private readonly CanonicalPayloadHasher $hashes) {}

    public function capture(Game $game): ?array
    {
        if (! config('nfl_ml.training_capture.enabled', false)) {
            return null;
        }

        return $this->observe($game, true);
    }

    /** Fresh private observation only; the separate collector owns source admission and persistence. */
    public function captureForShadow(Game $game): array
    {
        return $this->observe($game, false);
    }

    /** Fresh canonical input must bind its exact market payload; old observations are never supplemented. */
    public function captureForCanonical(Game $game): array
    {
        return $this->observe($game, false, true);
    }

    private function observe(Game $game, bool $reusePublished, bool $bindMarket = false): array
    {
        $kickoff = app(SnapshotProvenanceResolver::class)->gameStartAt($game);
        if (! $game->exists || $game->status !== 'STATUS_SCHEDULED' || ! in_array((string) $game->season_type, ['2', 'regular'], true)
            || $kickoff === null || now()->gte($kickoff)) {
            return $this->unavailable('game_not_eligible');
        }
        $context = self::gameContext($game);
        $prepared = clone $game;
        foreach ($game->getRelations() as $name => $relation) {
            if ($relation instanceof Model) {
                $prepared->setRelation($name, clone $relation);
            }
        }
        try {
            if ($bindMarket) {
                $rawMarket = $game->getAttributes()['odds_data'] ?? null;
                if (! is_string($rawMarket) || $rawMarket === '') {
                    throw new RuntimeException('Canonical feature capture requires a bounded market payload.');
                }
                JsonAllocationBudget::inspect($rawMarket, 2097152, 50000, 24);
            }
            $marketHash = $bindMarket ? $this->hashes->hash($game->odds_data) : null;
            $preview = $this->calculator->previewTrainingInputs($prepared);
            if ($preview === null || ($preview['historical_profile'] ?? null) !== 'full-historical'
                || ($preview['feature_version'] ?? null) !== config('nfl_ml.weekly_training.feature_version')) {
                throw new RuntimeException('Training preview does not match the declared feature contract.');
            }
            $features = $preview['tabular_features'] ?? null;
            if (! is_array($features) || array_is_list($features) || count($features) > 1024) {
                throw new RuntimeException('Training feature inventory is unsupported.');
            }
            foreach ($features as $name => $value) {
                if (! is_string($name) || preg_match('/^feature_[A-Za-z0-9_]{1,180}$/D', $name) !== 1
                    || ($value !== null && ! is_int($value) && ! is_float($value))
                    || (is_float($value) && ! is_finite($value))) {
                    throw new RuntimeException('Training feature scalar is unsupported.');
                }
            }
            $schema = (string) config('nfl_ml.weekly_training.schema_path');
            if (! is_file($schema) || is_link($schema) || filesize($schema) > 65536) {
                throw new RuntimeException('Training schema cannot be admitted.');
            }
            $captured = CarbonImmutable::now();
            if ($captured->gte($kickoff) || $context !== self::gameContext($prepared)
                || $context !== self::gameContext($game)
                || ($bindMarket && ($this->hashes->hash($prepared->odds_data) !== $marketHash
                    || $this->hashes->hash($game->odds_data) !== $marketHash))) {
                return $this->unavailable('capture_context_changed');
            }
            $payload = ['version' => self::VERSION, 'status' => 'captured', 'profile' => 'full-historical',
                'game_context' => $context, 'game_start_at_utc' => $kickoff->utc()->format('Y-m-d\TH:i:s.u\Z'),
                'observed_at_utc' => $captured->utc()->format('Y-m-d\TH:i:s.u\Z'),
                'model_version' => $preview['model_version'], 'feature_version' => $preview['feature_version'],
                'profile_configuration_hash' => $preview['profile_configuration_hash'],
                'schema_sha256' => hash_file('sha256', $schema),
                'source_hash' => app(RemoteTrainingPreparation::class)->sourceHash('nfl', base_path('ml/nfl')),
                'features' => $features, 'profile_outputs' => $preview['outputs'],
                'qb_form_context' => (array) data_get($preview, 'model_metadata.qb_form', []),
                ...($bindMarket ? ['canonical_market_binding' => ['version' => 'nfl-canonical-market-binding-v1', 'payload_sha256' => $marketHash]] : []),
                'public_forecast_changed' => false];
            // Pure allocation admission only; this helper grants no MLB or NFL source authority.
            MlbTabularJsonBudget::encode($payload, 131072, 20000, 16);
            $payload['content_hash'] = $this->hashes->hash($payload);
            // Source hashing and payload admission can take time; publication must still precede kickoff.
            if (now()->gte($kickoff) || $context !== self::gameContext($prepared)
                || $context !== self::gameContext($game)
                || ($bindMarket && ($this->hashes->hash($prepared->odds_data) !== $marketHash
                    || $this->hashes->hash($game->odds_data) !== $marketHash))) {
                return $this->unavailable('capture_context_changed');
            }

            $observation = $reusePublished ? ($this->reusePublishedObservation($game, $payload) ?? $payload) : $payload;
            if (now()->gte($kickoff) || $context !== self::gameContext($game)
                || ($bindMarket && ($this->hashes->hash($prepared->odds_data) !== $marketHash
                    || $this->hashes->hash($game->odds_data) !== $marketHash))) {
                return $this->unavailable('capture_context_changed');
            }

            return $observation;
        } catch (Throwable) {
            // Optional evidence refusal must not replace or block the independently calculated public forecast.
            return $this->unavailable('feature_capture_refused');
        }
    }

    /** Reuse a genuinely recorded equivalent observation; never renew its availability clock. */
    private function reusePublishedObservation(Game $game, array $current): ?array
    {
        $query = app(CanonicalSportPredictionQuery::class)->queryForSport('nfl', ['game_id' => $game->id]);
        if ($query->getModel()->getConnection() !== $game->getConnection()) {
            return null;
        }
        $prediction = $query->whereHas('calculationRun.inputSnapshot', fn ($query) => $query
            ->whereRaw('LENGTH(inputs) <= ?', [2097152]))
            ->withOnly(['markets', 'calculationRun.inputSnapshot', 'calculationRun.release', 'sportEvent.nflGame'])
            ->first();
        if ($prediction === null) {
            return null;
        }
        $input = $prediction->calculationRun?->inputSnapshot;
        $raw = $input?->getRawOriginal('inputs');
        if (! is_string($raw)) {
            return null;
        }
        JsonAllocationBudget::inspect($raw, 2097152, 50000, 24);
        $admitted = app(CanonicalShadowInputs::class)->fromPrediction($prediction);
        if ($admitted === null || $admitted->game_id !== (int) $game->id
            || $prediction->calculationRun?->release?->invalidated_at !== null
            || $prediction->calculationRun?->release?->invalidated_at_utc !== null) {
            return null;
        }
        $previous = data_get($input->inlineInputs(), 'recommendation_context.training_capture');
        if (! is_array($previous) || ($previous['status'] ?? null) !== 'captured'
            || ! is_string($previous['observed_at_utc'] ?? null) || ! is_string($previous['content_hash'] ?? null)
            || data_get($input->source_timestamps, 'tabular_training_capture') !== $previous['observed_at_utc']) {
            return null;
        }
        MlbTabularJsonBudget::encode($previous, 131072, 20000, 16);
        $oldTime = CarbonImmutable::parse($previous['observed_at_utc']);
        if ($oldTime->gt($input->captured_at) || $oldTime->gt($prediction->generated_at)
            || $oldTime->gt(CarbonImmutable::parse($current['observed_at_utc']))
            || $oldTime->gte(CarbonImmutable::parse($current['game_start_at_utc']))) {
            return null;
        }
        $oldHash = $previous['content_hash'];
        $oldPayload = $previous;
        unset($oldPayload['content_hash']);
        if (! hash_equals($oldHash, $this->hashes->hash($oldPayload))) {
            return null;
        }
        $newPayload = $current;
        unset($oldPayload['observed_at_utc'], $newPayload['observed_at_utc'], $newPayload['content_hash']);

        return hash_equals($this->hashes->hash($oldPayload), $this->hashes->hash($newPayload)) ? $previous : null;
    }

    /** Pure context projection; source authority remains with the final coordinator. */
    public static function gameContext(Game $game): array
    {
        return ['game_id' => (int) $game->id, 'home_team_id' => (int) $game->home_team_id,
            'away_team_id' => (int) $game->away_team_id, 'season' => (int) $game->season,
            'season_type' => (string) $game->season_type, 'week' => (int) $game->week,
            'game_date' => substr((string) ($game->getAttributes()['game_date'] ?? null), 0, 10),
            'game_time' => ($game->getAttributes()['game_time'] ?? null), 'status' => (string) $game->status,
            'neutral_site' => (bool) $game->neutral_site];
    }

    private function unavailable(string $reason): array
    {
        return ['version' => self::VERSION, 'status' => 'unavailable', 'reason' => $reason];
    }
}
