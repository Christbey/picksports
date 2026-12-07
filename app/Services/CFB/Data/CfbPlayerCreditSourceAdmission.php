<?php

namespace App\Services\CFB\Data;

use App\Models\CFB\Game;
use App\Services\CFB\Data\PlayerCredit\Inspection;
use App\Support\CFB\CfbGameStart;
use RuntimeException;

/** Reviewed source interpretation is authority only for the enumerated effective fields. */
final class CfbPlayerCreditSourceAdmission
{
    public function reviewed(Game $game): bool
    {
        return config('cfb_player_credit_source_admission.review_status') === 'reviewed'
            && is_array(config('cfb_player_credit_source_admission.cases.'.$game->espn_event_id));
    }

    public function verify(Game $game, array $proposal): array
    {
        $this->need($this->reviewed($game), 'Source admission independent review is pending.');
        $policy = config('cfb_player_credit_source_admission.cases.'.$game->espn_event_id);
        $this->need($policy['schema'] === 'cfb-player-credit-source-admission-v1' && $policy['review_reference'] !== ''
            && $policy['packet_sha256'] === $proposal['packet_sha256'] && $policy['official_sha256'] === $proposal['official_sha256']
            && $policy['resolved_gaps'] === $proposal['source_gaps'], 'Source admission evidence pins or bounded gap criteria differ.');
        $binding = $policy['event_binding'];
        $game->load(['homeTeam', 'awayTeam']);
        foreach (['season', 'home_team_id', 'away_team_id', 'home_score', 'away_score'] as $field) {
            $this->need((int) $game->{$field} === $binding[$field], 'Source admission event binding differs.');
        }
        $this->need((string) $game->espn_event_id === $binding['event_id'] && (string) $game->homeTeam->espn_id === $binding['home_espn_id']
            && (string) $game->awayTeam->espn_id === $binding['away_espn_id'] && $game->venue_city === $binding['venue_city']
            && $game->venue_state === $binding['venue_state'] && $game->status === 'STATUS_FINAL'
            && substr((string) $game->getRawOriginal('game_date'), 0, 10) === $binding['game_date']
            && $game->game_time === $binding['game_time'], 'Source admission provider sides, venue or calendar differs.');
        $clock = CfbGameStart::for($game);
        $this->need($clock !== null && $clock->format('Y-m-d\TH:i:s\Z') === $binding['provider_kickoff_utc']
            && $binding['kickoff_policy'] === 'unique_matchup_final_venue_and_calendar_window_not_exact_actual_kickoff'
            && $binding['official_kickoff_timezone'] === 'not_stated', 'Source admission qualified provider kickoff differs.');
        $window = $binding['matchup_window'];
        $this->need(count($window) === 2 && $window[0] <= $binding['official_local_date'] && $binding['official_local_date'] <= $window[1]
            && $window[0] <= $binding['game_date'] && $binding['game_date'] <= $window[1], 'Source admission explicit calendar window differs.');
        $owners = Game::on($game->getConnectionName())->where('season', $game->season)->where('home_team_id', $game->home_team_id)
            ->where('away_team_id', $game->away_team_id)->whereDate('game_date', '>=', $window[0])->whereDate('game_date', '<=', $window[1])->limit(3)->pluck('id')->all();
        $this->need($owners === [$game->id], 'Source admission matchup calendar owner is not unique.');
        $correspondence = $policy['correspondence'];
        $this->need($correspondence['relation'] === 'bounded_geometry_not_exact_clock' && $correspondence['aggregate_causality'] === 'not_established'
            && $correspondence['provider_clock'] !== $correspondence['official_clock'] && $correspondence['discrepancies'] !== [], 'Source discrepancy limits must remain explicit.');
        foreach ($proposal['operations'] as $operation) {
            $key = $operation['player_id'].':'.$operation['field'];
            $original = app(Inspection::class)->originalCheck($game, $operation['superseded_check_id']);
            $oldValue = app(Inspection::class)->observation($original['payload'], $operation['provider_athlete_id'], $operation['field'], (string) $game->homeTeam->espn_id);
            $this->need($oldValue !== null && (string) $oldValue === (string) $operation['before'], 'Reviewed original field observation differs.');
            $this->need(($policy['original_source_sha256_by_field'][$key] ?? null) === $original['source_sha256']
                && in_array($operation['primary_reference']['page'], $policy['official_pages'], true)
                && $operation['primary_reference']['credited_player_id'] === $correspondence['credited_player_id'], 'Source admission original field or positive primary locator differs.');
        }

        return $policy;
    }

    private function need(bool $value, string $reason): void
    {
        if (! $value) {
            throw new RuntimeException($reason);
        }
    }
}
