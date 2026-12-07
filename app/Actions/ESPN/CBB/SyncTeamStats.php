<?php

namespace App\Actions\ESPN\CBB;

use App\Actions\ESPN\AbstractBasketballSyncTeamStats;
use App\Models\CBB\Game;
use App\Models\CBB\Team;
use App\Models\CBB\TeamStat;
use App\Services\CBB\CbbDataQuality;
use App\Services\CBB\Data\CbbOfficialTeamTotals;
use App\Services\CBB\Data\CbbTeamTotalsAdmission;
use App\Services\CBB\TeamScoringCredit;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

class SyncTeamStats extends AbstractBasketballSyncTeamStats
{
    protected const TEAM_MODEL_CLASS = Team::class;

    protected const TEAM_STAT_MODEL_CLASS = TeamStat::class;

    protected const TEAM_TYPE_MODE = 'compare_game_team';

    private array $lastAdmission = ['outcome' => 'refused', 'reason' => 'no_candidate', 'rows_written' => 0];

    public function admission(): array
    {
        return $this->lastAdmission;
    }

    public function execute(array $gameData, Model $game): int
    {
        $this->lastAdmission = ['outcome' => 'refused', 'reason' => 'no_candidate', 'rows_written' => 0];
        if ($game instanceof Game && data_get($gameData, 'header.id') !== null && (string) data_get($gameData, 'header.id') !== (string) $game->espn_event_id) {
            $this->lastAdmission['reason'] = 'event_owner_mismatch';

            return 0;
        }
        if (empty($gameData['boxscore']['teams'])) {
            return 0;
        }
        if ($game->status !== 'STATUS_FINAL' && collect($gameData['boxscore']['teams'])->every(fn (array $team): bool => empty($team['statistics']))) {
            return 0;
        }

        if ($game instanceof Game && $game->status === 'STATUS_FINAL') {
            foreach ($gameData['boxscore']['teams'] as &$section) {
                $team = Team::where('espn_id', data_get($section, 'team.id'))->first();
                if ($team === null) {
                    continue;
                }
                $stats = $this->parseTeamStats($section['statistics'] ?? []);
                $shootingPoints = 2 * ($stats['fieldGoalsMade'] ?? 0) + ($stats['threePointFieldGoalsMade'] ?? 0) + ($stats['freeThrowsMade'] ?? 0);
                $final = $team->id === $game->home_team_id ? $game->home_score : $game->away_score;
                $credit = $shootingPoints !== $final ? app(TeamScoringCredit::class)->points($game, (int) $team->id) : 0;
                if ($credit > 0 && ! array_key_exists('points', $stats) && $shootingPoints + $credit === $final) {
                    $section['statistics'][] = ['name' => 'points', 'displayValue' => (string) $final];
                }
            }
            unset($section);
        }

        return $game->getConnection()->transaction(function () use ($gameData, $game): int {
            $game = $game->newQuery()->whereKey($game->id)->lockForUpdate()->firstOrFail();
            $proof = null;
            $periodConflict = null;
            if ($game instanceof Game) {
                $admission = app(CbbTeamTotalsAdmission::class);
                $official = app(CbbOfficialTeamTotals::class);
                $periodConflict = $official->periodConflict($game);
                if ($admission->ownedEmptyPair($gameData, $game) && $official->configured($game)) {
                    $this->lastAdmission['reason'] = 'primary_qualification_refused';
                    $proof = $official->qualified($game);
                    if ($proof !== null) {
                        $this->lastAdmission = $proof;

                        return 0;
                    }
                }
                $candidate = $admission->candidateRows($gameData, $game, fn (array $stats) => $this->parseTeamStats($stats));
                if ($candidate === null) {
                    $this->lastAdmission['reason'] = 'malformed_or_partial_candidate';
                    if ($game->status === 'STATUS_FINAL') {
                        throw new RuntimeException('Rejected incomplete CBB team totals: malformed or partial candidate.');
                    }

                    return 0;
                }
                if (! $admission->preserves($game, $candidate)) {
                    $this->lastAdmission['reason'] = 'observed_fields_missing';
                    if ($game->status === 'STATUS_FINAL') {
                        throw new RuntimeException('Rejected CBB team totals: observed fields would be lost.');
                    }

                    return 0;
                }
                if ($official->configured($game) && $official->hasRegistration($game)) {
                    $this->lastAdmission['reason'] = 'primary_qualification_refused';
                    $proof = $official->qualified($game);
                    if ($proof === null) {
                        throw new RuntimeException('Existing primary qualification no longer verifies.');
                    }
                    foreach ($proof['core_rows'] ?? $official->document($game)['rows'] as $expected) {
                        foreach (CbbOfficialTeamTotals::FIELDS as $field) {
                            if (($candidate[$expected['team_id']][$field] ?? null) !== $expected[$field]) {
                                $this->lastAdmission['reason'] = 'primary_observation_conflict';
                                throw new RuntimeException('ESPN team totals conflict with reviewed primary observations.');
                            }
                        }
                    }
                }
            }
            $count = parent::execute($gameData, $game);
            if ($game instanceof Game && $game->status === 'STATUS_FINAL') {
                $issues = app(CbbDataQuality::class)->boxScoreIssues($game, $game->teamStats()->get());
                if ($issues !== []) {
                    $this->lastAdmission['reason'] = 'candidate_quality_refused';
                    throw new RuntimeException('Rejected incomplete CBB box score: '.implode(', ', $issues));
                }
            }

            if ($count > 0) {
                $this->lastAdmission = ['outcome' => 'applied', 'provider' => 'espn', 'rows_written' => $count, ...($periodConflict !== null ? ['period_conflict' => $periodConflict] : []), ...($proof !== null ? ['qualification_sha256' => $proof['qualification_sha256']] : [])];
            }

            return $count;
        });
    }

    protected function calculatePossessions(array $stats): ?float
    {
        foreach (['fieldGoalsAttempted', 'offensiveRebounds', 'turnovers', 'freeThrowsAttempted'] as $field) {
            if (! isset($stats[$field]) || ! is_numeric($stats[$field])) {
                return null;
            }
        }
        $fga = $stats['fieldGoalsAttempted'];
        $oreb = $stats['offensiveRebounds'];
        $turnovers = $stats['turnovers'];
        $fta = $stats['freeThrowsAttempted'];

        return $fga - $oreb + $turnovers + ((float) config('cbb.metrics.possession_coefficient', 0.4) * $fta);
    }
}
