<?php

namespace App\Services\NFL\Predictions;

use App\Application\Predictions\Data\CalculationReleaseData;
use App\Application\Predictions\Data\EventInputSnapshotData;
use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\NFL\Game;
use App\Models\NFL\PlayerInjury;
use App\Models\NFL\TeamMetric;
use App\Models\SportEvent;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Predictions\Football\FootballInputSnapshotBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

class NflInputSnapshotBuilder extends FootballInputSnapshotBuilder
{
    private ?string $marketCapturedAt = null;

    private ?array $recommendationContext = null;

    private ?array $tabularPreparation = null;

    private bool $building = false;

    private ?string $recoveryGameHash = null;

    public function __construct(private readonly NflPregameMarketSnapshot $marketSnapshot, private readonly NflRecommendationInputBuilder $recommendations,
        private readonly NflTabularInferencePreparation $tabular) {}

    public function build(SportEvent $event, CalculationReleaseData $release): EventInputSnapshotData
    {
        if ($this->building) {
            throw new PredictionLifecycleException('Nested NFL snapshot capture is unsupported.');
        }
        $this->building = true;
        try {
            return $this->withManagedClockCapture($event, function () use ($event, $release): EventInputSnapshotData {
                $this->recommendationContext = null;
                $this->tabularPreparation = null;
                $this->marketCapturedAt = null;
                $this->recoveryGameHash = null;
                try {
                    app(NflBaselineRecoveryRuntime::class)->assertCurrent($release);
                    $game = $event->nflGame()->with(['homeTeam', 'awayTeam'])->first();
                    if ($event->sport === 'nfl' && $release->sport === 'nfl' && $release->phase === 'pregame'
                        && $game instanceof Game && $game->homeTeam !== null && $game->awayTeam !== null && in_array($game->status, ['STATUS_SCHEDULED', 'STATUS_DELAYED'], true)
                        && $event->starts_at?->isFuture()) {
                        if (data_get($release->metadata, 'registration_authority') === NflBaselineRecoveryReleaseDefinition::AUTHORITY) {
                            $this->recoveryGameHash = app(CanonicalPayloadHasher::class)->hash($game->getRawOriginal());
                        }
                        $this->recommendationContext = $this->recommendations->capture($game);
                    }
                    if (data_get($release->configuration, 'forecast.source') === NflTabularCanonicalForecast::SOURCE) {
                        if (! $game instanceof Game || $this->recommendationContext === null) {
                            throw new PredictionLifecycleException('NFL tabular capture requires a current linked pregame and frozen baseline context.');
                        }
                        $marketHash = $this->recommendationContext['market_input_payload_hash'] ?? null;
                        if (! is_string($marketHash) || preg_match('/\A[a-f0-9]{64}\z/D', $marketHash) !== 1) {
                            throw new PredictionLifecycleException('NFL tabular capture requires an exact frozen recommendation market hash.');
                        }
                        $this->tabularPreparation = $this->tabular->prepare($game->id, $release, $marketHash);
                    }

                    $data = parent::build($event, $release);

                    // Hash-bound clocks must survive legacy TIMESTAMP(0) application-wall storage.
                    // Retain their original facts through the existing verified UTC6 overlay.
                    $fractionalClock = ($data->cutoffAt?->microsecond ?? 0) !== 0
                        || ($data->latestSourceAvailableAt?->microsecond ?? 0) !== 0;
                    $foreignWallClock = false;
                    foreach ([$data->cutoffAt, $data->latestSourceAvailableAt] as $clock) {
                        if ($clock !== null && $clock->offset !== $clock->setTimezone((string) config('app.timezone'))->offset) {
                            $foreignWallClock = true;
                        }
                    }

                    $freezeClock = $this->tabularPreparation !== null || $this->recoveryGameHash !== null || $fractionalClock || $foreignWallClock;

                    return app(NflSnapshotJsonStorage::class)->freeze($data, $event->getConnection(), $freezeClock);
                } finally {
                    $this->recommendationContext = null;
                    $this->tabularPreparation = null;
                    $this->marketCapturedAt = null;
                    $this->recoveryGameHash = null;
                }
            });
        } finally {
            $this->building = false;
        }
    }

    protected function sport(): string
    {
        return 'nfl';
    }

    protected function inputSchemaVersion(): string
    {
        return NflCalculationReleaseDefinition::INPUT_SCHEMA_VERSION;
    }

