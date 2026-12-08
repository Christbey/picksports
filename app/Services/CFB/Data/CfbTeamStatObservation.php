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
        foreach (['home', 'away'] as $side) {
            $this->need(collect($cohort)->firstWhere('team_id', $game->{$side.'_team_id'})['team_type'] === $side, 'Stored team side differs.');
        }
        $projection = $this->projectPayload($payload, app(CfbSourceAssessmentRecorder::class)->context($game),
            ['home' => (string) $game->homeTeam->espn_id, 'away' => (string) $game->awayTeam->espn_id]);
        $this->need($this->inspection->rawHead($game)?->id === $head->id && $cohort === $this->inspection->teamCohort($game), 'Team observation drift.');
        $document = ['schema' => 'cfb-independent-team-projection-v1', 'context' => CfbOfficialPlayerCreditRepair::semanticContext($game->getRawOriginal()),
            'raw' => array_diff_key($raw, ['payload' => true]), 'raw_head_receipt_id' => $head->id, 'projection' => $projection, 'team_cohort' => $cohort,
            'authority_limit' => 'team_only_not_raw_boxscore_not_player_credit'];

        return $document;
    }

    /** Pure team facts only; callers authenticate source/context independently. */
    public function projectPayload(array $payload, array $context, array $providers): array
    {
        $this->need(isset($providers['home'], $providers['away']) && $providers['home'] !== '' && $providers['away'] !== '' && $providers['home'] !== $providers['away'], 'Distinct source team identities required.');
        $this->need((string) data_get($payload, 'header.id') === (string) $context['espn_event_id']
            && (int) data_get($payload, 'header.season.year') === (int) $context['season']
            && data_get($payload, 'header.competitions.0.status.type.name') === 'STATUS_FINAL' && $context['status'] === 'STATUS_FINAL', 'Final source event/season differs.');
        $sections = data_get($payload, 'boxscore.teams');
        $competitors = data_get($payload, 'header.competitions.0.competitors');
        $this->need(is_array($sections) && count($sections) === 2 && is_array($competitors) && count($competitors) === 2, 'Two observed teams and sides required.');
        $projection = [];
        foreach (['home', 'away'] as $side) {
            $id = (int) $context[$side.'_team_id'];
            $matches = collect($sections)->filter(fn ($row) => (string) data_get($row, 'team.id') === $providers[$side]);
            $sides = collect($competitors)->where('homeAway', $side);
            $this->need($matches->count() === 1 && $sides->count() === 1 && (string) data_get($sides->first(), 'team.id') === $providers[$side]
                && (string) data_get($sides->first(), 'score') === (string) $context[$side.'_score'], 'Team side/final differs.');
            $stats = app(CfbTeamStatProjection::class)->parse($matches->first()['statistics'] ?? [], $payload, $providers[$side], $providers[$side === 'home' ? 'away' : 'home']);
            foreach (CfbPlayerCreditTeamAdmission::MAP as $field => $key) {
                $projection[$id][$field] = $stats[$key] ?? null;
            }
            foreach (['total_yards', 'passing_yards', 'rushing_yards'] as $field) {
                $this->need(is_int($projection[$id][$field]), 'Required typed yard observation missing.');
            }
            $this->need($projection[$id]['total_yards'] === $projection[$id]['passing_yards'] + $projection[$id]['rushing_yards'], 'Raw team yards do not reconcile.');
        }

        return $projection;
    }

    private function need(bool $ok, string $reason): void
    {
        if (! $ok) {
            throw new RuntimeException($reason);
        }
    }
}
