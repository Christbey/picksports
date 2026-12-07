<?php

namespace App\Services\CFB;

use App\Models\CFB\Game;
use App\Models\CFB\PlayerProp;
use App\Models\CFB\PlayerStat;
use App\Services\CFB\Availability\AvailabilityEvidence;
use App\Services\CFB\Data\CfbPlayerCreditConsumer;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Collection;

#[Scoped]
class CfbPlayerEvidenceService
{
    private ?CarbonImmutable $batchCutoff = null;

    /** @var array<string, CfbPlayerEvidenceContext> */
    private array $contexts = [];

    /** @var array<string, array> */
    private array $propEvidence = [];

    public function withinBatch(callable $operation): mixed
    {
        if ($this->batchCutoff !== null) {
            return $operation();
        }
        $this->batchCutoff = $this->cutoff(null);
        try {
            return $operation();
        } finally {
            $this->batchCutoff = null;
            $this->contexts = [];
            $this->propEvidence = [];
        }
    }

    public function context(Game $game, int $teamId, ?CarbonInterface $asOf = null): CfbPlayerEvidenceContext
    {
        $cutoff = $this->cutoff($asOf ?? $this->batchCutoff);
        $key = $game->id.':'.$teamId.':'.$game->season.':'.$game->game_date->toDateString().':'.$cutoff->format('Y-m-d H:i:s.uP');
        $load = function () use ($game, $teamId, $cutoff): CfbPlayerEvidenceContext {
            $game->loadMissing('sportEvent');
            $availability = app(AvailabilityEvidence::class)->forGame($game, $teamId, $cutoff);

            return new CfbPlayerEvidenceContext($this->history($game, $teamId, $cutoff), $availability['injuries'], $cutoff, $availability);
        };

        return $this->batchCutoff === null ? $load() : ($this->contexts[$key] ??= $load());
    }

    public function history(Game $game, int $teamId, ?CarbonInterface $asOf = null): Collection
    {
        $asOf = $this->cutoff($asOf);

        $rows = PlayerStat::with(['game', 'player'])->where('team_id', $teamId)
            ->where('created_at', '<=', $asOf)->where('updated_at', '<=', $asOf)
            ->whereHas('game', fn ($q) => $q->whereIn('status', ['STATUS_FINAL', 'STATUS_FINAL_OVERTIME'])
                ->whereIn('season_type', ['2', '3', 'regular', 'postseason'])
                ->whereBetween('season', [$game->season - 1, $game->season])
                ->whereDate('game_date', '<=', $asOf->toDateString())
                ->whereDate('game_date', '<', $game->game_date))
            ->get()->sortByDesc(fn ($row) => $row->game->game_date->format('Y-m-d').' '.$row->game->game_time)->values();

        return app(CfbPlayerCreditConsumer::class)->readRows($rows, $asOf);
    }

    public function injuries(Game $game, int $teamId, ?CarbonInterface $asOf = null): Collection
    {
        return app(AvailabilityEvidence::class)->forGame($game, $teamId, $asOf)['injuries'];
    }

    /** The last observed passer is evidence, never a confirmed starter. */
    public function quarterback(Game $game, int $teamId, ?CarbonInterface $asOf = null, ?CfbPlayerEvidenceContext $context = null): array
    {
        $context ??= $this->context($game, $teamId, $asOf);
        $asOf = $context->asOf;
        $history = $context->history;
        $lastGameId = $history->first()?->game_id;
        $passers = $history->where('game_id', $lastGameId)->filter(fn ($s) => (int) $s->passing_attempts > 0)
            ->sortByDesc('passing_attempts')->values();
        $leader = $passers->first();
        $ambiguous = $leader && $passers->count() > 1 && $leader->passing_attempts === $passers[1]->passing_attempts;
        $injuries = $context->injuries;
        $coverage = $context->availability['coverage'] ?? ['state' => 'unknown', 'complete' => false];
        $conflict = $leader && $injuries->contains('player_id', $leader->player_id);
        $creditUncertain = $history->where('game_id', $lastGameId)->contains(fn ($row) => $row->relationLoaded('cfbCredit')
            && data_get($row->getRelation('cfbCredit'), 'fields.passing_attempts.readable') === false
            && app(CfbPlayerCreditConsumer::class)->affectedField($row, 'passing_attempts'));

        return ['status' => $creditUncertain ? 'unresolved' : (! $leader ? 'unknown' : ($conflict || $ambiguous ? 'unresolved' : 'last_observed')),
            'last_observed_player_id' => $leader?->player_id, 'source_game_id' => $lastGameId,
            'player_credit_coverage_uncertain' => $creditUncertain,
            'confirmed_starter' => false, 'quarterback_hold' => (bool) ($conflict || $ambiguous || $creditUncertain),
            'injury_coverage' => $coverage['state'],
            'injury_coverage_complete' => $coverage['complete'],
            'injury_coverage_evidence' => $coverage,
            'replacement_player_id' => null,
            'as_of' => $asOf->toIso8601String(),
            'history_record_updated_at' => $history->max('updated_at')?->toIso8601String(),
            'passer_record_updated_at' => $leader?->updated_at?->toIso8601String(),
            'source_game_date' => $leader?->game?->game_date?->toIso8601String(),
            'injury_record_count' => $injuries->count(),
            'injury_records_updated_at' => $injuries->max('updated_at')?->toIso8601String(),
            'injury_source_updated_at' => $injuries->max('source_updated_at')?->toIso8601String(),
            'freshness_interpretation' => 'record_times_are_availability_evidence_not_confirmed_starter_or_healthy_team'];
    }

    private function cutoff(?CarbonInterface $asOf): CarbonImmutable
    {
        return CarbonImmutable::instance($asOf ?? now())->setTimezone(config('app.timezone'));
    }

