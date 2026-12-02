<?php

namespace App\Services\NFL\Predictions;

use App\Models\BetDecision;
use App\Models\GameOddsSnapshot;
use App\Models\MarketQuote;
use App\Models\ModelArtifact;
use App\Models\ModelRun;
use App\Models\NFL\Game;
use App\Models\PredictionFeatureSnapshot;
use App\Models\ShadowModelOutput;
use App\Services\Infrastructure\OwnedMlRuntimeRelease;
use App\Services\ML\ModelArtifactRegistry;
use App\Services\NFL\NflPredictionProfileConfigurator;
use App\Services\NFL\NflTabularFeatureSchema;
use App\Services\NFL\NflTabularInputCapture;
use App\Services\NFL\NflTabularModelBundle;
use App\Services\NFL\NflTabularModelInferenceService;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Predictions\ModelRunRecorder;
use App\Services\Predictions\PredictionFeatureSnapshotRecorder;
use App\Services\Predictions\PredictionPersistenceChecks;
use App\Support\Json\JsonAllocationBudget;
use App\Support\Sports\LegacyTimestampCarrier;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Private Game-owned observed cohort. No publication, provider calls, selection or promotion. */
final class NflPrivateShadowCollector
{
    public const VERSION = 'nfl-private-canonical-shadow-v1';

