<?php

namespace App\Services\CFB\Data;

use App\Models\CFB\Game;
use App\Services\CFB\Data\PlayerCredit\Inspection;
use RuntimeException;

/** Read-only observations; this class never admits a stored projection or writes a source. */
final class CfbTeamStatObservation
{
    public function __construct(private readonly Inspection $inspection) {}

    public function observe(Game $game, int $rawCheckId): array
    {
        $game->load(['homeTeam', 'awayTeam']);
        $head = $this->inspection->rawHead($game);
        $this->need($head !== null && $head->raw_validator_version === CfbGameDataValidator::VERSION && $head->game_data_check_id === $rawCheckId
            && $game->status === 'STATUS_FINAL', 'Current final raw team owner required.');
        $raw = $this->inspection->check($game, $rawCheckId);
        $payload = $raw['payload'];
        $this->need(data_get($payload, 'header.competitions.0.status.type.name') === 'STATUS_FINAL', 'Final source team context required.');
        $sections = data_get($payload, 'boxscore.teams');
        $this->need(is_array($sections) && count($sections) === 2, 'Two observed team sections required.');
        $cohort = $this->inspection->teamCohort($game);
        $projection = [];
        foreach (['home', 'away'] as $side) {
            $team = $game->{$side.'Team'};
            $matches = collect($sections)->filter(fn ($r) => (string) data_get($r, 'team.id') === (string) $team->espn_id);
            $competitors = collect(data_get($payload, 'header.competitions.0.competitors', []))->where('homeAway', $side);
            $this->need($matches->count() === 1 && $competitors->count() === 1
                && (string) data_get($competitors->first(), 'team.id') === (string) $team->espn_id
                && (string) data_get($competitors->first(), 'score') === (string) $game->{$side.'_score'}, 'Team side/final differs.');
            $opponent = $game->{$side === 'home' ? 'awayTeam' : 'homeTeam'};
            $stats = app(CfbTeamStatProjection::class)->parse($matches->first()['statistics'] ?? [], $payload, (string) $team->espn_id, (string) $opponent->espn_id);
            $row = collect($cohort)->firstWhere('team_id', $team->id);
            $this->need(($row['team_type'] ?? null) === $side, 'Stored team side differs.');
            foreach (CfbPlayerCreditTeamAdmission::MAP as $field => $key) {
                $observed = $stats[$key] ?? null;
                $projection[$team->id][$field] = $observed;
            }
            foreach (['total_yards', 'passing_yards', 'rushing_yards'] as $required) {
                $this->need(is_numeric($projection[$team->id][$required]), 'Required raw team yard observation missing.');
            }
            $this->need($projection[$team->id]['total_yards'] === $projection[$team->id]['passing_yards'] + $projection[$team->id]['rushing_yards'], 'Raw team yards do not reconcile.');
        }
        $this->need($this->inspection->rawHead($game)?->id === $head->id && $cohort === $this->inspection->teamCohort($game), 'Team observation drift.');
        $document = ['schema' => 'cfb-independent-team-projection-v1', 'context' => CfbOfficialPlayerCreditRepair::semanticContext($game->getRawOriginal()),
            'raw' => array_diff_key($raw, ['payload' => true]), 'raw_head_receipt_id' => $head->id, 'projection' => $projection, 'team_cohort' => $cohort,
            'authority_limit' => 'team_only_not_raw_boxscore_not_player_credit'];

        return $document;
    }

    private function need(bool $ok, string $reason): void
    {
        if (! $ok) {
            throw new RuntimeException($reason);
        }
    }
}
