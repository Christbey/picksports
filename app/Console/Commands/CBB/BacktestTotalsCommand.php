<?php

namespace App\Console\Commands\CBB;

use App\Actions\CBB\GeneratePrediction;
use App\Models\CBB\Game;
use App\Models\CBB\Prediction;
use App\Services\CBB\CbbForecastEvidence;
use App\Services\Predictions\CanonicalPredictionReportSource;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

class BacktestTotalsCommand extends Command
{
    private int $missingMarketLine = 0;

    protected $signature = 'cbb:backtest-totals
        {--forecast-source= : canonical or legacy (defaults to the active CBB source)}
        {--source=selected : Forecast source: selected, legacy, or canonical}
        {--json : Output the report as JSON}
        {--season= : Filter by season}
        {--limit=250 : Limit number of most recent graded/final predictions to inspect}
        {--cohort=pregame : pregame, reconstruction, or all}
        {--recompute : Run a retrospective current-model exercise instead of evaluating stored forecasts}
        {--stored : Use stored predicted totals instead of recomputing with the current model}
        {--detailed : Show biggest misses}';

    protected $description = 'Backtest CBB total predictions against market totals and final scores';

    public function handle(): int
    {
        try {
            app(CbbForecastEvidence::class)->cohort(Prediction::query(), (string) $this->option('cohort'));
            if ($this->option('recompute') && $this->option('stored')) {
                throw new \InvalidArgumentException('Choose stored forecasts or recomputation, not both.');
            }
            $source = app(CanonicalPredictionReportSource::class)->resolve('cbb', (string) $this->option('source'), $this->option('forecast-source'));
        } catch (\InvalidArgumentException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
        $rows = $source === 'canonical' ? $this->canonicalRows() : $this->loadRows();
        if ($this->option('json')) {
            $summary = $rows->isEmpty() ? ['count' => 0] : $this->summarize($rows);
            $this->line(json_encode([
                ...$summary,
                'source' => $source,
                'projection_basis' => $source === 'canonical' ? 'stored_native_outputs' : ($this->option('recompute') ? 'current_legacy_model_preview' : 'stored_legacy_outputs'),
                'market_basis' => $source === 'canonical' ? 'frozen_pregame_consensus' : 'stored_legacy_market',
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }
        $this->line('Forecast source: '.$source);
        $this->line('Evidence cohort: '.($source === 'canonical' ? 'pregame' : $this->option('cohort')));
        if ($this->option('recompute')) {
            $this->warn('Retrospective current-model exercise; not observed pregame performance.');
        }

        if ($rows->isEmpty()) {
            $this->warn('No final CBB predictions with totals market data found for the selected scope.');
            if ($source === 'canonical') {
                $this->line('Source: canonical; rows missing frozen market line: '.$this->missingMarketLine);
            }

            return self::SUCCESS;
        }

        $summary = $this->summarize($rows);

        $this->info('CBB Totals Backtest');
        $this->line('Scope: '.($this->option('season') ? 'season '.$this->option('season') : 'all seasons'));
        $this->line('Rows: '.$summary['count']);
        $this->newLine();

        $this->table(
            ['Metric', 'Value'],
            [
                ['Avg model total', number_format($summary['avg_model_total'], 1)],
                ['Avg market total', number_format($summary['avg_market_total'], 1)],
                ['Avg actual total', number_format($summary['avg_actual_total'], 1)],
                ['Model bias vs market', $this->signed($summary['avg_model_total'] - $summary['avg_market_total'], 1)],
                ['Model bias vs actual', $this->signed($summary['avg_model_total'] - $summary['avg_actual_total'], 1)],
                ['Market MAE', number_format($summary['market_mae'], 2)],
                ['Model MAE', number_format($summary['model_mae'], 2)],
                ['O/U record', "{$summary['wins']}-{$summary['losses']}-{$summary['pushes']}"],
                ['O/U win rate', number_format($summary['win_rate'], 1).'%'],
                ['Under picks', "{$summary['under_picks']} (".number_format($summary['under_pick_rate'], 1).'%)'],
                ['Over picks', "{$summary['over_picks']} (".number_format($summary['over_pick_rate'], 1).'%)'],
            ]
        );

        $this->newLine();
        $this->info('Bias By Market Bucket');
        $this->table(
            ['Bucket', 'Games', 'Avg Model', 'Avg Market', 'Avg Actual', 'Bias vs Market', 'Win Rate'],
            $summary['buckets']
        );

        if ($this->option('detailed')) {
            $this->newLine();
            $this->info('Biggest Misses');
            $this->table(
                ['Game', 'Model', 'Market', 'Actual', 'Pick', 'Result', 'Model Error'],
                $summary['biggest_misses']
            );
        }

        return self::SUCCESS;
    }

    private function canonicalRows(): Collection
    {
        $forecasts = app(CanonicalPredictionReportSource::class)->evaluatedForecasts('cbb', $this->option('season') ? (int) $this->option('season') : null);
        $this->missingMarketLine = $forecasts->whereNull('market_total')->count();
        $rows = $forecasts
            ->filter(fn (object $forecast): bool => $forecast->predicted_total !== null && $forecast->market_total !== null)
            ->sortByDesc(fn (object $forecast): array => [$forecast->generated_at->timestamp, $forecast->canonical_prediction_id])
            ->map(fn (object $forecast): array => [
                ...$this->totalRow($forecast->game, $forecast->predicted_total, $forecast->market_total),
                'canonical_prediction_id' => $forecast->canonical_prediction_id, 'canonical_lineage' => $forecast->canonical_lineage,
            ])->values();
        $limit = (int) $this->option('limit');

        return $limit > 0 ? $rows->take($limit)->values() : $rows;
    }

    private function totalRow(Game $game, float $modelTotal, float $marketTotal): array
    {
        $actualTotal = (float) $game->home_score + (float) $game->away_score;
        $pick = $modelTotal > $marketTotal ? 'over' : 'under';
        $result = $actualTotal > $marketTotal
            ? 'over'
            : ($actualTotal < $marketTotal ? 'under' : 'push');

        return [
            'game' => $this->teamName($game->awayTeam).' @ '.$this->teamName($game->homeTeam),
            'model_total' => $modelTotal,
            'market_total' => $marketTotal,
            'actual_total' => $actualTotal,
            'pick' => $pick,
            'result' => $result,
            'won' => $pick === $result,
            'push' => $result === 'push',
            'model_error' => abs($actualTotal - $modelTotal),
        ];
    }

    private function loadRows(): Collection
    {
        $generator = app(GeneratePrediction::class);

        $query = Prediction::query()
            ->with(['game.homeTeam', 'game.awayTeam'])
            ->whereNotNull('predicted_total')
            ->whereHas('game', function ($query) {
                $query->where('status', 'STATUS_FINAL')
                    ->whereNotNull('home_score')
                    ->whereNotNull('away_score');

                if ($this->option('season')) {
                    $query->where('season', (int) $this->option('season'));
                }
            })
            ->latest();

        app(CbbForecastEvidence::class)->cohort($query, (string) $this->option('cohort'));
        $limit = (int) $this->option('limit');
        if ($limit > 0) {
            $query->limit($limit);
        }

        return $query->get()
            ->map(function (Prediction $prediction) use ($generator): ?array {
                $game = $prediction->game;
                if (! $game) {
                    return null;
                }

                $snapshot = app(CbbForecastEvidence::class)->latest($prediction);
                $frozenTotal = data_get($snapshot?->market_context, 'market_total');
                $marketTotal = is_numeric($frozenTotal) ? (float) $frozenTotal : ($this->option('cohort') === 'pregame' ? null : $this->extractMarketTotal($game->odds_data));
                if ($marketTotal === null) {
                    return null;
                }

                $modelTotal = $this->option('recompute') ? $this->recomputedTotal($generator, $game, $prediction) : (float) $prediction->predicted_total;

                return $this->totalRow($game, $modelTotal, $marketTotal);
            })
            ->filter()
            ->values();
    }

    private function extractMarketTotal(mixed $oddsData): ?float
    {
        if (! is_array($oddsData)) {
            return null;
        }

        foreach (($oddsData['bookmakers'] ?? []) as $bookmaker) {
            foreach (($bookmaker['markets'] ?? []) as $market) {
                if (($market['key'] ?? null) !== 'totals') {
                    continue;
                }

                foreach (($market['outcomes'] ?? []) as $outcome) {
                    if (($outcome['name'] ?? null) === 'Over' && is_numeric($outcome['point'] ?? null)) {
                        return (float) $outcome['point'];
                    }
                }
            }
        }

        return null;
    }

    private function recomputedTotal(GeneratePrediction $generator, object $game, Prediction $prediction): float
    {
        $simulatedGame = clone $game;
        $simulatedGame->status = 'STATUS_SCHEDULED';

        $preview = $generator->preview($simulatedGame);

        return (float) ($preview['predicted_total'] ?? $prediction->predicted_total);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function summarize(Collection $rows): array
    {
        $count = $rows->count();
        $wins = $rows->where('won', true)->count();
        $pushes = $rows->where('push', true)->count();
        $losses = $count - $wins - $pushes;
        $underPicks = $rows->where('pick', 'under')->count();
        $overPicks = $rows->where('pick', 'over')->count();

        return [
            'count' => $count,
            'wins' => $wins,
            'losses' => $losses,
            'pushes' => $pushes,
            'win_rate' => ($wins + $losses) > 0 ? ($wins / ($wins + $losses)) * 100 : 0.0,
            'under_picks' => $underPicks,
            'over_picks' => $overPicks,
            'under_pick_rate' => $count > 0 ? ($underPicks / $count) * 100 : 0.0,
            'over_pick_rate' => $count > 0 ? ($overPicks / $count) * 100 : 0.0,
            'avg_model_total' => $rows->avg('model_total'),
            'avg_market_total' => $rows->avg('market_total'),
            'avg_actual_total' => $rows->avg('actual_total'),
            'model_mae' => $rows->avg('model_error'),
            'market_mae' => $rows->map(fn (array $row) => abs($row['actual_total'] - $row['market_total']))->avg(),
            'buckets' => $this->bucketRows($rows),
            'biggest_misses' => $rows
                ->sortByDesc('model_error')
                ->take(10)
                ->map(fn (array $row) => [
                    $row['game'],
                    number_format($row['model_total'], 1),
                    number_format($row['market_total'], 1),
                    number_format($row['actual_total'], 1),
                    strtoupper($row['pick']),
                    strtoupper($row['result']),
                    number_format($row['model_error'], 1),
                ])
                ->all(),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<int, array<int, string>>
     */
    private function bucketRows(Collection $rows): array
    {
        $buckets = [
            '<140' => fn (float $market) => $market < 140,
            '140-149.9' => fn (float $market) => $market >= 140 && $market < 150,
            '150-159.9' => fn (float $market) => $market >= 150 && $market < 160,
            '160+' => fn (float $market) => $market >= 160,
        ];

        $table = [];
        foreach ($buckets as $label => $filter) {
            $group = $rows->filter(fn (array $row) => $filter((float) $row['market_total']))->values();
            if ($group->isEmpty()) {
                continue;
            }

            $wins = $group->where('won', true)->count();
            $losses = $group->where('push', false)->count() - $wins;
            $winRate = ($wins + $losses) > 0 ? ($wins / ($wins + $losses)) * 100 : 0.0;

            $table[] = [
                $label,
                (string) $group->count(),
                number_format((float) $group->avg('model_total'), 1),
                number_format((float) $group->avg('market_total'), 1),
                number_format((float) $group->avg('actual_total'), 1),
                $this->signed((float) $group->avg('model_total') - (float) $group->avg('market_total'), 1),
                number_format($winRate, 1).'%',
            ];
        }

        return $table;
    }

    private function teamName(mixed $team): string
    {
        return (string) ($team->abbreviation ?? $team->school ?? 'UNK');
    }

    private function signed(float $value, int $precision = 1): string
    {
        $formatted = number_format($value, $precision);

        return $value > 0 ? "+{$formatted}" : $formatted;
    }
}
