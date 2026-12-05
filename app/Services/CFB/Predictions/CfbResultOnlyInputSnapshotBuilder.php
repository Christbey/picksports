<?php

namespace App\Services\CFB\Predictions;

use App\Application\Predictions\Data\CalculationReleaseData;
use App\Application\Predictions\Data\EventInputSnapshotData;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\Game;
use App\Models\ModelArtifact;
use App\Models\SportEvent;
use App\Services\CFB\Elo\CfbCurrentReleaseAuthority;
use App\Services\CFB\Elo\CfbEloProfileRouter;
use App\Services\CFB\Elo\CfbEloSourceFence;
use App\Services\CFB\Ratings\ResultRatingEvidence;
use App\Services\CFB\Ratings\ResultRatingModel;
use App\Services\CFB\Signals\CfbFrozenSignalEvidence;
use App\Services\Predictions\CalculationReleaseSelector;
use App\Support\CFB\CfbGameStart;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** The already released result model consumes scores, never unreviewed Elo or team metrics. */
final class CfbResultOnlyInputSnapshotBuilder
{
    public function supports(CalculationReleaseData $release): bool
    {
        $compatible = $release->semanticVersion === '1.11.0'
            && data_get($release->configuration, 'independent_result_rating.enabled') === true
            && data_get($release->configuration, 'inputs.sample_aware_context') === true
            && app(CfbEloProfileRouter::class)->isPreIntegrityRelease([
                'sport' => $release->sport, 'phase' => $release->phase,
                'calculator_name' => $release->calculatorName, 'semantic_version' => $release->semanticVersion,
                'configuration' => $release->configuration, 'configuration_hash' => $release->configurationHash,
                'metadata' => $release->metadata,
            ], $release->configurationHash);
        if (! $compatible) {
            return false;
        }
        $artifact = $this->selectedArtifact($release);

        return $artifact === null || $artifact->status !== 'promoted'
            || data_get($artifact->promotion_decision, 'forecast_allowed') !== true;
    }

    private function selectedArtifact(CalculationReleaseData $release, bool $lock = false): ?ModelArtifact
    {
        $id = data_get($release->configuration, 'scoring_challenger.artifact_id');
        if (! is_string($id) || $id === '') {
            return null;
        }

        return ModelArtifact::whereKey($id)->where('sport', 'cfb')->where('model_type', 'cfb_possession')
            ->where('created_at', '<=', now())->when($lock, fn ($query) => $query->lockForUpdate())->first();
    }

