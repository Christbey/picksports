<?php

namespace App\Services\NFL;

use App\Actions\NFL\GeneratePredictionFromHistoricalElo;
use App\Models\NFL\Game;
use App\Services\ML\RemoteTrainingPreparation;
use App\Services\MLB\MlbTabularJsonBudget;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Predictions\SnapshotProvenanceResolver;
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
        $kickoff = app(SnapshotProvenanceResolver::class)->gameStartAt($game);
        if (! $game->exists || $game->status !== 'STATUS_SCHEDULED' || ! in_array((string) $game->season_type, ['2', 'regular'], true)
            || $kickoff === null || now()->gte($kickoff)) {
            return $this->unavailable('game_not_eligible');
        }
        $context = $this->gameContext($game);
        $prepared = clone $game;
        foreach ($game->getRelations() as $name => $relation) {
            if ($relation instanceof Model) {
                $prepared->setRelation($name, clone $relation);
            }
        }
        try {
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
            if ($captured->gte($kickoff) || $context !== $this->gameContext($prepared)
                || $context !== $this->gameContext($game)) {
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
                'public_forecast_changed' => false];
            // Pure allocation admission only; this helper grants no MLB or NFL source authority.
            MlbTabularJsonBudget::encode($payload, 131072, 20000, 16);
            $payload['content_hash'] = $this->hashes->hash($payload);
            // Source hashing and payload admission can take time; publication must still precede kickoff.
            if (now()->gte($kickoff) || $context !== $this->gameContext($prepared)
                || $context !== $this->gameContext($game)) {
                return $this->unavailable('capture_context_changed');
            }

            return $payload;
        } catch (Throwable) {
            // Optional evidence refusal must not replace or block the independently calculated public forecast.
            return $this->unavailable('feature_capture_refused');
        }
    }

    private function gameContext(Game $game): array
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
