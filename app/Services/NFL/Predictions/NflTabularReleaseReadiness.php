<?php

namespace App\Services\NFL\Predictions;

use App\Models\CalculationRelease;
use App\Models\FeatureSchema;
use App\Models\ModelArtifact;
use App\Services\ML\LiveShadowEvidenceEvaluator;
use App\Services\ML\MlArtifactStorage;
use App\Services\ML\ModelPromotionEvaluator;
use App\Services\Predictions\CalculationReleaseWindow;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Predictions\PredictionPersistenceChecks;
use App\Support\Json\JsonAllocationBudget;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Read-only source/report/market assessment. A passing assessment never supplies approval authority. */
final class NflTabularReleaseReadiness
{
    public function __construct(private readonly NflTabularReleaseRegistrar $drafts, private readonly MlArtifactStorage $storage,
        private readonly ModelPromotionEvaluator $offline, private readonly LiveShadowEvidenceEvaluator $live, private readonly CanonicalPayloadHasher $hashes) {}

    public static function marked(CalculationRelease $release): bool
    {
        return data_get($release->configuration, 'forecast.source') === NflTabularCanonicalForecast::SOURCE
            || ($release->sport === 'nfl' && ($release->calculator_name === NflTabularCanonicalForecast::CALCULATOR
                || preg_match('/\Av?1\.4(?:\.|\z)/iD', $release->semantic_version) === 1));
    }