    public function forProp(PlayerProp $prop): array
    {
        if ($this->batchCutoff === null) {
            return $this->propAssessment($prop);
        }
        $key = implode(':', [$prop->id ?? spl_object_id($prop), $prop->game_id, $prop->player_id, $prop->market]);

        return $this->propEvidence[$key] ??= $this->propAssessment($prop);
    }

    private function propAssessment(PlayerProp $prop): array
    {
        $prop->loadMissing(['game', 'player']);
        $field = match ($prop->market) {
            'player_pass_yds' => 'passing_yards', 'player_rush_yds' => 'rushing_yards',
            'player_reception_yds' => 'receiving_yards', default => null,
        };
        if (! $field || ! $prop->game || ! $prop->player) {
            return ['hold_reasons' => ['missing_player_context'], 'windows' => []];
        }
        $context = $this->context($prop->game, $prop->player->team_id);
        $history = $context->history;
        $rows = $history->where('player_id', $prop->player_id)->filter(fn ($s) => is_numeric($s->$field))->values();
        $windows = [
            'last_5' => $rows->take(5), 'last_10' => $rows->take(10),
            'this_season' => $rows->filter(fn ($s) => $s->game->season === $prop->game->season),
            'historical' => $rows->filter(fn ($s) => $s->game->season < $prop->game->season),
        ];
        $windows = collect($windows)->map(fn ($sample) => ['games' => $sample->count(),
            'game_ids' => $sample->pluck('game_id')->values()->all(),
            'seasons' => $sample->map(fn ($s) => $s->game->season)->unique()->values()->all(),
            'average' => $sample->isEmpty() ? null : round($sample->avg($field), 1),
        ])->all();
        $holds = [];
        $positions = match ($prop->market) {
            'player_pass_yds' => ['QB'], 'player_reception_yds' => ['QB', 'WR', 'TE'],
            default => ['QB', 'RB', 'FB'],
        };
        $recentParticipants = $history->filter(fn ($row) => collect(CfbPlayerCreditConsumer::statFields())->contains(fn ($field) => is_numeric($row->{$field})))->whereIn('game_id', $history->pluck('game_id')->unique()->take(2))
            ->pluck('player_id')->unique();
        foreach ($context->injuries as $injury) {
            if ($injury->player_id !== $prop->player_id && $recentParticipants->contains($injury->player_id)
                && in_array(strtoupper((string) $injury->player?->position), $positions, true)) {
                $holds[] = 'teammate_workload_unresolved';
            }
        }
        if ($this->quarterback($prop->game, $prop->player->team_id, context: $context)['quarterback_hold']) {
            $holds[] = 'quarterback_unresolved';
        }
        $opportunity = match ($prop->market) {
            'player_pass_yds' => 'passing_attempts', 'player_rush_yds' => 'rushing_attempts', default => 'receiving_targets',
        };
        // Compare disjoint windows, requiring every opportunity value; never fill missing targets with zero.
        $recent = $rows->take(2);
        $baseline = $rows->slice(2, 3);
        $change = null;
        if ($recent->count() === 2 && $baseline->count() === 3
            && $recent->concat($baseline)->every(fn ($s) => is_numeric($s->$opportunity) && $s->$opportunity >= 0)
            && $baseline->avg($opportunity) > 0) {
            $change = $recent->avg($opportunity) / $baseline->avg($opportunity) - 1;
            if (abs($change) >= 0.5) {
                $holds[] = 'material_workload_change';
            }
        }

        $creditRows = $history->where('player_id', $prop->player_id)->filter(fn ($row) => $row->relationLoaded('cfbCredit'));
        $unreadableCredit = $creditRows->filter(fn ($row) => data_get($row->getRelation('cfbCredit'), 'fields.'.$field.'.readable') === false);
        if ($unreadableCredit->isNotEmpty()) {
            $holds[] = 'player_credit_field_unavailable';
        }

        return ['field_authority_coverage' => ['observed_samples' => $rows->count(), 'unreadable_affected_samples' => $unreadableCredit->count(),
            'proofs' => $creditRows->map(fn ($row) => ['stat_id' => $row->id, 'game_id' => $row->game_id, 'authority' => $row->getRelation('cfbCredit')])->values()->all()],
            'hold_reasons' => array_values(array_unique($holds)), 'windows' => $windows,
            'sample_assessment' => $this->sampleAssessment($windows['this_season']['games'], $rows->count()),
            'workload_coverage' => ['reported_games' => $rows->filter(fn ($s) => is_numeric($s->$opportunity))->count(),
                'eligible_games' => $rows->count(), 'complete' => $rows->every(fn ($s) => is_numeric($s->$opportunity))],
            'workload' => ['field' => $opportunity, 'relative_change' => $change, 'recent_games' => 2, 'baseline_games' => 3],
            'starter_status' => 'not_confirmed', 'teammate_workload_adjusted' => false];
    }

    /** Describes evidence volume; it does not certify betting probabilities or change holds. */
    public function sampleAssessment(int $currentSeasonGames, int $eligibleHistoryGames): array
    {
        $status = match (true) {
            $currentSeasonGames >= 9 => 'established_current_season',
            $currentSeasonGames >= 6 => 'usable_current_season',
            $currentSeasonGames >= 3 => 'early_current_season',
            $eligibleHistoryGames >= 3 => 'historical_fallback',
            default => 'insufficient_history',
        };

        return ['status' => $status, 'current_season_games' => $currentSeasonGames,
            'eligible_history_games' => $eligibleHistoryGames, 'usable_current_season_at' => 6,
            'is_betting_validation' => false];
    }
}
