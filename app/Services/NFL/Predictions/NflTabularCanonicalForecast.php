<?php

namespace App\Services\NFL\Predictions;

use App\Application\Predictions\Data\CalculationReleaseData;
use App\Application\Predictions\Data\EventInputSnapshotData;
use App\Application\Predictions\Data\PredictionMarketOutput;
use App\Application\Predictions\Data\PredictionOutput;
use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Services\Predictions\CanonicalPayloadHasher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/** Pure frozen projection only. The preparing/publishing coordinators own approval and source authority. */
final class NflTabularCanonicalForecast
{
    public const SOURCE = 'frozen_nfl_tabular_v1';

    public const VERSION = 'nfl-canonical-tabular-v1';

    public const SEMANTIC_VERSION = '1.4.0';

    public const CALCULATOR = 'nfl-pregame-tabular';

    public function calculate(EventInputSnapshotData $snapshot, CalculationReleaseData $release): PredictionOutput
    {
        $hashes = new CanonicalPayloadHasher;
        $binding = data_get($release->configuration, 'forecast.tabular');
        $frozen = data_get($snapshot->inputs, 'tabular_forecast');
        if ($release->sport !== 'nfl' || $release->phase !== 'pregame' || $release->releaseType !== 'hybrid'
            || ! NflTabularReleaseDefinition::supportsSemanticVersion($release->semanticVersion) || $release->calculatorName !== self::CALCULATOR
            || $snapshot->schemaVersion !== NflCalculationReleaseDefinition::INPUT_SCHEMA_VERSION
            || $release->inputSchemaVersion !== $snapshot->schemaVersion
            || data_get($release->configuration, 'forecast.source') !== self::SOURCE
            || $release->configurationHash !== $hashes->hash($release->configuration)
            || ! is_array($binding) || ! is_array($frozen) || ($frozen['version'] ?? null) !== self::VERSION
            || ($frozen['binding_sha256'] ?? null) !== $hashes->hash($binding)) {
            $this->refuse('release and frozen inference binding');
        }
        $this->assertBinding($binding);
        $capture = $frozen['capture'] ?? null;
        $inference = $frozen['inference'] ?? null;
        if (! is_array($capture) || ! is_array($inference)) {
            $this->refuse('capture and inference inventory');
        }
        $captureContent = $capture;
        unset($captureContent['content_hash']);
        $gameId = data_get($snapshot->inputs, 'event.game_id');
        $season = data_get($snapshot->inputs, 'event.season');
        if (! is_int($gameId) || $gameId < 1 || ! is_int($season) || $season < 1900 || $season > 2200
            || ! in_array(data_get($snapshot->inputs, 'event.season_type'), ['2', 'regular'], true)
            || ($capture['content_hash'] ?? null) !== $hashes->hash($captureContent)
            || ($capture['version'] ?? null) !== 'nfl-tabular-input-capture-v1' || ($capture['status'] ?? null) !== 'captured'
            || ($capture['profile'] ?? null) !== 'full-historical'
            || ($capture['feature_version'] ?? null) !== $binding['feature_version']
            || ($capture['schema_sha256'] ?? null) !== $binding['schema_file_sha256']
            || ($capture['source_hash'] ?? null) !== $binding['package_source_sha256']
            || data_get($capture, 'canonical_market_binding.version') !== 'nfl-canonical-market-binding-v1'
            || ! $this->isHash(data_get($capture, 'canonical_market_binding.payload_sha256'))
            || data_get($capture, 'canonical_market_binding.payload_sha256') !== data_get($snapshot->inputs, 'pregame_market.model_input_payload_hash')
            || data_get($capture, 'canonical_market_binding.payload_sha256') !== data_get($snapshot->inputs, 'recommendation_context.market_input_payload_hash')
            || data_get($capture, 'game_context.game_id') !== data_get($snapshot->inputs, 'event.game_id')
            || ($inference['artifact_id'] ?? null) !== $binding['artifact_id']
            || ($inference['model_run_id'] ?? null) !== $binding['python_model_run_id']
            || ($inference['dataset_hash'] ?? null) !== $binding['dataset_sha256']
            || ! $this->isHash($inference['feature_hash'] ?? null)) {
            $this->refuse('capture or inference identity');
        }
        foreach (['home', 'away'] as $side) {
            $id = data_get($snapshot->inputs, $side.'.team_id');
            if (! is_int($id) || $id < 1 || data_get($capture, 'game_context.'.$side.'_team_id') !== $id) {
                $this->refuse('captured team identity');
            }
        }
        foreach (['season', 'season_type'] as $field) {
            if (data_get($capture, 'game_context.'.$field) !== data_get($snapshot->inputs, 'event.'.$field)) {
                $this->refuse('captured season identity');
            }
        }
        $features = $capture['features'] ?? null;
        if (! is_array($features) || array_is_list($features) || count($features) > 1024) {
            $this->refuse('bounded captured features');
        }
        foreach ($features as $name => $value) {
            if (! is_string($name) || preg_match('/\Afeature_[A-Za-z0-9_]{1,180}\z/D', $name) !== 1
                || ($value !== null && ! is_int($value) && ! is_float($value)) || (is_float($value) && ! is_finite($value))) {
                $this->refuse('captured numeric feature');
            }
        }
        $observed = $this->instant($capture['observed_at_utc'] ?? null);
        $inferred = $this->instant($frozen['inferred_at_utc'] ?? null);
        $kickoff = $this->instant($capture['game_start_at_utc'] ?? null);
        if ($snapshot->pregameSafetyStatus !== 'verified' || $snapshot->cutoffAt === null
            || $snapshot->latestSourceAvailableAt === null || $observed->gt($inferred)
            || $inferred->gt($snapshot->capturedAt) || $snapshot->capturedAt->gt($snapshot->cutoffAt)
            || ! $snapshot->cutoffAt->eq($kickoff) || $snapshot->capturedAt->gte($kickoff)
            || $observed->gt($snapshot->latestSourceAvailableAt) || $snapshot->latestSourceAvailableAt->gt($snapshot->capturedAt)) {
            $this->refuse('pregame chronology');
        }
        // Preserve the existing full-model interpretation for every unselected market.
        $configuration = $release->configuration;
        $configuration['forecast'] = ['source' => NflFullModelReleaseDefinition::FORECAST_SOURCE];
        $baseline = (new NflCalculator)->calculate($snapshot, new CalculationReleaseData(
            $release->publicId, $release->sport, $release->phase, $release->calculatorName, $release->releaseType,
            $release->semanticVersion, $release->codeRevision, $hashes->hash($configuration), $release->inputSchemaVersion,
            $configuration, $release->metadata,
        ));
        $selected = $binding['markets'];
        $probability = $this->number($inference['home_win_probability'] ?? null);
        $margin = $this->number($inference['expected_home_margin'] ?? null);
        if ($probability < 0 || $probability > 1) {
            $this->refuse('winner probability');
        }
        if (in_array('spread', $selected, true) && abs($margin) > $baseline->diagnostics['projected_total']) {
            $this->refuse('home margin compatible with retained total');
        }
        $markets = [];
        $provenance = [];
        foreach ($baseline->markets as $market) {
            $key = $market->marketType === 'moneyline' ? 'win_probability' : $market->marketType;
            if (in_array($key, $selected, true)) {
                $markets[] = $key === 'win_probability'
                    ? new PredictionMarketOutput('moneyline', $market->selection, probability: $market->selection === 'home' ? $probability : 1 - $probability)
                    : new PredictionMarketOutput('spread', 'home', projectedLine: -$margin);
                $provenance[$market->marketType] = ['source' => self::SOURCE, 'artifact_id' => $binding['artifact_id'],
                    'artifact_sha256' => $binding['artifact_sha256'], 'python_model_run_id' => $binding['python_model_run_id']];
            } else {
                $markets[] = $market;
                $provenance[$market->marketType] = ['source' => NflFullModelReleaseDefinition::FORECAST_SOURCE,
                    'model_version' => $baseline->metadata['forecast_model_version'], 'release_public_id' => $binding['baseline_release_public_id']];
            }
        }

        return new PredictionOutput($markets, [
            ...$baseline->metadata, 'forecast_source' => self::SOURCE, 'forecast_model_version' => $binding['model_version'],
            'home_margin' => in_array('spread', $selected, true) ? $margin : $baseline->metadata['home_margin'],
            'market_provenance' => $provenance, 'tabular_binding_sha256' => $hashes->hash($binding),
            'tabular_capture_sha256' => $capture['content_hash'], 'tabular_python_feature_sha256' => $inference['feature_hash'],
            'selected_tabular_markets' => $selected,
        ], [...$baseline->diagnostics, 'frozen_model_outputs_preserved' => false,
            'frozen_tabular_outputs_preserved' => true,
            'baseline_markets_preserved' => array_values(array_diff(['win_probability', 'spread', 'total'], $selected))], $snapshot->capturedAt);
    }

