<?php

namespace App\Services\NFL\Predictions;

use App\Actions\NFL\GeneratePredictionFromHistoricalElo;
use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\NFL\Game;
use App\Services\NFL\NflEvidenceForecastSource;
use App\Services\NFL\NflTabularInputCapture;
use App\Services\NFL\NflTrueEpaReadinessService;
use App\Services\NFL\QuarterbackAvailability;
use App\Services\NFL\Research\RecommendationEligibility;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Predictions\ModelRunRecorder;

class NflRecommendationInputBuilder
{
    public const VERSION = 'nfl-recommendation-context-v1';

    public const NUMERIC_CONTRACT = 'nfl-market-isolation-integrity-v5';

    public function __construct(
        private readonly GeneratePredictionFromHistoricalElo $calculator,
        private readonly NflTrueEpaReadinessService $epa,
        private readonly CanonicalPayloadHasher $hasher,
    ) {}

    /** @return array<string, mixed> */
    public function capture(Game $game): array
    {
        $this->epa->prepare(collect([$game]));
        $preview = $this->calculator->previewPregame($game);
        if ($preview === null) {
            throw new PredictionLifecycleException('NFL recommendation evidence is unavailable.');
        }
        $metadata = (array) $preview['model_metadata'];
        if (isset($metadata['analysis_layer']['eligibility'])) {
            $availability = app(QuarterbackAvailability::class);
            $quarterbacks = $availability->forecastDesignations($game, $metadata);
            $holds = $availability->forecastHolds($quarterbacks);
            if ($holds !== []) {
                $analysis = $metadata['analysis_layer'];
                $metadata['analysis_layer']['eligibility'] = app(RecommendationEligibility::class)->evaluate(
                    $analysis, $metadata, [...($analysis['eligibility']['data_reasons'] ?? []), ...$holds],
                );
            }
        }

        // This boundary owns configuration_hash; hash its actual JSON storage representation.
        $configuration = app(NflSnapshotJsonStorage::class)->normalize([
            'minimum_spread_edge' => (float) config('nfl.predictions.analysis_layer.min_spread_edge', 2.0),
            'moneyline_play_enabled' => (bool) config('nfl.betting.moneyline.play_enabled', false),
        ], $game->getConnection());

        return [
            'version' => self::VERSION,
            'evidence_source_version' => NflEvidenceForecastSource::VERSION,
            'runtime_configuration_hash' => app(ModelRunRecorder::class)->configHash('nfl'),
            'market_input_payload_hash' => $this->hasher->hash($game->odds_data),
            'market_input_selection' => app(NflMarketQuoteLines::class)->selected((array) $game->odds_data),
            'captured_at' => now()->toIso8601String(),
            'authority' => 'nfl_deterministic_analysis_and_pro_signal_consensus',
            // Historical key retained for snapshot compatibility; release 1.3 also uses these frozen outputs as its primary forecast.
            'forecast_role' => 'recommendation_evidence_only',
            'calculation_method' => 'deterministic_statistical_model',
            'numeric_contract' => self::NUMERIC_CONTRACT,
            'ai_numeric_authority' => false,
            'model_version' => $preview['model_version'],
            'outputs' => [
                ...$preview['outputs'],
                'calibration_inputs' => array_intersect_key(
                    (array) data_get($preview, 'model_metadata.calibration_inputs', []),
                    array_flip(['point', 'win_probability']),
                ),
            ],
            'model_metadata' => [
                ...array_intersect_key($metadata, array_flip(['true_epa', 'analysis_layer'])),
                'qb_form' => collect(['home', 'away'])->mapWithKeys(fn (string $side): array => [
                    $side => array_intersect_key((array) data_get($preview['model_metadata'], 'qb_form.'.$side, []),
                        array_flip(['qb_id', 'qb_id_namespace', 'qb_name', 'identity_status', 'source', 'prior_source'])),
                ])->all(),
            ],
            ...(($training = app(NflTabularInputCapture::class)->capture($game)) === null ? [] : ['training_capture' => $training]),
            'configuration' => $configuration,
            'configuration_hash' => $this->hasher->hash($configuration),
        ];
    }
}