    public function build(SportEvent $event, CalculationReleaseData $release): EventInputSnapshotData
    {
        if (! $this->supports($release) || $event->getConnection() !== DB::connection()
            || DB::connection()->transactionLevel() !== 0 || DB::connection()->getPdo()->inTransaction()) {
            throw new EloAdmissionRefused('cfb_result_only_requires_supported_standalone_capture', [], []);
        }

        return app(CfbCurrentReleaseAuthority::class)->runLegacy(function () use ($event, $release): EventInputSnapshotData {
            $connection = DB::connection();
            $pdo = $connection->getPdo();
            $lockedEvent = SportEvent::whereKey($event->id)->lockForUpdate()->firstOrFail();
            $current = app(CalculationReleaseSelector::class)->select($lockedEvent, 'pregame');
            if ($current->public_id !== $release->publicId || $current->configuration_hash !== $release->configurationHash) {
                throw new EloAdmissionRefused('cfb_result_only_release_changed', [], []);
            }
            // Preserve Event -> complete Game predicate -> Teams/affiliations ordering and ownership.
            $world = app(CfbEloSourceFence::class)->lock($connection);
            $artifact = $this->selectedArtifact($release, true);
            if ($artifact?->status === 'promoted' && data_get($artifact->promotion_decision, 'forecast_allowed') === true) {
                throw new EloAdmissionRefused('cfb_result_only_promoted_challenger_requires_review', [], []);
            }
            $game = Game::where('sport_event_id', $lockedEvent->id)->firstOrFail();
            $cutoff = CfbGameStart::for($game)?->setTimezone((string) config('app.timezone', 'UTC'));
            $capturedAt = CarbonImmutable::now();
            if ($lockedEvent->sport !== 'cfb' || $game->season !== $lockedEvent->season
                || ! in_array($game->status, ['STATUS_SCHEDULED', 'STATUS_PRE_GAME', 'STATUS_DELAYED'], true)
                || ! in_array($lockedEvent->status, ['STATUS_SCHEDULED', 'STATUS_PRE_GAME', 'STATUS_DELAYED'], true)
                || $cutoff === null || ! $cutoff->gt($capturedAt)
                || ! $lockedEvent->starts_at?->equalTo($cutoff)
                || $event->getRawOriginal() !== $lockedEvent->getRawOriginal()) {
                throw new EloAdmissionRefused('cfb_result_only_requires_current_verified_pregame', [], []);
            }
            $evidence = app(ResultRatingEvidence::class)->forGame($game, $capturedAt, $cutoff);
            if (! ResultRatingModel::usableEvidence($evidence)) {
                throw new EloAdmissionRefused('cfb_result_only_completed_results_unavailable', [], []);
            }
            $inputs = ['event' => ['sport_event_id' => $lockedEvent->public_id, 'game_id' => $game->id,
                'season' => (int) $game->season, 'season_type' => (string) $game->season_type,
                'starts_at' => $cutoff->toIso8601String(), 'neutral_site' => (bool) $lockedEvent->neutral_site],
                'require_versioned_elo' => true, 'require_availability_coverage' => true,
                'core_forecast_only' => true, 'independent_result_rating' => $evidence,
                'scoring_challenger' => ['state' => $artifact === null ? 'unavailable' : 'shadow_only',
                    'artifact_id' => data_get($release->configuration, 'scoring_challenger.artifact_id'),
                    'promoted' => false, 'reason' => 'not_promoted_for_forecast_recovery']];
            foreach (['home', 'away'] as $side) {
                $team = $world['teams']->get($game->{$side.'_team_id'});
                if ($team === null) {
                    throw new EloAdmissionRefused('cfb_result_only_participant_unavailable', [], []);
                }
                $inputs[$side] = ['team_id' => (int) $team->id, 'name' => $team->school,
                    // A neutral placeholder for the discarded baseline, never a stored team rating.
                    'elo' => (float) data_get($release->configuration, 'elo.default', 1500),
                    'elo_evidence' => ['qualified' => false, 'status' => 'excluded_unreviewed_policy'],
                    'metrics' => [], 'injuries' => [],
                    'availability' => ['injury_coverage_complete' => false],
                    'quarterback_replacement' => ['status' => 'unavailable']];
            }
            $sourceTimes = ['completed_results' => $evidence['source_available_at'],
                'game' => $game->updated_at?->toIso8601String()];
            $latest = collect($sourceTimes)->filter()->map(fn ($date) => CarbonImmutable::parse($date))->max();
            if ($latest === null || $latest->gt($capturedAt) || DB::connection() !== $connection
                || $connection->getRawPdo() !== $pdo || $connection->transactionLevel() !== 1 || ! $pdo->inTransaction()) {
                throw new EloAdmissionRefused('cfb_result_only_capture_changed', [], []);
            }
            // A pinned artifact remains exact, even though the result baseline does not apply its weights.
            $signals = app(CfbFrozenSignalEvidence::class)->resolve($release->configuration, $capturedAt);
            if ($signals !== null) {
                $inputs['football_signal_evidence'] = $signals;
            }

            return new EventInputSnapshotData($release->inputSchemaVersion, $inputs, $capturedAt, $cutoff,
                $latest, $sourceTimes, 'verified', metadata: [
                    'builder' => self::class, 'point_in_time_policy' => 'captured_before_event_start',
                    'evidence_path' => 'independent_completed_results',
                    'source_input_hash' => $evidence['input_hash'],
                    'excluded_unversioned_inputs' => ['elo_history', 'team_metrics', 'market_blend', 'personnel_adjustments'],
                    'limitations' => ['Core score forecast only; personnel and play-derived adjustments are unavailable.',
                        'Result-model probabilities are not calibrated betting probabilities.'],
                ]);
        });
    }
}