    public function assertBinding(array $binding): void
    {
        $markets = $binding['markets'] ?? null;
        if (! is_array($markets) || ! array_is_list($markets) || $markets === [] || count($markets) > 2
            || array_filter($markets, fn ($market) => ! in_array($market, ['win_probability', 'spread'], true)) !== []
            || count(array_unique($markets)) !== count($markets)
            || ! is_string($binding['model_version'] ?? null) || trim($binding['model_version']) === '' || strlen($binding['model_version']) > 128
            || ($binding['version'] ?? null) !== self::VERSION || ($binding['feature_version'] ?? null) !== 'nfl-pregame-ml-v3') {
            $this->refuse('selected markets or feature version');
        }
        foreach (['artifact_id', 'training_run_id', 'python_model_run_id'] as $field) {
            if (! is_string($binding[$field] ?? null) || ! Str::isUuid($binding[$field])) {
                $this->refuse('artifact or training UUID');
            }
        }
        // schema_file_sha256 identifies the compiled YAML consumed by current capture;
        // artifact_schema_sha256 separately identifies the archived JSON schema.
        foreach (['artifact_sha256', 'dataset_sha256', 'schema_hash', 'schema_file_sha256', 'artifact_schema_sha256', 'ordered_feature_hash', 'package_source_sha256', 'producer_sha256', 'training_config_sha256', 'evaluation_report_sha256'] as $field) {
            if (! $this->isHash($binding[$field] ?? null)) {
                $this->refuse('immutable content hash');
            }
        }
        foreach (['feature_schema_public_id', 'dataset_manifest_public_id', 'baseline_release_public_id'] as $field) {
            if (! is_string($binding[$field] ?? null) || preg_match('/\A[0-7][0-9a-hjkmnp-tv-z]{25}\z/iD', $binding[$field]) !== 1) {
                $this->refuse('canonical lineage identity');
            }
        }
    }

    private function instant(mixed $value): CarbonImmutable
    {
        if (! is_string($value) || preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z\z/D', $value) !== 1) {
            $this->refuse('explicit UTC chronology');
        }
        $instant = CarbonImmutable::parse($value, 'UTC');
        if ($instant->format('Y-m-d\TH:i:s.u\Z') !== $value) {
            $this->refuse('valid UTC chronology');
        }

        return $instant;
    }

    private function number(mixed $value): float
    {
        if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value)) {
            $this->refuse('finite numeric projection');
        }

        return (float) $value;
    }

    private function isHash(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/D', $value) === 1;
    }

    private function refuse(string $reason): never
    {
        throw new PredictionLifecycleException('NFL canonical tabular forecast requires matching '.$reason.'.');
    }
}