    public function assess(int $releaseId): array
    {
        $connection = DB::connection();
        if ($connection->transactionLevel() !== 0 || $connection->getPdo()->inTransaction()) {
            throw new RuntimeException('NFL tabular readiness requires standalone preparation before SQL locks.');
        }
        $checks = new PredictionPersistenceChecks($connection);
        $release = CalculationRelease::query()->useWritePdo()->whereKey($releaseId)
            ->select($checks->existingSelection(new CalculationRelease))
            ->whereRaw($this->length('configuration').' <= 1048576')->firstOrFail();
        $checks->assertHydrated($release);
        if (! self::marked($release) || $release->sport !== 'nfl' || $release->phase !== 'pregame'
            || $release->release_type !== 'hybrid' || $release->calculator_name !== NflTabularCanonicalForecast::CALCULATOR
            || data_get($release->configuration, 'forecast.source') !== NflTabularCanonicalForecast::SOURCE) {
            throw new RuntimeException('NFL tabular readiness requires the explicit matching hybrid definition.');
        }
        $binding = data_get($release->configuration, 'forecast.tabular');
        if (! is_array($binding)) {
            throw new RuntimeException('NFL tabular readiness binding is missing.');
        }
        (new NflTabularCanonicalForecast)->assertBinding($binding);
        $context = ['pdo' => $connection->getPdo(), 'configuration' => $connection->getConfig(), 'prefix' => $connection->getTablePrefix(),
            'default' => DB::getDefaultConnection(), 'promotion' => config('ml.promotion'), 'code' => config('app.code_version')];
        $before = $this->hashes->hash($release->getRawOriginal());
        $this->assertCurrentBaseline($binding['baseline_release_public_id']);
        $inspection = $this->drafts->inspectRegistered($releaseId);
        if ($inspection['existing_release_id'] !== $release->id) {
            throw new RuntimeException('NFL tabular readiness draft source identity differs.');
        }
        $artifact = ModelArtifact::query()->useWritePdo()->whereKey($binding['artifact_id'])
            ->select($checks->existingSelection(new ModelArtifact))->firstOrFail();
        $checks->assertHydrated($artifact);
        $schema = FeatureSchema::query()->useWritePdo()->where('public_id', $binding['feature_schema_public_id'])
            ->select($checks->existingSelection(new FeatureSchema))->firstOrFail();
        $checks->assertHydrated($schema);
        $criteria = $this->criteria((array) ($artifact->promotion_criteria ?? []));
        $bytes = $artifact->evaluation_report_size;
        if (! is_int($bytes) || $bytes < 1 || $bytes > 2097152 || ! is_string($artifact->evaluation_report_disk)
            || $artifact->evaluation_report_disk === '' || ! is_string($artifact->evaluation_report_object_key)
            || $artifact->evaluation_report_object_key === '' || $artifact->evaluation_report_content_type !== 'application/json'
            || $artifact->evaluation_report_hash !== $binding['evaluation_report_sha256']) {
            throw new RuntimeException('NFL tabular readiness requires an exact bounded registered evaluation report.');
        }
        $path = $this->storage->materialize($artifact->evaluation_report_disk, $artifact->evaluation_report_object_key,
            $binding['evaluation_report_sha256'], 'application/json', $bytes);
        clearstatcache(true, $path);
        if (! is_file($path) || is_link($path) || filesize($path) !== $bytes) {
            throw new RuntimeException('NFL tabular readiness report file identity differs.');
        }
        $body = file_get_contents($path);
        if (! is_string($body) || strlen($body) !== $bytes || ! hash_equals($binding['evaluation_report_sha256'], hash('sha256', $body))) {
            throw new RuntimeException('NFL tabular readiness report bytes differ.');
        }
        JsonAllocationBudget::inspect($body, 2097152, 20000, 32);
        $report = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        $this->assertReport($report, $binding, $inspection['plan']['lineage'], (array) data_get($schema->metadata, 'ordered_features'));
        $offline = $this->offline->evaluateReport($artifact, $report, $criteria);
        $live = $this->live->evaluate($artifact, $binding['markets'], $criteria);
        $markets = [];
        foreach ($binding['markets'] as $market) {
            $liveMarket = data_get($live, 'markets.'.$market, []);
            $gate = ['artifact_promoted_for_market' => $artifact->isPromotedForMarket($market),
                'offline_improvement' => data_get($offline, 'markets.'.$market.'.eligible') === true,
                'real_live_evidence' => ($liveMarket['passed'] ?? null) === true
                    && is_int($liveMarket['live_pregame_safe_observations'] ?? null)
                    && is_int($liveMarket['settled_pregame_safe_decisions'] ?? null)
                    && $liveMarket['live_pregame_safe_observations'] >= $criteria['minimum_live_shadow_observations']
                    && $liveMarket['settled_pregame_safe_decisions'] >= $criteria['minimum_settled_shadow_decisions']
                    && ($liveMarket['minimum_live_pregame_safe_observations'] ?? null) === $criteria['minimum_live_shadow_observations']
                    && ($liveMarket['minimum_settled_pregame_safe_decisions'] ?? null) === $criteria['minimum_settled_shadow_decisions']];
            if ($market === 'win_probability') {
                $gate['package_winner_gate'] = data_get($report, 'promotion_summary.offline_challenger_gate_passed') === true
                    && data_get($report, 'promotion_summary.baseline_comparisons.current_picksports.latest_window_win') === true;
            }
            $markets[$market] = ['passed' => ! in_array(false, $gate, true), 'checks' => $gate,
                'eligible_for_promotion_review' => ! in_array(false, array_diff_key($gate, ['artifact_promoted_for_market' => true]), true),
                'offline' => data_get($offline, 'markets.'.$market), 'live' => data_get($live, 'markets.'.$market)];
        }
        $again = $this->drafts->inspectRegistered($releaseId);
        $this->assertCurrentBaseline($binding['baseline_release_public_id']);
        $fresh = CalculationRelease::query()->useWritePdo()->whereKey($releaseId)
            ->select($checks->existingSelection(new CalculationRelease))->firstOrFail();
        $checks->assertHydrated($fresh);
        if ($inspection['plan_sha256'] !== $again['plan_sha256'] || $before !== $this->hashes->hash($fresh->getRawOriginal())
            || DB::connection() !== $connection || $connection->getRawPdo() !== $context['pdo']
            || $connection->getConfig() !== $context['configuration'] || $connection->getTablePrefix() !== $context['prefix']
            || DB::getDefaultConnection() !== $context['default'] || config('ml.promotion') !== $context['promotion']
            || config('app.code_version') !== $context['code'] || $connection->transactionLevel() !== 0 || $connection->getPdo()->inTransaction()) {
            throw new RuntimeException('NFL tabular readiness source or policy changed during assessment.');
        }

        return ['status' => 'read_only_activation_assessment', 'observed_at_utc' => now('UTC')->toIso8601String(),
            'release_id' => $releaseId, 'release_public_id' => $release->public_id, 'artifact_id' => $artifact->id,
            'qualified_code_revision' => $context['code'],
            'report_sha256' => $binding['evaluation_report_sha256'], 'inspection_plan_sha256' => $inspection['plan_sha256'],
            'eligible_for_activation_review' => ! collect($markets)->contains(fn ($market) => ! $market['passed']),
            'eligible_for_promotion_review' => ! collect($markets)->contains(fn ($market) => ! $market['eligible_for_promotion_review']),
            'markets' => $markets, 'criteria' => $criteria, 'approved' => false, 'mutations' => false];
    }

    private function assertCurrentBaseline(string $publicId): void
    {
        $query = CalculationRelease::query()->useWritePdo()->where('sport', 'nfl')->where('phase', 'pregame')
            ->whereIn('status', ['approved', 'retired'])->whereNull('invalidated_at')->whereNull('invalidated_at_utc');
        CalculationReleaseWindow::constrain($query, now('UTC')->toImmutable());
        if ($query->limit(2)->pluck('public_id')->all() !== [$publicId]) {
            throw new RuntimeException('NFL tabular readiness requires its pinned baseline to be the unique current release.');
        }
    }