    public function collect(int $gameId): array
    {
        if (! config('nfl_ml.private_shadow.enabled', false)) {
            return ['status' => 'disabled'];
        }
        $artifactId = config('nfl_ml.private_shadow.artifact_id');
        $command = config('nfl_ml.process.command');
        $producer = self::producerHash();
        if (! is_string($artifactId) || ! Str::isUuid($artifactId) || ! is_array($command)
            || array_values($command) !== $command || count($command) !== 3 || $command[1] !== '-m' || $command[2] !== 'picksports_nfl_ml'
            || config('nfl_ml.private_shadow.producer_sha256') !== $producer
            || app(OwnedMlRuntimeRelease::class)->admission($command[0] ?? '') === null) {
            throw new RuntimeException('Private NFL collection requires an explicit artifact pin and admitted owned runtime.');
        }
        $capacity = new NflShadowCapacity;
        if (! $capacity->claim()) {
            return ['status' => 'busy'];
        }
        try {
            $retained = $this->retained($gameId, $artifactId);
            if ($retained !== null) {
                return $retained;
            }
            $checks = new PredictionPersistenceChecks(DB::connection());
            $source = app(NflShadowBaselineSource::class);
            $baseline = $source->capture($gameId, $capacity);
            $game = $this->row(new Game, $gameId, $checks);
            $artifact = $this->row(new ModelArtifact, $artifactId, $checks);
            $training = $this->row(new ModelRun, $artifact->training_run_id, $checks);
            $this->admitArtifact($artifact, $training);
            $identity = $this->hash([$artifact->getRawOriginal(), $training->getRawOriginal()]);
            $artifact->setRelation('trainingRun', $training);
            $capture = app(NflTabularInputCapture::class)->captureForShadow($game);
            if (($capture['status'] ?? null) !== 'captured' || ($capture['game_context'] ?? null) !== $baseline['game_context']) {
                throw new RuntimeException('Private NFL fresh feature capture refused.');
            }
            $content = $capture;
            unset($content['content_hash']);
            if (($capture['content_hash'] ?? null) !== $this->hash($content)) {
                throw new RuntimeException('Private NFL feature frame integrity refused.');
            }
            $bundle = app(ModelArtifactRegistry::class)->materializeArtifact($artifact, persistCachePath: false, maximumBytes: 205598720);
            $directory = app(NflTabularModelBundle::class)->extractAndVerify($artifact, $bundle);
            $manifestPath = $directory.'/manifest.json';
            if (! is_file($manifestPath) || is_link($manifestPath) || filesize($manifestPath) > 65536) {
                throw new RuntimeException('Private NFL verified manifest exceeds its contract.');
            }
            $manifestBytes = file_get_contents($manifestPath);
            JsonAllocationBudget::inspect($manifestBytes, 65536, 10000, 24);
            $manifest = json_decode($manifestBytes, true, 24, JSON_THROW_ON_ERROR);
            if (($manifest['artifact_id'] ?? null) !== $artifactId || ($manifest['dataset_hash'] ?? null) !== $artifact->dataset_hash
                || ($manifest['model_run_id'] ?? null) !== data_get($training->metadata, 'python_model_run_id')
                || ($manifest['source_hash'] ?? null) !== $capture['source_hash']
                || ($manifest['feature_schema_version'] ?? null) !== $capture['feature_version']
                || $artifact->feature_version !== $capture['feature_version']) {
                throw new RuntimeException('Private NFL features do not match the trained package and schema.');
            }
            $schemaPath = (string) config('nfl_ml.weekly_training.schema_path');
            $returnedSchema = $directory.'/feature_schema.json';
            app(NflTabularFeatureSchema::class)->assertMatches($schemaPath,
                ['bytes' => filesize($schemaPath), 'sha256' => $capture['schema_sha256']], $returnedSchema,
                ['bytes' => filesize($returnedSchema), 'sha256' => hash_file('sha256', $returnedSchema)], $capture['feature_version']);
            $prepared = app(NflPredictionProfileConfigurator::class)->withProfile('full-historical',
                fn (): array => app(ModelRunRecorder::class)->preparePredictionContext('nfl'));
            if ($prepared['config_hash'] !== $capture['profile_configuration_hash']) {
                throw new RuntimeException('Private NFL training-profile configuration changed during capture.');
            }
            if ($capture['game_start_at_utc'] !== $baseline['game_start_at_utc'] || now()->gte(CarbonImmutable::parse($baseline['game_start_at_utc']))) {
                throw new RuntimeException('Private NFL capture kickoff changed or has arrived before inference.');
            }
            $output = app(NflTabularModelInferenceService::class)->predict($artifact, $capture['features'], $capacity);
            $capacity->assertExecutionAllowed();

            return $checks->transaction(function (int $depth) use ($checks, $source, $baseline, $capacity, $gameId, $artifactId, $identity, $capture, $prepared, $output, $producer): array {
                $current = $source->lockAndWatch($baseline, $capacity, $checks, $depth);
                if ($this->retained($gameId, $artifactId) !== null) {
                    throw new RuntimeException('Private NFL cohort appeared during preparation; do not renew it.');
                }
                $game = $this->row(new Game, $gameId, $checks, true);
                $artifact = $this->row(new ModelArtifact, $artifactId, $checks);
                $training = $this->row(new ModelRun, $artifact->training_run_id, $checks, true);
                $artifact = $this->row(new ModelArtifact, $artifactId, $checks, true);
                $this->admitArtifact($artifact, $training);
                if ($identity !== $this->hash([$artifact->getRawOriginal(), $training->getRawOriginal()])) {
                    throw new RuntimeException('Private NFL artifact or training identity changed during inference.');
                }
                $leaves = $checks->context();
                foreach ([$training, $artifact] as $row) {
                    $leaves->watch($leaves->planExisting($row), $row, $depth);
                }
                $challenger = ['win_probability' => $output['home_win_probability'], 'predicted_spread' => $output['expected_home_margin'],
                    'uncertainty' => $output['uncertainty'], 'home_cover_probability' => $output['home_cover_probability']];
                $rawFeatures = [];
                foreach ($capture['features'] as $name => $value) {
                    $rawFeatures[substr($name, strlen('feature_'))] = $value;
                }
                $shadow = ['artifact_id' => $artifactId, 'artifact_hash' => $artifact->artifact_hash,
                    'training_run_id' => $training->id, 'config_hash' => $training->config_hash,
                    'model_run_id' => $output['model_run_id'], 'dataset_hash' => $output['dataset_hash'], 'feature_hash' => $output['feature_hash'],
                    'profile' => 'python-tabular', 'baseline_outputs' => array_intersect_key($current['baseline_outputs'], array_flip(['win_probability', 'predicted_spread'])),
                    'challenger_outputs' => $challenger, 'market_promotion' => ['win_probability' => false, 'spread' => false],
                    'public_output_changed' => false, 'reason' => self::VERSION];
                $quoteChecks = $checks->context();
                $decisions = [];
                $decisionStatus = [];
                foreach (['win_probability', 'spread'] as $market) {
                    $pair = $this->pairedQuotes($current, $market, $quoteChecks, $depth);
                    $selection = $pair === null ? null : app(NflShadowDecisionPolicy::class)->project($market, $output, $pair);
                    $decisionStatus[$market] = $pair === null ? 'fresh_paired_quote_missing' : ($selection === null ? 'projection_tie' : 'recorded_private_direction');
                    if ($selection !== null) {
                        $decisions[$market] = ['selection' => $selection, 'pair' => $pair];
                    }
                }
                $generated = CarbonImmutable::now();
                $snapshot = app(NflPredictionProfileConfigurator::class)->withProfile('full-historical', function () use ($game, $capture, $prepared, $rawFeatures, $shadow, $current, $generated, $checks, $producer, $decisionStatus): PredictionFeatureSnapshot {
                    return app(PredictionFeatureSnapshotRecorder::class)->record($game, $game, 'nfl', [], [
                        'model_version' => $capture['model_version'], 'feature_version' => $capture['feature_version'], 'blend_version' => self::VERSION,
                        'run_type' => 'private_shadow_observation', 'historical_profile' => 'full-historical',
                        'features' => $rawFeatures, 'outputs' => $capture['profile_outputs'], 'market_context' => [],
                        'generated_at' => $generated, 'features_available_at' => CarbonImmutable::parse($capture['observed_at_utc']),
                        'source_timestamps' => ['tabular_training_capture' => $capture['observed_at_utc']],
                        'model_metadata' => ['private_nfl_shadow' => ['version' => self::VERSION, 'artifact_id' => $shadow['artifact_id'],
                            'canonical_source' => $current, 'decision_status' => $decisionStatus, 'capture_content_hash' => $capture['content_hash'], 'capture_source_hash' => $capture['source_hash'],
                            'producer_sha256' => $producer, 'observed_at_utc' => $capture['observed_at_utc'], 'generated_at_utc' => $generated->utc()->format('Y-m-d\TH:i:s.u\Z')],
                            'shadow_inference' => $shadow, 'qb_form' => $capture['qb_form_context']],
                    ], preparedRunContext: $prepared, checks: $checks->context());
                });
                $outputs = ShadowModelOutput::query()->useWritePdo()->where('prediction_feature_snapshot_id', $snapshot->id)
                    ->where('model_artifact_id', $artifactId)->orderBy('market_type')->limit(3)->get(['id', 'market_type', 'inference_run_id']);
                if ($outputs->pluck('market_type')->all() !== ['spread', 'win_probability']) {
                    throw new RuntimeException('Private NFL cohort did not persist exactly its two eligible markets.');
                }
                if (! $snapshot->pregame_safe || $snapshot->availability_status !== 'observed_pregame') {
                    throw new RuntimeException('Private NFL cohort did not retain genuine pregame availability.');
                }
                $decisionChecks = $checks->context();
                foreach ($outputs as $shadowOutput) {
                    if (isset($decisions[$shadowOutput->market_type])) {
                        $this->recordDecision($snapshot, $shadowOutput, $artifact, $decisions[$shadowOutput->market_type], $generated, $output,
                            $decisionChecks, $depth);
                    }
                }
                $source->lockAndWatch($baseline, $capacity, $checks, $depth);
                if (self::producerHash() !== $producer || config('nfl_ml.private_shadow.artifact_id') !== $artifactId || config('nfl_ml.private_shadow.producer_sha256') !== $producer || ! config('nfl_ml.private_shadow.enabled')) {
                    throw new RuntimeException('Private NFL collector configuration or producer changed during persistence.');
                }
                $capacity->assertHeld(true);

                return ['status' => 'recorded', 'snapshot_id' => $snapshot->id, 'output_ids' => $outputs->pluck('id')->all(), 'decisions' => count($decisions), 'decision_status' => $decisionStatus];
            });
        } finally {
            $capacity->release();
        }
    }

