<?php

namespace App\Services\CFB\Predictions;

use App\Models\CFB\Game;
use App\Services\Api\V2\CanonicalSportPredictionQuery;
use App\Services\Sports\CfbGameCalendarRead;
use App\Services\Validation\CfbValidationCoverage;
use App\Support\CFB\CfbGameStart;
use Carbon\CarbonImmutable;
use LengthException;

final class CfbForecastCoverage
{
    public function report(int $season, int $days, int $maxAgeHours): array
    {
        $now = CarbonImmutable::now('America/Chicago');
        $end = $now->addDays($days);
        $calendar = app(CfbGameCalendarRead::class);
        $query = Game::where('season', $season)->whereIn('status', ['STATUS_SCHEDULED', 'STATUS_PRE_GAME', 'STATUS_DELAYED'])
            ->whereNotNull('home_team_id')->whereNotNull('away_team_id')
            ->whereDate('game_date', '>=', $now->subDay()->toDateString())
            ->whereDate('game_date', '<=', $end->utc()->toDateString());
        $query = $calendar->metadataCandidates($query, $now, $end);
        if ((clone $query)->count() > 200) {
            throw new LengthException('CFB forecast coverage capacity exceeded; no partial success is reported.');
        }
        $games = $calendar->withBoundedObservation($query->select(['id', 'sport_event_id', 'espn_event_id', 'season', 'season_type', 'postseason_round',
            'home_team_id', 'away_team_id', 'status', 'game_date', 'game_time', 'name']))
            ->with(['homeTeam', 'awayTeam', 'sportEvent'])->orderBy('game_date')->orderBy('game_time')->orderBy('id')->get()
            ->filter(fn ($game) => $game->homeTeam && $game->awayTeam
                && app(CfbValidationCoverage::class)->requiredTeamIds($game) !== []);
        $reader = app(CanonicalSportPredictionQuery::class)->queryForSport('cfb', ['season' => $season])
            ->whereIn('cfb_games.id', $games->modelKeys())->setEagerLoads([]);
        $ids = (clone $reader)->reorder()->select([])->selectRaw('MAX(predictions.id) AS id')
            ->groupBy('predictions.sport_event_id')->pluck('id');
        $predictions = $reader->whereIn('predictions.id', $ids)->select(['predictions.id', 'predictions.public_id',
            'predictions.sport_event_id', 'predictions.calculation_run_id', 'predictions.generated_at', 'predictions.published_at'])
            ->with(['markets:id,prediction_id,market_type,selection,projected_line',
                'calculationRun:id,event_input_snapshot_id',
                'calculationRun.inputSnapshot:id,captured_at,cutoff_at,pregame_safety_status'])
            ->get()->keyBy('sport_event_id');
        $rows = [];
        foreach ($games as $game) {
            $kickoff = CfbGameStart::for($game);
            $prediction = $predictions->get($game->sport_event_id);
            $snapshot = $prediction?->calculationRun?->inputSnapshot;
            $risks = [];
            if ($kickoff === null || ! $game->sportEvent?->starts_at?->equalTo($kickoff)
                || ! in_array($game->sportEvent?->status, ['STATUS_SCHEDULED', 'STATUS_PRE_GAME', 'STATUS_DELAYED'], true)) {
                $risks[] = 'unverified_kickoff';
            }
            if ($prediction === null) {
                $risks[] = 'missing_forecast';
            } else {
                if (! $prediction->generated_at || $prediction->generated_at->lt($now->subHours($maxAgeHours))
                    || ! $snapshot?->captured_at || $snapshot->captured_at->lt($now->subHours($maxAgeHours))) {
                    $risks[] = 'stale_forecast';
                }
                if ($prediction->generated_at?->gt($now) || $prediction->published_at?->gt($now)
                    || $snapshot?->captured_at?->gt($now)) {
                    $risks[] = 'future_dated_forecast';
                }
                if (! $snapshot || $snapshot->pregame_safety_status !== 'verified' || ! $kickoff
                    || ! $snapshot->cutoff_at?->equalTo($kickoff) || ! $snapshot->captured_at?->lt($kickoff)
                    || ! $prediction->published_at?->lt($kickoff)) {
                    $risks[] = 'unsafe_publication';
                }
                foreach (['spread', 'total'] as $market) {
                    if (! $prediction->markets->contains(fn ($row) => $row->market_type === $market
                        && is_numeric($row->projected_line) && is_finite((float) $row->projected_line))) {
                        $risks[] = 'incomplete_forecast';
                        break;
                    }
                }
            }
            $rows[] = ['game_id' => $game->id, 'name' => $game->name ?: $game->awayTeam->school.' at '.$game->homeTeam->school,
                'kickoff' => $kickoff?->setTimezone('America/Chicago')->toIso8601String(),
                'season_type' => $game->season_type, 'postseason_round' => $game->postseason_round,
                'prediction_id' => $prediction?->public_id, 'generated_at' => $prediction?->generated_at?->toIso8601String(),
                'risk_flags' => $risks];
        }
        $issues = array_values(array_filter($rows, fn ($row) => $row['risk_flags'] !== []));

        return ['season' => $season, 'checked_at' => $now->toIso8601String(), 'window_end' => $end->toIso8601String(),
            'max_age_hours' => $maxAgeHours, 'scope' => 'stored_FBS_or_unknown_membership_matchups_with_resolved_teams',
            'known_matchups' => count($rows), 'fresh_count' => count($rows) - count($issues),
            'issue_count' => count($issues), 'ready' => $issues === [], 'games' => $rows, 'issues' => $issues,
            'limitations' => ['This checks stored matchups; it does not certify provider schedule completeness.',
                'Betting qualification is separate from forecast coverage.']];
    }
}
