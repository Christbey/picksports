<?php

namespace App\Actions\ESPN\CFB;

use App\Actions\CFB\UpdateLivePrediction;
use App\Actions\ESPN\AbstractSummaryUpdatingSyncGameDetails;
use App\Actions\GradePlayerProps;
use App\Models\CFB\Game;
use App\Models\CFB\GameDataCheck;
use App\Services\CFB\Data\CfbGameDataValidator;
use App\Services\CFB\Data\CfbPlayerCreditTeamAdmission;
use App\Services\CFB\Data\CfbSourceRevision;
use App\Services\CFB\Elo\CfbGameProducerCoordinator;
use App\Services\ESPN\CFB\EspnService;
use App\Services\GameFinalizationDispatcher;
use App\Support\CFB\CfbGameStart;
use App\Support\SportsViewCache;
use Illuminate\Support\Facades\DB;

class SyncGameDetails extends AbstractSummaryUpdatingSyncGameDetails
{
    protected const GAME_MODEL_CLASS = Game::class;

    public function __construct(EspnService $espnService, SyncPlayerStats $syncPlayerStats, SyncTeamStats $syncTeamStats, SyncPlays $syncPlays)
    {
        parent::__construct($espnService, $syncPlayerStats, $syncTeamStats, $syncPlays);
    }

    public function execute(string $eventId): array
    {
        $game = Game::where('espn_event_id', $eventId)->first();
        $empty = ['plays' => 0, 'player_stats' => 0, 'team_stats' => 0, 'game_updated' => false];
        if (! $game) {
            return $empty;
        }
        app(CfbGameProducerCoordinator::class)->preflight();
        if (! ($payload = $this->espnService->getGame($eventId))) {
            return $empty;
        }
        $result = $empty;
        $previousStatus = null;
        app(CfbGameProducerCoordinator::class)->mutateAndSync($game, $payload, 'details_summary', function (Game $locked) use ($payload, &$result, &$previousStatus): void {
            $previousStatus = (string) $locked->status;
            $result['game_updated'] = $this->updateGame($payload, $locked);
            if ((string) data_get($payload, 'header.id') === (string) $locked->espn_event_id
                && (int) data_get($payload, 'header.season.year') === (int) $locked->season) {
                $locked->fill(CfbGameStart::attributes(data_get($payload, 'header.competitions.0.date'),
                    data_get($payload, 'header.competitions.0', []), 'espn_verified_summary', (string) $locked->espn_event_id))->saveQuietly();
            }
        });
        $game = $game->fresh();
        $game->getConnection()->afterCommit(fn () => app(GameFinalizationDispatcher::class)->dispatchIfFinalizedTransition($game, $previousStatus));
        $validation = app(CfbGameDataValidator::class)->boxscore($payload, $game);
        $check = app(CfbSourceRevision::class)->record($game, 'boxscore', $payload, $validation);
        $playObservation = null;
        $playAcquisitionFailed = false;
        try {
            $playObservation = $this->syncPlays->observe($eventId);
            $playAcquisitionFailed = $playObservation === null;
        } catch (\Throwable) {
            // Boxscore admission still runs; a player guard refusal remains primary.
            $playAcquisitionFailed = true;
        }
        if ($validation['state'] === 'complete' && $check->state === 'complete' && ! $check->isCurrentAccepted()) {
            $counts = DB::transaction(function () use ($payload, $game, $check) {
                $game = Game::whereKey($game->id)->lockForUpdate()->firstOrFail();
                $game->load(['homeTeam', 'awayTeam']);
                $validation = app(CfbGameDataValidator::class)->boxscore($payload, $game);
                $check = app(CfbSourceRevision::class)->record($game, 'boxscore', $payload, $validation);
                if ($validation['state'] !== 'complete' || $check->state !== 'complete') {
                    return ['player_stats' => 0, 'team_stats' => 0];
                }
                if ($check->isCurrentAccepted()) {
                    return ['player_stats' => 0, 'team_stats' => 0];
                }

                return $this->admitBoxscoreProjection($payload, $game, $check);
            });
            $result = [...$result, ...$counts];
        }
        if ($playAcquisitionFailed) {
            throw new \RuntimeException('CFB plays acquisition failed; boxscore processing completed without certifying play completeness.');
        }
        $result['plays'] = $this->syncPlays->apply($playObservation);
        $game = Game::where('espn_event_id', $eventId)->first();
        if ($game?->status === 'STATUS_FINAL' && $result['player_stats'] > 0) {
            $grading = app(GradePlayerProps::class)->executeForGame('americanfootball_ncaaf', $game->id);
            if ($grading['graded'] > 0) {
                app(SportsViewCache::class)->bustSegment(SportsViewCache::SEGMENT_PLAYER_PROPS_PAGE);
            }
        }

        if ($game && ($game->liveSnapshots()->exists() || in_array($game->status, ['STATUS_IN_PROGRESS', 'STATUS_HALFTIME', 'STATUS_END_PERIOD'], true))) {
            app(UpdateLivePrediction::class)->execute($game);
        }

        return $result;
    }

    /** Caller owns the Game transaction; retained stages never impersonate fresh row writes. */
    protected function admitBoxscoreProjection(array $payload, Game $game, GameDataCheck $check): array
    {
        if ($game->getConnection()->transactionLevel() < 1) {
            throw new \LogicException('Boxscore admission requires its Game transaction.');
        }
        $counts = ['player_stats' => $this->syncPlayerStats->execute($payload, $game), 'team_stats' => 0];
        $effective = $counts['player_stats'] === 0 ? $this->syncPlayerStats->effectiveAdmission() : null;
        $playerRetained = ($effective['outcome'] ?? null) === 'qualified_retained' && ($effective['raw_accepted'] ?? true) === false;
        $teamRetained = false;
        if ($playerRetained) {
            $team = app(CfbPlayerCreditTeamAdmission::class)->currentProof($game);
            $teamRetained = $team !== null && hash_equals($team['raw_source_sha256'], $check->source_hash);
            if (! $teamRetained) {
                throw new \DomainException('Effective CFB recurrence requires independently admitted current team observations.');
            }
            $counts['team_admission'] = ['outcome' => 'qualified_retained', 'rows_written' => 0, 'receipt_id' => $team['receipt_id'], 'raw_accepted' => false];
        } else {
            $counts['team_stats'] = $this->syncTeamStats->execute($payload, $game);
        }
        if (($counts['player_stats'] < 1 && ! $playerRetained) || ($counts['team_stats'] !== 2 && ! $teamRetained)) {
            $reason = $counts['player_stats'] < 1 ? $this->syncPlayerStats->replacementRefusalReason() : null;
            if (! in_array($reason, SyncPlayerStats::REPLACEMENT_REFUSAL_REASONS, true)) {
                $reason = $counts['player_stats'] < 1 ? 'player_projection_not_written' : 'team_projection_not_written';
            }
            $sourceHash = preg_match('/\A[a-f0-9]{64}\z/', (string) $check->source_hash) === 1 ? $check->source_hash : null;
            throw new \DomainException('Complete CFB replacement was not admitted. '.json_encode([
                'reason' => $reason, 'game_id' => (int) $game->id, 'source_hash' => $sourceHash,
            ], JSON_THROW_ON_ERROR));
        }
        if ($playerRetained) {
            // Effective field admission does not certify the raw ESPN projection.
            $counts['player_admission'] = $effective;
        } else {
            $check->update(['accepted_at' => now()]);
        }

        return $counts;
    }
}
