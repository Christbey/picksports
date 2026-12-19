<?php

namespace App\Services\CFB\Predictions;

use App\Actions\CFB\CalculateElo;
use App\Application\Predictions\Data\CalculationReleaseData;
use App\Application\Predictions\Data\EventInputSnapshotData;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\FpiRating;
use App\Models\CFB\Game;
use App\Models\CFB\GameWeather;
use App\Models\CFB\PlayerInjury;
use App\Models\CFB\TeamMetric;
use App\Models\SportEvent;
use App\Services\CFB\Availability\AvailabilityEvidence;
use App\Services\CFB\CfbPlayerEvidenceService;
use App\Services\CFB\CfbTeamEvidenceService;
use App\Services\CFB\Data\CfbHistoricalPlayQuality;
use App\Services\CFB\Elo\CfbEloExecutionProfile;
use App\Services\CFB\Elo\CfbEloProfileRouter;
use App\Services\CFB\Elo\CfbEloReceipt;
use App\Services\CFB\Ratings\ResultRatingEvidence;
use App\Services\CFB\Scoring\CfbScoringChallenger;
use App\Services\CFB\Signals\CfbFootballSignalEvidence;
use App\Services\CFB\Signals\CfbFrozenSignalEvidence;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Predictions\Football\FootballInputSnapshotBuilder;
use App\Support\CFB\CfbWeek;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class CfbInputSnapshotBuilder extends FootballInputSnapshotBuilder
{
    private ?object $snapshotOwner = null;

    public function build(SportEvent $event, CalculationReleaseData $release): EventInputSnapshotData
    {
        if ($event->getConnection()->transactionLevel() !== 0 || $event->getConnection()->getPdo()->inTransaction()) {
            throw new EloAdmissionRefused('cfb_input_requires_fresh_owned_capture', [], []);
        }
        $resultOnly = app(CfbResultOnlyInputSnapshotBuilder::class);
        if ($resultOnly->supports($release)) {
            return $resultOnly->build($event, $release);
        }
        $router = app(CfbEloProfileRouter::class);
        $profile = $router->defaultProfile();
        $prospectiveRelease = CfbEloExecutionProfile::prospectiveFinalRecovery()->supportsReleaseVersion($release->semanticVersion);
        if ($prospectiveRelease) {
            $profile = $router->forFrozenRelease([
                'sport' => $release->sport, 'phase' => $release->phase,
                'calculator_name' => $release->calculatorName, 'semantic_version' => $release->semanticVersion,
                'configuration' => $release->configuration, 'configuration_hash' => $release->configurationHash,
            ], $release->configurationHash);
        }
        $policy = data_get($release->configuration, 'inputs.elo_integrity');
        if (! $prospectiveRelease && data_get($release->configuration, 'inputs.point_in_time_elo', false)
            && (! is_array($policy) || count($policy) !== 3
                || ($policy['model_version'] ?? null) !== CalculateElo::MODEL_VERSION
                || ($policy['fingerprint_policy'] ?? null) !== CalculateElo::FINGERPRINT_POLICY
                || ($policy['record_time_policy'] ?? null) !== CfbEloReceipt::POLICY)) {
            throw new EloAdmissionRefused('cfb_release_elo_policy_requires_review', [], []);
        }
        // Cache/object reads and learned-artifact preparation must finish before SQL source locks.
        $stagedAt = CarbonImmutable::now('UTC');
        $signals = $this->prepareSignalEvidence($release, $stagedAt);
        $game = $event->cfbGame()->firstOrFail();
        $capturedGame = null;
        $build = function ($current, object $owner) use ($event, $release, $signals, &$capturedGame) {
            $capturedGame = clone $current;
            $event->setRelation('cfbGame', $current);

            return $this->buildLocked($event, $release, $owner, $signals);
        };
        $capture = app(CfbEloInputCapture::class);
        $snapshot = $prospectiveRelease
            ? $capture->captureForProfile($game, $build, $profile, expectedEvent: $event)
            : $capture->capture($game, $build, expectedEvent: $event);

        // Scientific artifact I/O and simulation consume frozen inputs after the SQL cohort is released.
        return $this->finishScoring($capturedGame, $snapshot, $release);
    }

    protected function snapshotGame(SportEvent $event): ?Model
    {
        if ($this->snapshotOwner === null) {
            throw new EloAdmissionRefused('cfb_snapshot_requires_original_capture_owner', [], []);
        }
        $game = app(CfbEloInputCapture::class)->capturedGame($this->snapshotOwner);
        if ((int) $game->sport_event_id !== (int) $event->getKey() || $game->getConnection() !== $event->getConnection()) {
            throw new EloAdmissionRefused('cfb_snapshot_capture_event_changed', [], []);
        }

        return $game;
    }

    private function prepareSignalEvidence(CalculationReleaseData $release, CarbonImmutable $capturedAt): ?array
    {
        if (! data_get($release->configuration, 'football_signals.enabled', false)) {
            return null;
        }
        $evidence = app(CfbFrozenSignalEvidence::class)->resolve($release->configuration, $capturedAt);
        if ($evidence !== null) {
            return $evidence;
        }
        $key = 'cfb:football-signal-evidence:'.app(CanonicalPayloadHasher::class)->hash($release->configuration).':'.$release->semanticVersion;
        $evidence = Cache::get($key);
        if (! is_array($evidence) || ! isset($evidence['as_of']) || CarbonImmutable::parse($evidence['as_of'])->gt($capturedAt)) {
            $evidence = app(CfbFootballSignalEvidence::class)->build($capturedAt, $release->configuration);
            Cache::put($key, $evidence, 900);
        }

        return $evidence;
    }

    private function buildLocked(SportEvent $event, CalculationReleaseData $release, object $owner, ?array $stagedSignals): EventInputSnapshotData
    {
        $previousOwner = $this->snapshotOwner;
        $this->snapshotOwner = $owner;
        try {
            $snapshot = parent::build($event, $release);
        } finally {
            $this->snapshotOwner = $previousOwner;
        }
        $snapshot = new EventInputSnapshotData(...[...(array) $snapshot, 'metadata' => [...$snapshot->metadata,
            'cfb_elo_input_capture' => app(CfbEloInputCapture::class)->metadata($owner)]]);
        if (! data_get($release->configuration, 'inputs.sample_aware_context', false)) {
            return $snapshot;
        }

        $inputs = $snapshot->inputs;
        $inputs['require_availability_coverage'] = true;
        $inputs['event']['venue'] = $event->cfbGame->venue_name ?: $event->cfbGame->venue;
        $inputs['event']['week'] = (int) $event->cfbGame->week;
        $sourceTimestamps = $snapshot->sourceTimestamps;
        $inputs['require_versioned_elo'] = (bool) data_get($release->configuration, 'inputs.point_in_time_elo', false);
        $inputs['require_personnel_evidence'] = (bool) data_get($release->configuration, 'inputs.personnel_evidence', false);
        foreach (['home', 'away'] as $side) {
            $game = $event->cfbGame;
            if ($inputs['require_personnel_evidence']) {
                $inputs[$side]['large_spread_evidence'] = app(CfbLargeSpreadEvidence::class)->forGame(
                    $game, $inputs[$side]['team_id'], $snapshot->capturedAt, $snapshot->cutoffAt);
                $sourceTimestamps[$side.'_large_spread'] = $inputs[$side]['large_spread_evidence']['latest_source_observed_at'] ?? null;
                $inputs[$side]['personnel'] = app(CfbPersonnelEvidence::class)->forTeam(
                    $game, $inputs[$side]['team_id'], $snapshot->capturedAt, $snapshot->cutoffAt);
                foreach ($inputs[$side]['personnel']['components'] as $name => $component) {
                    if ($component['status'] === 'verified') {
                        $sourceTimestamps[$side.'_personnel_'.$name] = $component['observed_at'];
                    }
                }
            }
            if ($inputs['require_versioned_elo']) {
                $elo = app(CfbPointInTimeElo::class)->forTeam($inputs[$side]['team_id'], (int) $event->season,
                    $snapshot->capturedAt, $snapshot->cutoffAt, (float) data_get($release->configuration, 'elo.default', 1500), $owner);
                $inputs[$side]['elo'] = $elo['rating'];
                $inputs[$side]['elo_evidence'] = $elo['evidence'];
                $sourceTimestamps[$side.'_elo'] = $elo['evidence']['observed_at'];
            }
            $inputs[$side]['evidence_windows'] = app(CfbTeamEvidenceService::class)
                ->forGame($game, $inputs[$side]['team_id']);
            $inputs[$side]['availability'] = app(CfbPlayerEvidenceService::class)
                ->quarterback($game, $inputs[$side]['team_id'], $snapshot->capturedAt);
            $availability = app(AvailabilityEvidence::class);
            $evidence = $availability->forGame($game, $inputs[$side]['team_id'], $snapshot->capturedAt);
            $inputs[$side]['injuries'] = $availability->snapshotInjuries($evidence['injuries']);
            $sourceTimestamps[$side.'_official_availability'] = $evidence['coverage']['reported_at'];
            if (data_get($release->configuration, 'quarterback_replacement.enabled', false)) {
                $inputs[$side]['quarterback_replacement'] = app(CfbQuarterbackEvidence::class)->capture(
                    $game, $inputs[$side]['team_id'], $inputs[$side]['availability'], $inputs[$side]['injuries'],
                    $snapshot->capturedAt, $snapshot->cutoffAt);
                $sourceTimestamps[$side.'_quarterback_replacement'] = $inputs[$side]['quarterback_replacement']['source_available_at'] ?? null;
            }
            $sourceTimestamps[$side.'_quarterback_history'] = $inputs[$side]['availability']['history_record_updated_at'] ?? null;
            $sourceTimestamps[$side.'_availability_injury_records'] = $inputs[$side]['availability']['injury_records_updated_at'] ?? null;
            $sourceTimestamps[$side.'_availability_injury_source'] = $inputs[$side]['availability']['injury_source_updated_at'] ?? null;
            $prior = TeamMetric::where('team_id', $inputs[$side]['team_id'])
                ->where('season', $event->season - 1)
                ->where('updated_at', '<=', $snapshot->capturedAt)
                ->where('updated_at', '<', $snapshot->cutoffAt)
                ->whereDate('calculation_date', '<=', $snapshot->cutoffAt)
                ->orderByDesc('calculation_date')->orderByDesc('id')->first();
            $inputs[$side]['prior_metrics'] = $prior ? $this->nullableMetrics($prior) : null;
            $inputs[$side]['prior_metric_evidence'] = [
                'metric_id' => $prior?->id, 'observed_at' => $prior?->updated_at?->toIso8601String(),
            ];
            $sourceTimestamps[$side.'_prior_metric'] = $prior?->updated_at?->toIso8601String();
            $current = TeamMetric::where('team_id', $inputs[$side]['team_id'])
                ->where('season', data_get($inputs, $side.'.metrics.record_season'))
                ->where('updated_at', '<=', $snapshot->capturedAt)
                ->whereDate('calculation_date', '<=', $snapshot->cutoffAt)
                ->orderByDesc('calculation_date')->orderByDesc('id')->first();
            if ($current && $current->season >= $event->season - 1) {
                $inputs[$side]['metrics'] = $this->nullableMetrics($current);
                $sourceTimestamps[$side.'_metric'] = $current->updated_at->toIso8601String();
            } else {
                $inputs[$side]['metrics'] = null;
            }
            if (data_get($release->configuration, 'inputs.validated_historical_play_metrics', false)) {
                $inputs[$side]['historical_play_quality'] = app(CfbHistoricalPlayQuality::class)
                    ->forTeam($game, $inputs[$side]['team_id'], $snapshot->capturedAt);
                if ($inputs[$side]['historical_play_quality']['state'] !== 'complete') {
                    foreach (['offensive_true_epa_per_play', 'defensive_true_epa_per_play', 'net_true_epa_per_play'] as $field) {
                        $inputs[$side]['metrics'][$field] = null;
                        if (isset($inputs[$side]['prior_metrics'])) {
                            $inputs[$side]['prior_metrics'][$field] = null;
                        }
                    }
                }
            }
            if (data_get($inputs, $side.'.elo_evidence.source_kind') === 'derived_season_initialization') {
                // Stored absolute injury ratings use mutable team Elo, not this newly regressed baseline.
                // Keep direct injury records; suppress only the incompatible absolute-rating delta.
                $inputs[$side]['metrics']['injury_adjusted_team_rating'] = null;
                $inputs[$side]['injury_rating_evidence'] = ['status' => 'metric_baseline_unaligned',
                    'applied' => false, 'direct_injury_records_retained' => true];
            }
            if (data_get($release->configuration, 'spread.rating_baseline') === 'fpi_points') {
                $rating = FpiRating::where('team_id', $inputs[$side]['team_id'])
                    ->where('season', $event->season)->where('week', '<=', CfbWeek::fpiWeek((int) $game->season, (int) $game->season_type, (int) $game->week, $snapshot->capturedAt))
                    ->where('created_at', '<=', $snapshot->capturedAt)
                    ->where('created_at', '<', $snapshot->cutoffAt)
                    ->where('updated_at', '<=', $snapshot->capturedAt)
                    ->where('updated_at', '<', $snapshot->cutoffAt)
                    ->orderByDesc('week')->orderByDesc('updated_at')->first();
                $inputs[$side]['metrics']['fpi'] = $rating?->fpi === null ? null : (float) $rating->fpi;
                $inputs[$side]['rating_evidence'] = [
                    'source' => 'cfbd_fpi', 'rating_id' => $rating?->id,
                    'season' => $rating?->season, 'week' => $rating?->week,
                    'observed_at' => $rating?->updated_at?->toIso8601String(),
                    'units' => 'points_above_average',
                ];
                $sourceTimestamps[$side.'_fpi'] = $rating?->updated_at?->toIso8601String();
            }
        }

        if (data_get($release->configuration, 'independent_result_rating.enabled', false)) {
            $quality = CfbPredictionInputQuality::assess($inputs);
            if (collect($quality['risk_flags'])->contains(fn ($flag) => str_ends_with($flag, 'missing_team_metrics') || str_ends_with($flag, 'unverified_elo_provenance'))) {
                $inputs['independent_result_rating'] = app(ResultRatingEvidence::class)
                    ->forGame($game, $snapshot->capturedAt, $snapshot->cutoffAt);
                $sourceTimestamps['independent_result_rating'] = $inputs['independent_result_rating']['source_available_at'] ?? null;
            }
        }

        if (data_get($release->configuration, 'football_signals.enabled', false)) {
            $inputs['historical_signals'] = app(CfbHistoricalSignalEvidenceBuilder::class)
                ->build($game, $snapshot->capturedAt, $snapshot->cutoffAt);
            $sourceTimestamps['historical_signals'] = $inputs['historical_signals']['latest_source_available_at'];
            $weather = GameWeather::where('game_id', $game->id)
                ->where(fn ($query) => $query->whereNull('location_source')->orWhere('location_source', '!=', 'geocoded_venue_city'))
                ->where('updated_at', '<=', $snapshot->capturedAt)->where('updated_at', '<', $snapshot->cutoffAt)
                // observed_at is the forecast VALID hour, not when the forecast was received.
                ->where('created_at', '<=', $snapshot->capturedAt)->where('created_at', '<', $snapshot->cutoffAt)
                ->orderByDesc('updated_at')->first();
            // Legacy context rows may contain default zero adjustments without observed weather.
            $inputs['signal_context'] = [];
            $inputs['signal_context']['conference'] = $game->conference_game === null ? null : (bool) $game->conference_game;
            if ($weather) {
                $inputs['signal_context']['weather_evidence'] = ['weather_id' => $weather->id,
                    'provider' => $weather->provider, 'location_source' => $weather->location_source, 'available_at' => $weather->updated_at->toIso8601String(),
                    'forecast_valid_at' => $weather->observed_at?->toIso8601String(),
                    'time_semantics' => 'received_before_capture_forecast_valid_at_kickoff'];
                foreach (['temperature_f', 'wind_speed_mph', 'wind_gust_mph', 'precipitation_inches', 'is_indoor'] as $field) {
                    $inputs['signal_context'][$field] = $weather->$field === null ? null : (is_bool($weather->$field) ? $weather->$field : (float) $weather->$field);
                }
            }
            foreach (['home', 'away'] as $side) {
                $inputs['signal_context'][$side.'_rest_days'] = data_get($inputs, 'historical_signals.'.$side.'.rest_days.value');
            }
            foreach (['spreads' => ['home', 'home_spread'], 'totals' => ['over', 'total']] as $market => [$side, $key]) {
                $quote = app(CfbStoredPregameQuote::class)->latest($game->id, $market, $side, $snapshot->cutoffAt, $snapshot->capturedAt);
                $inputs['signal_context'][$key] = $quote?->line === null ? null : (float) $quote->line;
                $inputs['signal_context'][$key.'_quote_id'] = $quote?->id;
                $sourceTimestamps['signal_'.$key] = $quote?->created_at?->toIso8601String();
            }
            $sourceTimestamps['signal_weather'] = $weather?->updated_at?->toIso8601String();
            $evidence = $stagedSignals;
            if (! is_array($evidence) || (isset($evidence['as_of']) && CarbonImmutable::parse($evidence['as_of'])->gt($snapshot->capturedAt))) {
                throw new EloAdmissionRefused('cfb_staged_signal_evidence_unavailable_at_capture', [], []);
            }
            $inputs['football_signal_evidence'] = $evidence;
            $sourceTimestamps['football_signal_evidence'] = $inputs['football_signal_evidence']['latest_source_observed_at'] ?? null;
            $sourceTimestamps['football_signal_artifact'] = data_get($evidence, 'frozen_artifact.available_at');
        }

        if (data_get($release->configuration, 'candidate_suite.enabled', false)) {
            $inputs['candidate_suite'] = [
                'evidence' => app(CfbCandidateEvidence::class)->capture($game, $snapshot->capturedAt, $snapshot->cutoffAt),
                'market' => app(CfbFrozenMarketEvidence::class)->capture($game, $snapshot->capturedAt, $snapshot->cutoffAt),
            ];
            $sourceTimestamps['candidate_history'] = data_get($inputs, 'candidate_suite.evidence.source_available_at');
            $sourceTimestamps['candidate_market'] = $snapshot->capturedAt->toIso8601String();
        }

        return new EventInputSnapshotData(
            schemaVersion: $snapshot->schemaVersion, inputs: $inputs,
            capturedAt: $snapshot->capturedAt, cutoffAt: $snapshot->cutoffAt,
            latestSourceAvailableAt: collect($sourceTimestamps)->filter()->map(fn ($date) => CarbonImmutable::parse($date))->max() ?? $snapshot->latestSourceAvailableAt,
            sourceTimestamps: $sourceTimestamps,
            pregameSafetyStatus: $snapshot->pregameSafetyStatus, metadata: [...$snapshot->metadata, 'cfb_elo_input_capture' => app(CfbEloInputCapture::class)->metadata($owner)],
        );
    }

    private function finishScoring($game, EventInputSnapshotData $snapshot, CalculationReleaseData $release): EventInputSnapshotData
    {
        if (empty($release->configuration['scoring_challenger']['artifact_id'])) {
            return $snapshot;
        }
        $inputs = $snapshot->inputs;
        $sourceTimestamps = $snapshot->sourceTimestamps;
        if (! empty($release->configuration['scoring_challenger']['artifact_id'])) {
            $playHistoryHeld = collect(['home', 'away'])->contains(fn ($side) => data_get($inputs, $side.'.historical_play_quality.state') === 'incomplete');
            $inputs['scoring_challenger'] = $playHistoryHeld
                ? ['state' => 'unavailable', 'reason' => 'incomplete_historical_play_evidence', 'promoted' => false]
                : app(CfbScoringChallenger::class)->capture(
                    $game, $snapshot, $inputs, $release->configuration['scoring_challenger']);
            $sourceTimestamps['scoring_artifact'] = $inputs['scoring_challenger']['artifact_available_at'] ?? null;
        }

        return new EventInputSnapshotData(
            schemaVersion: $snapshot->schemaVersion, inputs: $inputs,
            capturedAt: $snapshot->capturedAt, cutoffAt: $snapshot->cutoffAt,
            latestSourceAvailableAt: collect($sourceTimestamps)->filter()->map(fn ($date) => CarbonImmutable::parse($date))->max() ?? $snapshot->latestSourceAvailableAt,
            sourceTimestamps: $sourceTimestamps, pregameSafetyStatus: $snapshot->pregameSafetyStatus, metadata: $snapshot->metadata,
        );
    }

    /** @return array<string, mixed> */
    private function nullableMetrics(Model $metric): array
    {
        $inputs = $this->metricInputs($metric);
        foreach (['offensive_rating', 'defensive_rating', 'net_rating', 'points_per_game',
            'points_allowed_per_game', 'turnover_differential', 'recent_form_rating', 'rest_travel_fatigue'] as $field) {
            $inputs[$field] = $this->nullableFloat($metric->getAttribute($field));
        }

        foreach (['yards_per_game', 'yards_allowed_per_game', 'passing_yards_per_game', 'rushing_yards_per_game',
            'strength_of_schedule', 'offensive_success_rate', 'defensive_success_rate', 'net_success_rate',
            'offensive_explosiveness', 'defensive_explosiveness', 'net_explosiveness', 'offensive_havoc_rate',
            'defensive_havoc_rate', 'net_havoc_rate', 'offensive_line_yards', 'offensive_stuff_rate',
            'offensive_sack_rate', 'offensive_line_rating', 'qb_environment_rating', 'defensive_front_rating',
            'cfbd_wepa_offense', 'cfbd_wepa_defense', 'cfbd_wepa_net', 'offensive_true_epa_per_play',
            'defensive_true_epa_per_play', 'net_true_epa_per_play'] as $field) {
            $inputs[$field] = $this->nullableFloat($metric->getAttribute($field));
        }

        $seasonSacks = data_get($metric->getAttribute('cfbd_advanced_payload'), '_local_derivations.offensive_sack_rate');
        if (data_get($seasonSacks, 'source') === 'cfbd_stats_season') {
            $inputs['season_sack_evidence'] = [
                'source' => 'cfbd_stats_season', 'season' => (int) $metric->getAttribute('season'),
                'games' => data_get($seasonSacks, 'inputs.games'),
                'sacks_allowed' => data_get($seasonSacks, 'inputs.sacksOpponent'),
                'pass_attempts' => data_get($seasonSacks, 'inputs.passAttempts'),
            ];
        }

        return $inputs;
    }

    protected function sport(): string
    {
        return 'cfb';
    }

    protected function inputSchemaVersion(): string
    {
        return CfbCalculationReleaseDefinition::INPUT_SCHEMA_VERSION;
    }

    protected function gameRelation(): string
    {
        return 'cfbGame';
    }

    /** @return class-string<Model> */
    protected function gameModel(): string
    {
        return Game::class;
    }

    /** @return class-string<Model> */
    protected function teamMetricModel(): string
    {
        return TeamMetric::class;
    }

    /** @return class-string<Model> */
    protected function playerInjuryModel(): string
    {
        return PlayerInjury::class;
    }

    protected function teamMetricsUseSeasonType(): bool
    {
        return false;
    }

    protected function metricHasFallbackUsableInputs(Model $metric): bool
    {
        return is_numeric($metric->getAttribute('fpi'))
            || is_numeric($metric->getAttribute('power_rating'))
            || is_numeric($metric->getAttribute('predictive_rating'));
    }

    /** @return array<string, mixed> */
    protected function metricInputs(Model $metric): array
    {
        $inputs = parent::metricInputs($metric);
        $sampleGames = (int) $metric->getAttribute('wins') + (int) $metric->getAttribute('losses');

        if ($sampleGames > 0) {
            return $inputs;
        }

        return [
            ...$inputs,
            'offensive_rating' => 0.0,
            'defensive_rating' => 0.0,
            'net_rating' => 0.0,
            'points_per_game' => 0.0,
            'points_allowed_per_game' => 0.0,
            'turnover_differential' => 0.0,
            'recent_form_rating' => 0.0,
            'injury_adjusted_team_rating' => null,
            'injury_total_adjustment' => null,
            'rest_travel_fatigue' => 0.0,
        ];
    }
}