    /** Frozen public quote evidence is admitted against its bounded persisted parent and rows, never refreshed. */
    private function pairedQuotes(array $baseline, string $market, PredictionPersistenceChecks $checks, int $depth): ?array
    {
        $key = $market === 'win_probability' ? 'h2h' : 'spreads';
        $frozen = $baseline['market_context'];
        $snapshotId = $frozen['game_odds_snapshot_id'] ?? null;
        if (! is_int($snapshotId) || ($frozen['available'] ?? false) !== true) {
            return null;
        }
        $parent = $this->row(new GameOddsSnapshot, $snapshotId, $checks, true);
        $start = CarbonImmutable::parse($baseline['game_start_at_utc']);
        if ($parent->sport !== 'nfl' || $parent->game_table !== 'nfl_games' || (int) $parent->game_id !== $baseline['game_id']
            || $parent->commence_time === null || ! $parent->commence_time->eq($start)
            || $parent->payload_hash !== ($frozen['payload_hash'] ?? null)
            || $this->hash((array) $parent->odds_data) !== ($frozen['model_input_payload_hash'] ?? null)) {
            throw new RuntimeException('Private NFL frozen quote parent integrity refused.');
        }
        $groups = [];
        foreach ((array) ($frozen['quotes'] ?? []) as $quote) {
            if (is_array($quote) && ($quote['market_key'] ?? null) === $key && in_array($quote['side'] ?? null, ['home', 'away'], true)) {
                $groups[$quote['bookmaker_key'] ?? ''][$quote['side']] = $quote;
            }
        }
        ksort($groups);
        foreach ($groups as $group) {
            if (! isset($group['home'], $group['away'])) {
                continue;
            }
            $ids = [$group['home']['market_quote_id'] ?? null, $group['away']['market_quote_id'] ?? null];
            if (count(array_filter($ids, fn ($id): bool => is_int($id) && $id > 0)) !== 2 || $ids[0] === $ids[1]) {
                throw new RuntimeException('Private NFL paired quote identity refused.');
            }
            sort($ids);
            $rows = [];
            foreach ($ids as $id) {
                $rows[$id] = $this->row(new MarketQuote, $id, $checks, true);
            }
            $fresh = true;
            foreach (['home', 'away'] as $side) {
                $expected = $group[$side];
                $row = $rows[$expected['market_quote_id']];
                $observed = data_get($row->metadata, 'provider_observed_at') ?? $row->captured_at?->toIso8601String();
                if (! is_string($observed) || trim($observed) === '') {
                    throw new RuntimeException('Private NFL quote observation clock refused.');
                }
                $observed = CarbonImmutable::parse($observed);
                $now = CarbonImmutable::now();
                if ($row->sport !== 'nfl' || $row->game_table !== 'nfl_games' || (int) $row->game_id !== $baseline['game_id']
                    || (int) $row->game_odds_snapshot_id !== $snapshotId || $row->market_key !== $key || $row->side !== $side
                    || $row->quote_hash !== ($expected['quote_hash'] ?? null) || $row->bookmaker_key !== ($expected['bookmaker_key'] ?? null)
                    || ! is_numeric($row->price) || (float) $row->price !== (float) (int) $row->price || (int) $row->price !== ($expected['price'] ?? null)
                    || (($row->line === null) !== (($expected['line'] ?? null) === null))
                    || ($row->line !== null && ((! is_int($expected['line']) && ! is_float($expected['line'])) || (float) $row->line !== (float) $expected['line']))
                    || ! $row->is_pregame || $row->commence_time === null || ! $row->commence_time->eq($start)
                    || $row->captured_at === null || $parent->captured_at === null || ! $row->captured_at->eq($parent->captured_at)
                    || ! $row->captured_at->lt($start) || $row->captured_at->gt($now) || $row->created_at?->gt($now)
                    || $observed->gt($row->captured_at) || ! $observed->eq(CarbonImmutable::parse($expected['freshness_observed_at'] ?? 'invalid'))) {
                    throw new RuntimeException('Private NFL frozen quote row integrity refused.');
                }
                if ($observed->lt($now->subMinutes(min(2160, max(1, (int) config('nfl_research.market_freshness_minutes', 2160)))))) {
                    $fresh = false;
                }
            }
            if (! $fresh) {
                continue;
            }
            $checks->watch($checks->planExisting($parent), $parent, $depth);
            foreach ($rows as $row) {
                $checks->watch($checks->planExisting($row), $row, $depth);
            }

            return $group;
        }

        return null;
    }

