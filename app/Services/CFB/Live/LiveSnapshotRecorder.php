<?php

namespace App\Services\CFB\Live;

use App\Models\CanonicalPrediction;
use App\Models\CFB\Game;
use App\Models\CFB\LivePredictionSnapshot;
use App\Services\BettingRecommendations\CfbPropEligibility;
use App\Services\CFB\Predictions\CfbStoredPregameQuote;
use App\Services\Predictions\PredictionDeliverySource;
use App\Support\CFB\CfbGameStart;
use Carbon\CarbonInterface;

class LiveSnapshotRecorder
{
    public function baseline(Game $game): ?array
    {
        $kickoff = CfbPropEligibility::kickoff($game)?->setTimezone(config('app.timezone'));
        $identity = $kickoff === null ? null : ['game_id' => (int) $game->id,
            'espn_event_id' => (string) $game->espn_event_id, 'starts_at_utc' => $kickoff->utc()->toIso8601String()];
        if ($identity !== null) {
            $identity['sport_event_id'] = $game->sport_event_id === null ? null : (string) $game->sport_event_id;
            $identity['binding_sha256'] = hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
        }
        // Reuse only a qualified baseline for this exact current cutoff. Older
        // unavailable captures and earlier schedule identities remain history.
        $existing = $identity === null ? null : LivePredictionSnapshot::where('game_id', $game->id)
            ->where('pregame->baseline_contract', 'canonical-or-closing-v2')
            ->where('pregame->kickoff_identity->binding_sha256', $identity['binding_sha256'])
            ->where('pregame->kickoff_identity->game_id', $identity['game_id'])
            ->where('pregame->kickoff_identity->espn_event_id', $identity['espn_event_id'])
            ->where('pregame->kickoff_identity->starts_at_utc', $identity['starts_at_utc'])
            ->whereIn('pregame->source', ['canonical_pregame', 'stored_closing_market', 'legacy_pregame'])
            ->select(['id', 'pregame'])->oldest('id')->first();
        $cached = $existing?->pregame;
        if (is_array($cached) && is_array($cached['kickoff_identity'] ?? null)
            && array_key_exists('sport_event_id', $cached['kickoff_identity'])
            && in_array($cached['source'] ?? null, ['canonical_pregame', 'stored_closing_market', 'legacy_pregame'], true)
            && data_get($cached, 'kickoff_identity.sport_event_id') === $identity['sport_event_id']
            && data_get($cached, 'kickoff_identity.binding_sha256') === $identity['binding_sha256']
            && data_get($cached, 'kickoff_identity.game_id') === $identity['game_id']
            && data_get($cached, 'kickoff_identity.espn_event_id') === $identity['espn_event_id']
            && data_get($cached, 'kickoff_identity.starts_at_utc') === $identity['starts_at_utc']) {

            if ($cached['source'] !== 'canonical_pregame' || CanonicalPrediction::query()
                ->whereKey($cached['canonical_prediction_id'] ?? null)->where('sport', 'cfb')
                ->where('sport_event_id', $game->sport_event_id)->whereIn('publication_state', ['published', 'superseded'])
                ->withUsableCalculationRelease()->exists()) {
                return $cached;
            }

        }
        $base = ['baseline_contract' => 'canonical-or-closing-v2', 'kickoff_identity' => $identity, 'prediction_id' => null,
            'canonical_prediction_id' => null, 'spread' => null, 'total' => null,
            'home_win_probability' => null, 'model_version' => null, 'source' => 'unavailable',
            'captured_at' => now()->toIso8601String()];
        if ($kickoff === null) {
            return [...$base, 'kickoff_status' => CfbGameStart::status($game)];
        }
        $prediction = CanonicalPrediction::where('sport', 'cfb')->where('sport_event_id', $game->sport_event_id)
            ->where('phase', 'pregame')->where('publication_state', 'published')
            ->withUsableCalculationRelease()
            ->where('generated_at', '<', $kickoff)->where('published_at', '<', $kickoff)
            ->where('created_at', '<', $kickoff)->with('markets')->latest('generated_at')->first();
        $base['canonical_prediction_id'] = $prediction?->id;
        if ($prediction && data_get($prediction->output_metadata, 'input_quality.qualified') === true) {
            $spread = $prediction->markets->first(fn ($m) => $m->market_type === 'spread' && $m->selection === 'home')?->projected_line;
            $total = $prediction->markets->first(fn ($m) => $m->market_type === 'total' && $m->selection === 'combined')?->projected_line;
            if (is_numeric($spread) && is_numeric($total) && $total >= abs($spread)) {
                return [...$base, 'source' => 'canonical_pregame', 'spread' => -(float) $spread, 'total' => (float) $total,
                    'model_version' => $prediction->model_version, 'generated_at' => $prediction->generated_at->toIso8601String(),
                    'home_win_probability' => $prediction->markets->first(fn ($m) => $m->market_type === 'moneyline' && $m->selection === 'home')?->probability];
            }
        }
        // An explicit market prior permits live tracking for missing team/QB data.
        // It is never represented as an independent pregame model prediction.
        $quotes = app(CfbStoredPregameQuote::class);
        $spread = $quotes->latest($game->id, 'spreads', 'home', $kickoff);
        $total = $quotes->latest($game->id, 'totals', 'over', $kickoff);
        if ($spread && $total && is_numeric($spread->line) && is_numeric($total->line) && $total->line >= abs($spread->line)) {
            return [...$base, 'source' => 'stored_closing_market', 'spread' => -(float) $spread->line,
                'total' => (float) $total->line, 'model_version' => 'closing-market-prior-v1',
                'quote_ids' => ['spread' => $spread->id, 'total' => $total->id],
                'risk_flags' => data_get($prediction?->output_metadata, 'input_quality.risk_flags', ['missing_canonical_pregame']),
                'home_win_probability' => 1 / (1 + exp((float) $spread->line / 6))];
        }
        // Compatibility only for games not yet linked to the canonical event catalog.
        $context = ! $game->sport_event_id ? app(PredictionDeliverySource::class)->forGame($game, 'cfb') : null;
        $legacy = $context?->source;
        if ($legacy && $legacy->updated_at->lt($kickoff)) {
            return [...$base, 'prediction_id' => $legacy->getKey(), 'source' => 'legacy_pregame', 'spread' => $legacy->predicted_spread !== null ? (float) $legacy->predicted_spread : null,
                'total' => $legacy->predicted_total !== null ? (float) $legacy->predicted_total : null,
                'home_win_probability' => $legacy->win_probability !== null ? (float) $legacy->win_probability : null,
                'model_version' => $legacy->model_version];
        }

        return $base;
    }

    public function record(Game $game, array $baseline, ?array $projection, string $status, string $source = 'scoreboard', array $markets = [], array $props = [], ?CarbonInterface $observedAt = null): LivePredictionSnapshot
    {
        $state = ['status' => $game->status, 'period' => $game->period, 'clock' => $game->game_clock,
            'home_score' => $game->home_score, 'away_score' => $game->away_score, 'overtime' => $game->overtime_state];
        $hash = hash('sha256', json_encode([$game->id, now()->format('Y-m-d H:i'), $state, $baseline, $projection, $status, $source, $markets, $props]));

        return LivePredictionSnapshot::firstOrCreate(['state_hash' => $hash], [
            'game_id' => $game->id, 'prediction_id' => $baseline['prediction_id'], 'source' => $source,
            'pregame' => $baseline, 'state' => $state, 'projection' => $projection, 'markets' => $markets, 'props' => $props,
            'status' => $status, 'observed_at' => $observedAt ?? now(),
        ]);
    }
}
