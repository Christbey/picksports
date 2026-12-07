<?php

namespace App\Console\Commands\CBB;

use App\Console\Commands\Sports\AbstractBasketballCalculatePlayEpaCommand;
use App\Models\CBB\Game;
use App\Models\CBB\Play;
use App\Services\CBB\Data\CbbPublishedScorebook;
use App\Services\NBA\TrueEpaCalculator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class CalculatePlayEpaCommand extends AbstractBasketballCalculatePlayEpaCommand
{
    private array $unavailableGames = [];

    public function handle(TrueEpaCalculator $calculator): int
    {
        $this->unavailableGames = [];
        $result = parent::handle($calculator);
        if ($this->unavailableGames !== []) {
            $this->warn('Published-ledger games skipped; possession/EPA remains unavailable and no EPA fields were stamped: '.implode(', ', array_keys($this->unavailableGames)));
            if ((int) $this->option('game_id') === 7959) {
                return self::FAILURE;
            }
        }

        return $result;
    }

    protected function eligibleGames(Builder $query): Builder
    {
        $requested = $this->option('game_id');
        if ($requested !== null && $requested !== '' && (int) $requested !== 7959) {
            return $query;
        }
        $game = Game::query()->find(7959, ['id', 'season']);
        if ($game !== null && app(CbbPublishedScorebook::class)->hasProtectedBatch($game)) {
            $season = $this->option('season');
            if ($season === null || $season === '' || (int) $season === (int) $game->season) {
                $this->unavailableGames[7959] = true;
            }

            return $query->where('id', '!=', 7959);
        }

        return $query;
    }

    protected function processGame(Model $game, \Closure $process): void
    {
        $game->getConnection()->transaction(function () use ($game, $process): void {
            $locked = $game->newQuery()->select(['id', 'home_team_id', 'away_team_id', 'season'])->whereKey($game->id)->lockForUpdate()->firstOrFail();
            if (app(CbbPublishedScorebook::class)->hasProtectedBatch($locked)) {
                $this->unavailableGames[$locked->id] = true;

                return;
            }
            $process($locked);
        });
    }

    protected function sportKey(): string
    {
        return 'cbb';
    }

    protected $signature = 'cbb:calculate-play-epa
        {--season= : Limit to season (e.g. 2025)}
        {--game_id= : Limit to a single cbb_games.id}
        {--limit=0 : Limit number of games (0 = all)}
        {--rebuild : Recalculate for all matching plays, including previously scored rows}
        {--dry-run : Preview updates without writing}';

    protected $description = 'Calculate true play-by-play EPA for CBB plays';

    protected function gameModelClass(): string
    {
        return Game::class;
    }

    protected function playModelClass(): string
    {
        return Play::class;
    }
}