    private function recordDecision(PredictionFeatureSnapshot $snapshot, ShadowModelOutput $shadow, ModelArtifact $artifact, array $decision,
        CarbonImmutable $at, array $output, PredictionPersistenceChecks $checks, int $depth): void
    {
        $selection = $decision['selection'];
        $selectedQuote = $decision['pair'][$selection['side']];
        $carrier = LegacyTimestampCarrier::forInstant($at);
        if ($carrier === null || ! $at->lt($snapshot->game_start_at)) {
            throw new RuntimeException('Private NFL decision must precede the observed kickoff.');
        }
        $attributes = [...$selection, 'decision_run_id' => (string) Str::uuid(), 'model_run_id' => $shadow->inference_run_id,
            'model_artifact_id' => $artifact->id, 'shadow_model_output_id' => $shadow->id,
            'prediction_feature_snapshot_id' => $snapshot->id, 'game_odds_snapshot_id' => $snapshot->model_metadata['private_nfl_shadow']['canonical_source']['market_context']['game_odds_snapshot_id'],
            'source_table' => 'shadow_model_outputs', 'source_id' => $shadow->id,
            'sport' => 'nfl', 'game_table' => 'nfl_games', 'game_id' => $snapshot->game_id,
            'prediction_table' => 'nfl_games', 'prediction_id' => $snapshot->game_id,
            'market_probability' => $selectedQuote['implied_probability'] ?? null, 'no_vig_probability' => $selectedQuote['no_vig_probability'] ?? null,
            'pregame_safe' => true, 'decided_at' => $carrier, 'game_start_at' => $snapshot->game_start_at,
            'decision_hash' => hash('sha256', implode('|', [self::VERSION, $artifact->id, $snapshot->game_id, $shadow->market_type])),
            'feature_snapshot' => ['snapshot_run_id' => $snapshot->snapshot_run_id, 'feature_hash' => $snapshot->feature_hash,
                'model_input_hash' => $output['feature_hash']],
            'market_snapshot' => ['paired_quotes' => $decision['pair']],
            'explanation' => [...$selection['explanation'], 'authority' => self::VERSION, 'source_admission_required' => false,
                'decided_at_utc' => $at->utc()->format('Y-m-d\TH:i:s.u\Z'), 'model_uncertainty' => $output['uncertainty'],
                'maximum_model_uncertainty' => is_numeric(config('nfl_ml.shadow.max_uncertainty')) ? (float) config('nfl_ml.shadow.max_uncertainty') : null,
                'uncertainty_gate_enabled' => is_numeric(config('nfl_ml.shadow.max_uncertainty'))]];
        $plan = $checks->plan(new BetDecision, $attributes);
        $row = BetDecision::query()->create($attributes);
        $checks->watch($plan, $row, $depth);
    }