    private function assertReport(array $report, array $binding, array $lineage, array $features): void
    {
        if (($report['artifact_id'] ?? null) !== $binding['artifact_id'] || ($report['model_run_id'] ?? null) !== $binding['python_model_run_id']
            || data_get($report, 'dataset.sha256') !== $binding['dataset_sha256'] || data_get($report, 'dataset.rows') !== $lineage['rows']
            || data_get($report, 'dataset.seasons') !== $lineage['seasons']
            || data_get($report, 'feature_schema.version') !== $binding['feature_version']
            || data_get($report, 'feature_schema.sha256') !== $binding['schema_hash']
            || data_get($report, 'feature_schema.features') !== $features || $this->hashes->hash($features) !== $binding['ordered_feature_hash']) {
            throw new RuntimeException('NFL tabular readiness report lineage differs.');
        }
        $windows = data_get($report, 'walk_forward.windows');
        if (! is_array($windows) || ! array_is_list($windows) || count($windows) < 3 || count($windows) > 64) {
            throw new RuntimeException('NFL tabular readiness requires valid chronological evaluation windows.');
        }
        $previous = 0;
        foreach ($windows as $window) {
            $train = $window['train_seasons'] ?? null;
            $calibration = $window['calibration_season'] ?? null;
            $test = $window['test_season'] ?? null;
            if (! is_array($train) || ! array_is_list($train) || $train === [] || count($train) > 50
                || count(array_unique($train, SORT_REGULAR)) !== count($train) || ! is_int($calibration) || ! is_int($test)
                || $calibration >= $test || $test <= $previous) {
                throw new RuntimeException('NFL tabular readiness chronological partitions conflict.');
            }
            foreach ([...$train, $calibration, $test] as $season) {
                if (! is_int($season) || ! in_array($season, $lineage['seasons'], true)) {
                    throw new RuntimeException('NFL tabular readiness evaluation season lacks dataset provenance.');
                }
            }
            if (max($train) >= $calibration) {
                throw new RuntimeException('NFL tabular readiness training crosses its chronological cutoff.');
            }
            $previous = $test;
        }
    }

    private function criteria(array $stored): array
    {
        $map = ['minimum_windows' => ['minimum_windows', 3, true],
            'minimum_better_window_rate' => ['minimum_better_window_rate', 0.6, true],
            'maximum_brier_regression' => ['maximum_worst_window_regression.brier', 0.02, false],
            'maximum_log_loss_regression' => ['maximum_worst_window_regression.log_loss', 0.1, false],
            'maximum_mae_regression' => ['maximum_worst_window_regression.mae', 1.0, false],
            'minimum_live_shadow_observations' => ['live_shadow.minimum_observations', 25, true],
            'minimum_settled_shadow_decisions' => ['live_shadow.minimum_settled_decisions', 10, true]];
        $criteria = [];
        foreach ($map as $key => [$path, $floor, $minimum]) {
            $configured = config('ml.promotion.'.$path, $floor);
            if (! is_numeric($configured) || ! is_finite((float) $configured) || ($minimum ? $configured < $floor : ($configured < 0 || $configured > $floor))) {
                throw new RuntimeException('NFL tabular readiness refuses weakened or invalid configured thresholds.');
            }
            $value = $stored[$key] ?? $configured;
            if (! is_numeric($value) || ! is_finite((float) $value) || $value < 0) {
                throw new RuntimeException('NFL tabular readiness stored thresholds are invalid.');
            }
            $criteria[$key] = $minimum ? max($configured, $value) : min($configured, $value);
            if (in_array($key, ['minimum_windows', 'minimum_live_shadow_observations', 'minimum_settled_shadow_decisions'], true)
                && floor((float) $criteria[$key]) !== (float) $criteria[$key]) {
                throw new RuntimeException('NFL tabular readiness count thresholds must be integers.');
            }
            if (in_array($key, ['minimum_windows', 'minimum_live_shadow_observations', 'minimum_settled_shadow_decisions'], true)) {
                if ($criteria[$key] > PHP_INT_MAX) {
                    throw new RuntimeException('NFL tabular readiness count threshold exceeds the supported range.');
                }
                $criteria[$key] = (int) $criteria[$key];
            }
            if ($key === 'minimum_better_window_rate' && $criteria[$key] > 1) {
                throw new RuntimeException('NFL tabular readiness win-rate threshold is invalid.');
            }
        }

        return $criteria;
    }

    private function length(string $field): string
    {
        return DB::connection()->getDriverName() === 'mysql' ? 'OCTET_LENGTH('.$field.')' : 'length(CAST('.$field.' AS BLOB))';
    }
}
