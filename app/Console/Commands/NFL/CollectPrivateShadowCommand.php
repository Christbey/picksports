<?php

namespace App\Console\Commands\NFL;

use App\Services\Api\V2\CanonicalSportPredictionQuery;
use App\Services\NFL\Predictions\NflPrivateShadowCollector;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

class CollectPrivateShadowCommand extends Command
{
    protected $signature = 'nfl:collect-private-shadow
        {--game= : Explicit game ID; existing immutable cohorts are retained}
        {--limit=3 : Maximum games per invocation, from 1 through 3}
        {--inspect : Read candidate IDs only, even while collection is disabled}';

    protected $description = 'Collect bounded private NFL shadow evidence without changing public forecasts';

    public function handle(NflPrivateShadowCollector $collector): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        $game = $this->option('game') === null ? null : filter_var($this->option('game'), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > 3 || ($game === false || ($game !== null && $game < 1))) {
            $this->error('Use --limit=1..3 and an optional positive --game ID.');

            return self::FAILURE;
        }
        if (! config('nfl_ml.private_shadow.enabled', false) && ! $this->option('inspect')) {
            $this->line('{"status":"disabled"}');

            return self::SUCCESS;
        }
        $artifact = config('nfl_ml.private_shadow.artifact_id');
        if (! is_string($artifact) || ! Str::isUuid($artifact)) {
            $this->error('Configure the reviewed private artifact UUID before collection or inspection.');

            return self::FAILURE;
        }
        try {
            $ids = $game !== null ? [(int) $game] : $this->candidateIds($artifact, $limit);
        } catch (Throwable) {
            $this->error('Private NFL source selection refused.');

            return self::FAILURE;
        }
        if ($this->option('inspect')) {
            $this->line(json_encode(['status' => 'inspection_only', 'game_ids' => $ids, 'source_admission' => 'required_by_collector'], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }
        $result = ['recorded' => 0, 'retained' => 0, 'busy' => 0, 'refused_game_ids' => [], 'refusals' => []];
        foreach ($ids as $id) {
            try {
                $outcome = $collector->collect($id);
                $status = $outcome['status'];
                if (isset($result[$status])) {
                    $result[$status]++;
                }
                if (in_array($status, ['busy', 'disabled'], true)) {
                    break;
                }
            } catch (Throwable $exception) {
                // Transport exceptions can contain signed URLs. Expose only bounded identities, never exception text.
                $result['refused_game_ids'][] = $id;
                if (count($result['refusals']) < 3) {
                    $result['refusals'][] = ['game_id' => $id, 'code' => match ($exception->getMessage()) {
                        'Private NFL canonical baseline input integrity refused.' => 'canonical_input_integrity',
                        'Private NFL canonical baseline source, current context or clock refused.' => 'canonical_source_context_clock',
                        'Private NFL canonical baseline output integrity refused.' => 'canonical_output_integrity',
                        'Private NFL collection requires an explicit artifact pin and admitted owned runtime.' => 'artifact_runtime_admission',
                        default => 'collection_refused',
                    }];
                }
            }
        }
        $this->line(json_encode($result, JSON_THROW_ON_ERROR));

        return $result['refused_game_ids'] === [] ? self::SUCCESS : self::FAILURE;
    }

    /** Candidate selection is not source admission; the collector rechecks all sources and clocks. */
    private function candidateIds(string $artifact, int $limit): array
    {
        $now = now()->setTimezone('America/Chicago');
        $season = $now->month <= 2 ? $now->year - 1 : $now->year;

        return app(CanonicalSportPredictionQuery::class)->queryForSport('nfl', ['season' => $season, 'status' => 'STATUS_SCHEDULED'])
            ->useWritePdo()->setEagerLoads([])->whereIn('nfl_games.season_type', ['2', 'regular'])
            ->where('sport_events.starts_at', '>', $now->copy()->addMinutes(2))
            ->where('sport_events.starts_at', '<=', $now->copy()->addDay())
            ->whereNotExists(function ($query) use ($artifact): void {
                $query->selectRaw('1')->from('prediction_feature_snapshots as private_frame')
                    ->join('shadow_model_outputs as private_output', 'private_output.prediction_feature_snapshot_id', '=', 'private_frame.id')
                    ->whereColumn('private_frame.game_id', 'nfl_games.id')->where('private_frame.sport', 'nfl')
                    ->where('private_frame.prediction_table', 'nfl_games')->where('private_frame.blend_version', NflPrivateShadowCollector::VERSION)
                    ->where('private_output.model_artifact_id', $artifact)->where('private_output.explanation->reason', NflPrivateShadowCollector::VERSION)
                    ->whereIn('private_output.market_type', ['spread', 'win_probability'])
                    ->groupBy('private_frame.id')->havingRaw('COUNT(DISTINCT private_output.market_type) = 2');
            })->reorder()->orderBy('sport_events.starts_at')->orderBy('nfl_games.id')->limit($limit)
            ->select('nfl_games.id')->pluck('nfl_games.id')->map(fn ($id): int => (int) $id)->all();
    }
}