    /** Reviewed producer pin is operational configuration, not a claim of historical availability. */
    public static function producerHash(): string
    {
        $files = ['app/Actions/NFL/GeneratePredictionFromHistoricalElo.php', 'app/Services/NFL/NflMlFeatureVectorBuilder.php',
            'app/Services/NFL/NflPredictionProfileConfigurator.php'];
        $hashes = [];
        foreach ($files as $file) {
            $path = base_path($file);
            if (! is_file($path) || is_link($path)) {
                throw new RuntimeException('Private NFL feature producer cannot be admitted.');
            }
            $hashes[$file] = hash_file('sha256', $path);
        }

        return app(CanonicalPayloadHasher::class)->hash($hashes);
    }

    private function retained(int $gameId, string $artifactId): ?array
    {
        $ids = PredictionFeatureSnapshot::query()->useWritePdo()->where('sport', 'nfl')->where('game_id', $gameId)
            ->where('prediction_table', 'nfl_games')->where('blend_version', self::VERSION)
            ->whereHas('shadowOutputs', fn ($q) => $q->where('model_artifact_id', $artifactId)->where('explanation->reason', self::VERSION))->orderBy('id')->limit(2)->pluck('id');
        if ($ids->isEmpty()) {
            return null;
        }
        if ($ids->count() !== 1) {
            throw new RuntimeException('Private NFL retained cohort identity is ambiguous.');
        }
        $outputs = ShadowModelOutput::query()->useWritePdo()->where('prediction_feature_snapshot_id', $ids[0])
            ->where('model_artifact_id', $artifactId)->orderBy('market_type')->limit(3)->get(['id', 'market_type', 'inference_run_id']);
        if ($outputs->pluck('market_type')->all() !== ['spread', 'win_probability']) {
            throw new RuntimeException('Private NFL retained cohort is incomplete; no automatic rewrite.');
        }

        $snapshot = PredictionFeatureSnapshot::query()->without('metadataPayload')->useWritePdo()->whereKey($ids[0])
            ->whereRaw('LENGTH(model_metadata) <= ?', [2097152])->first(['id', 'model_metadata', 'pregame_safe', 'availability_status']);
        if ($snapshot === null || ! $snapshot->pregame_safe || $snapshot->availability_status !== 'observed_pregame') {
            throw new RuntimeException('Private NFL retained observation availability is incomplete.');
        }
        JsonAllocationBudget::inspect($snapshot->getRawOriginal('model_metadata'), 2097152, 50000, 24);
        $marker = data_get($snapshot->model_metadata, 'private_nfl_shadow');
        if (! is_array($marker) || ($marker['version'] ?? null) !== self::VERSION || ($marker['artifact_id'] ?? null) !== $artifactId) {
            throw new RuntimeException('Private NFL retained cohort provenance is incomplete.');
        }
        $expected = [];
        foreach (['spread' => 'spread', 'win_probability' => 'moneyline'] as $market => $type) {
            $status = data_get($marker, 'decision_status.'.$market);
            if (! in_array($status, ['recorded_private_direction', 'projection_tie', 'fresh_paired_quote_missing'], true)) {
                throw new RuntimeException('Private NFL retained decision provenance is incomplete.');
            }
            if ($status === 'recorded_private_direction') {
                $expected[] = $type;
            }
        }
        sort($expected);
        $decisions = BetDecision::query()->useWritePdo()->where('model_artifact_id', $artifactId)
            ->where('prediction_feature_snapshot_id', $ids[0])->where('explanation->authority', self::VERSION)
            ->where('is_bet', false)->where('is_public', false)->where('is_tracking_only', true)->where('pregame_safe', true)
            ->whereIn('shadow_model_output_id', $outputs->pluck('id'))->orderBy('market_type')->limit(3)->pluck('market_type')->all();
        if ($decisions !== $expected) {
            throw new RuntimeException('Private NFL retained decisions are incomplete; never rewrite their clock.');
        }

        return ['status' => 'retained', 'snapshot_id' => $ids[0], 'output_ids' => $outputs->pluck('id')->all()];
    }

