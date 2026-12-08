<?php

namespace App\Actions\ESPN\CBB;

use App\Actions\ESPN\AbstractSummaryUpdatingSyncGameDetails;
use App\Models\CBB\Game;
use App\Services\CBB\CbbDataQuality;
use App\Services\CBB\Data\CbbOfficialPeriodCorrection;
use App\Services\CBB\Data\CbbPublishedScorebook;
use App\Services\ESPN\CBB\EspnService;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use Throwable;

class SyncGameDetails extends AbstractSummaryUpdatingSyncGameDetails
{
    protected const GAME_MODEL_CLASS = Game::class;

    public function __construct(EspnService $espnService, SyncPlayerStats $syncPlayerStats, SyncTeamStats $syncTeamStats, SyncPlays $syncPlays)
    {
        parent::__construct($espnService, $syncPlayerStats, $syncTeamStats, $syncPlays);
    }

    private ?array $periodObservation = null;

    protected function prepareGameUpdate(array $gameData, Model $game): void
    {
        $this->periodObservation = $game instanceof Game ? app(CbbOfficialPeriodCorrection::class)->prepareSummary($game, $gameData) : null;
    }

    protected function filterSummaryAttributes(array $updates, array $gameData, Model $game): array
    {
        if (! $game instanceof Game) {
            return $updates;
        }
        // Validate the actual incoming source before preserving any stored metadata.
        $updates = app(CbbOfficialPeriodCorrection::class)->filterSummary($game, $gameData, $updates, $this->periodObservation);
        if ($game->status === 'STATUS_FINAL' && $game->getRawOriginal('period') !== null
            && data_get($gameData, 'header.competitions.0.status.period') === null) {
            $updates['period'] = $game->period;
        }

        return $updates;
    }

    public function execute(string $eventId): array
    {
        $this->periodObservation = null;
        $game = Game::query()->where('espn_event_id', $eventId)->first();
        if ($game === null || ! ctype_digit($eventId)) {
            throw new RuntimeException('CBB details require a real stored ESPN event.');
        }
        $game->update(['details_attempted_at' => now(), 'details_status' => 'running']);
        try {
            $result = parent::execute($eventId);
            $game->refresh();
            if (! ($result['game_updated'] ?? false)) {
                throw new RuntimeException('CBB summary response is unavailable.');
            }
            $teamAdmission = $this->syncTeamStats->admission();
            $result['team_totals_admission'] = $teamAdmission;
            $playAdmission = ($result['plays'] ?? 0) > 0 ? ['outcome' => 'processed', 'processed_rows' => $result['plays']] : ['outcome' => 'refused'];
            if (($result['plays'] ?? 0) < 1 && app(CbbPublishedScorebook::class)->hasRegistration($game)) {
                $playAdmission = $this->syncPlays->admission();
            }
            $result['play_admission'] = $playAdmission;
            $retainedScorebook = ($playAdmission['outcome'] ?? null) === 'qualified_retained'
                && ($playAdmission['provider'] ?? null) === 'school_official'
                && ($playAdmission['capabilities']['published_ledger'] ?? false) === true;

            if ($game->status === 'STATUS_FINAL' && ((! in_array($teamAdmission['outcome'], ['applied', 'qualified_retained'], true))
                || (($result['plays'] ?? 0) < 1 && ! $retainedScorebook) || ($result['player_stats'] ?? 0) < 1)) {
                throw new RuntimeException('CBB detail stage refused; stored rows cannot certify the current attempt.');
            }
            if ($game->status === 'STATUS_FINAL' && ($teamAdmission['period_conflict']['resolved'] ?? true) === false) {
                throw new RuntimeException('CBB primary period allocation remains held for separate reviewed correction.');
            }
            if ($game->status === 'STATUS_FINAL' && (app(CbbDataQuality::class)->boxScoreIssues($game, $game->teamStats()->get()) !== []
                || $game->playerStats()->count() === 0)) {
                throw new RuntimeException('CBB final details are incomplete.');
            }
            $game->update(['details_completed_at' => now(), 'details_status' => 'complete']);

            return $result;
        } catch (Throwable $exception) {
            $game->update(['details_status' => 'failed']);

            throw $exception;
        }
    }
}