    protected function gameRelation(): string
    {
        return 'nflGame';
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

    /** @return list<string> */
    protected function teamMetricSeasonTypes(Model $game): array
    {
        // The regular-season sample remains the model's team-strength prior
        // throughout the playoffs, including before the first playoff game.
        if (in_array((string) $game->getAttribute('season_type'), NflPregameHorizon::seasonTypes(), true)) {
            return [(string) config('nfl.season.types.regular', 2), '2', 'regular', 'Regular Season'];
        }

        return parent::teamMetricSeasonTypes($game);
    }

    /** @return array<string, mixed> */
    protected function additionalInputs(
        SportEvent $event,
        Model $game,
        CarbonImmutable $capturedAt,
        CarbonImmutable $cutoffAt,
        CalculationReleaseData $release,
    ): array {
        /** @var Game $game */
        $market = $this->marketSnapshot->capture($game, $capturedAt, $cutoffAt);
        $this->marketCapturedAt = is_string($market['captured_at'] ?? null)
            ? $market['captured_at']
            : null;
        if (($market['available'] ?? false) !== true) {
            $reason = (string) ($market['reason'] ?? 'required_pregame_market_coverage_missing');
            $missing = implode(', ', (array) data_get($market, 'market_coverage.missing', []));

            throw new PredictionLifecycleException(sprintf(
                'NFL canonical generation requires fresh two-sided spread and total quotes (%s%s).',
                $reason,
                $missing === '' ? '' : "; missing: {$missing}",
            ));
        }

        $context = $this->recommendationContext;
        $modelMarketHash = $context['market_input_payload_hash'] ?? null;
        if (is_string($modelMarketHash) && (! is_string($market['model_input_payload_hash'] ?? null)
            || ! hash_equals($modelMarketHash, $market['model_input_payload_hash']))) {
            throw new PredictionLifecycleException('NFL model market inputs do not match the frozen paired quote snapshot.');
        }
        foreach ((array) ($context['market_input_selection'] ?? []) as $key => $selected) {
            $side = $key === 'spreads' ? 'home' : 'over';
            $oppositeSide = $key === 'spreads' ? 'away' : 'under';
            $quotes = collect($market['quotes'] ?? []);
            $sameBook = fn (array $quote): bool => ($quote['bookmaker_key'] ?? null) === ($selected['bookmaker_key'] ?? null)
                && ($quote['bookmaker_title'] ?? null) === ($selected['bookmaker_title'] ?? null);
            $line = (float) $selected['line'];
            $paired = $quotes->contains(fn (array $quote): bool => $sameBook($quote) && $quote['market_key'] === $key
                && $quote['side'] === $side && is_numeric($quote['price'] ?? null) && is_numeric($quote['line'] ?? null)
                && abs((float) $quote['line'] - $line) < 0.001)
                && $quotes->contains(fn (array $quote): bool => $sameBook($quote) && $quote['market_key'] === $key
                    && $quote['side'] === $oppositeSide && is_numeric($quote['price'] ?? null) && is_numeric($quote['line'] ?? null)
                    && abs((float) $quote['line'] - ($key === 'spreads' ? -$line : $line)) < 0.001);
            if (! $paired) {
                throw new PredictionLifecycleException('NFL model selected a market without matching fresh paired quote evidence.');
            }
        }
        app(NflBaselineRecoveryRuntime::class)->assertCurrent($release, $context);
        unset($context['captured_at']);

        $tabular = $this->tabularPreparation;
        if ($tabular !== null && (data_get($tabular, 'frozen_forecast.capture.canonical_market_binding.payload_sha256') !== $modelMarketHash
            || $modelMarketHash !== ($market['model_input_payload_hash'] ?? null)
            || data_get($tabular, 'frozen_forecast.capture.game_context.game_id') !== (int) $game->id
            || data_get($tabular, 'frozen_forecast.capture.game_start_at_utc') !== $cutoffAt->utc()->format('Y-m-d\TH:i:s.u\Z'))) {
            throw new PredictionLifecycleException('NFL tabular inputs do not match the linked game, canonical cutoff and frozen market payload.');
        }

        if ($this->recoveryGameHash !== null && $this->recoveryGameHash !== app(CanonicalPayloadHasher::class)->hash($game->getRawOriginal())) {
            throw new PredictionLifecycleException('NFL recovery game source changed while freezing its baseline.');
        }

        return ['pregame_market' => $market, 'recommendation_context' => $context,
            ...($tabular === null ? [] : ['tabular_forecast' => $tabular['frozen_forecast'], 'tabular_preparation' => $tabular['preparation']]),
            ...($this->recoveryGameHash === null ? [] : ['recovery_source' => ['version' => 'nfl-frozen-recovery-source-v1',
                'game_id' => (int) $game->id, 'game_rows_sha256' => $this->recoveryGameHash]])];
    }

    /** @return array<string, string|null> */
    protected function additionalSourceTimestamps(SportEvent $event, Model $game): array
    {
        $observedAt = data_get($this->recommendationContext, 'training_capture.observed_at_utc');

        return ['pregame_market' => $this->marketCapturedAt,
            ...(is_string($observedAt) ? ['tabular_training_capture' => $observedAt] : []),
            ...($this->tabularPreparation === null ? [] : [
                'tabular_canonical_capture' => data_get($this->tabularPreparation, 'frozen_forecast.capture.observed_at_utc'),
                'tabular_inference' => data_get($this->tabularPreparation, 'frozen_forecast.inferred_at_utc')])];
    }
}