    private function row(Model $model, mixed $id, PredictionPersistenceChecks $checks, bool $lock = false): Model
    {
        $checks->assertOwner($model->getConnection());
        $query = $model->newQuery()->useWritePdo()->whereKey($id)->select($checks->existingSelection($model));
        if ($lock) {
            $query->lockForUpdate();
        }
        $row = $query->first();
        if ($row === null) {
            throw new RuntimeException('Private NFL prepared source row is missing.');
        }
        $checks->assertHydrated($row);
        foreach (['metadata', 'odds_data', 'metrics', 'promotion_decision', 'promotion_criteria'] as $field) {
            $raw = $row->getRawOriginal($field);
            if (is_string($raw)) {
                JsonAllocationBudget::inspect($raw, 2097152, 50000, 24);
            }
        }

        return $row;
    }

    private function admitArtifact(ModelArtifact $artifact, ModelRun $training): void
    {
        if ($artifact->sport !== 'nfl' || $artifact->model_type !== 'nfl_tabular_bundle' || ! in_array($artifact->status, ['challenger', 'promotion_eligible'], true)
            || $artifact->promoted_at !== null || $training->sport !== 'nfl' || $training->status !== 'completed' || $artifact->training_run_id !== $training->id) {
            throw new RuntimeException('Private NFL collection requires an unchanged registered unpromoted candidate.');
        }
    }

    private function hash(array $value): string
    {
        return app(CanonicalPayloadHasher::class)->hash($value);
    }
}
