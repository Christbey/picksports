<?php

namespace App\Console\Commands\CBB;

use App\Actions\CBB\CalculateElo;
use App\Console\Commands\Sports\AbstractCalculateEloCommand;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CBB\EloRating;
use App\Models\CBB\Game;
use App\Models\CBB\Team;
use App\Services\CBB\CbbSeasonInitializer;
use App\Services\Sports\Elo\EloAdmissionMode;
use App\Services\Sports\Elo\EloEligibilityPolicy;
use App\Services\Sports\Elo\EloSourceContext;
use App\Services\Sports\Elo\EloSportRegistry;
use App\Services\Sports\Elo\EloSqlClockPolicy;
use App\Services\Sports\Elo\EloWriterProtocol;
use App\Support\BasketballSeason;
use Illuminate\Database\Eloquent\Collection;

class CalculateEloCommand extends AbstractCalculateEloCommand
{
    protected const COMMAND_NAME = 'cbb:calculate-elo';

    protected const COMMAND_DESCRIPTION = 'Calculate CBB team Elo ratings based on completed games';

    protected const SPORT_NAME = 'CBB';

    protected const EXTRA_SIGNATURE_OPTIONS = [
        '{--week= : Calculate Elo for a specific week}',
        '{--regress : Apply 30% regression toward mean (1500) before calculating}',
    ];

    protected const GAME_MODEL = Game::class;

    protected const TEAM_MODEL = Team::class;

    protected const ELO_RATING_MODEL = EloRating::class;

    protected const CALCULATE_ELO_ACTION = CalculateElo::class;

    /** Audit the covered graph once; pending games still use the ordinary guarded writer. */
    protected function pendingCoordinatedGames(Collection $games): Collection
    {
        $connection = (new Team)->getConnection();
        if ($connection->transactionLevel() !== 0 || $connection->getPdo()->inTransaction()) {
            throw new EloAdmissionRefused('elo_command_requires_standalone_entry', [], []);
        }
        $season = (int) $this->option('season');
        $definition = app(EloSportRegistry::class)->resolve('cbb', 'team');
        $protocol = app(EloWriterProtocol::class);
        $sources = app(EloSourceContext::class);
        $clocks = app(EloSqlClockPolicy::class);
        $clock = $clocks->capture($connection);
        $teamIds = $games->flatMap(fn (Game $game): array => [(int) $game->home_team_id, (int) $game->away_team_id])
            ->unique()->sort()->values()->all();

        return $connection->transaction(function () use ($connection, $games, $season, $definition, $protocol, $sources, $clocks, $clock, $teamIds): Collection {
            $clocks->assertUnchanged($clock, $connection);
            $protocol->lockGate($connection, 'cbb', $definition);
            $sources->beginObservation();
            $locked = $sources->lockGames($connection, 'cbb', $definition, ['team' => $teamIds],
                $games->modelKeys(), $season, [$season]);
            $eligibility = app(EloEligibilityPolicy::class);
            foreach ($games as $requested) {
                $game = $locked['games'][$requested->id] ?? null;
                // Forced target rows must not bypass the classification checked before locking.
                if ($game === null || $eligibility->classify('cbb', $game->getRawOriginal('season_type')) !== 'competitive') {
                    $sources->refuse('eligibility_changed_outside_planned_sources', (int) $requested->id);
                }
            }
            $teams = Team::on($connection->getName())->whereIn('id', $teamIds)->orderBy('id')->lockForUpdate()->get();
            if ($teams->count() !== count($teamIds)) {
                $sources->refuse('command_batch_participants_changed');
            }
            $heads = [];
            foreach ($teams as $team) {
                $head = $protocol->lockHead($connection, 'cbb', 'team', $team, $definition);
                $sources->verifyHead($connection, $head, $locked);
                $heads[(int) $team->id] = $head;
            }
            $cutoffs = [];
            foreach ($heads as $id => $head) {
                $cutoffs[$id] = $sources->reviewedCutoff($connection, $head, $season, $definition, $locked);
                // A declared default has no covered interval. Its first final remains pending.
                if ($head->last_played_at !== null) {
                    $sources->verifyPending($connection, $head, $definition, $locked, throughOverride: [
                        $head->last_played_at->format('Y-m-d H:i:s.u'), (int) $head->last_game_id,
                    ]);
                }
            }
            $sources->verifyDependencies($connection, 'cbb', $definition, $locked, array_values($heads));

            $pending = $games->filter(function (Game $requested) use ($locked, $heads, $cutoffs, $season, $sources): bool {
                $game = $locked['games'][$requested->id] ?? null;
                if ($game === null || (int) $game->season !== $season
                    || ! isset($heads[(int) $game->home_team_id], $heads[(int) $game->away_team_id])) {
                    $sources->refuse('command_batch_game_identity_changed', (int) $requested->id);
                }
                if (isset($locked['dependency_plan']['target_apps'][(int) $game->id])) {
                    return false;
                }
                $homeCovered = $sources->beforeCutoff($game, $cutoffs[(int) $game->home_team_id]);
                $awayCovered = $sources->beforeCutoff($game, $cutoffs[(int) $game->away_team_id]);
                if ($homeCovered !== $awayCovered) {
                    $sources->refuse('one_sided_reviewed_baseline_cutoff', (int) $game->id);
                }

                return ! $homeCovered;
            })->values();
            $clocks->assertUnchanged($clock, $connection);

            return $pending;
        });
    }

    public function handle(): int
    {
        $season = (int) ($this->option('season') ?: BasketballSeason::forDate());
        $this->input->setOption('season', $season);
        if (! $this->option('reset')) {
            $connection = (new Team)->getConnection();
            $pdo = $connection->getPdo();
            if ($connection->transactionLevel() !== 0 || $pdo->inTransaction()) {
                throw new EloAdmissionRefused('elo_command_requires_standalone_entry', [], []);
            }
            if (! app(EloAdmissionMode::class)->managed('cbb', $connection)) {
                app(CbbSeasonInitializer::class)->initialize($season);
            }
        }

        return parent::handle();
    }
}
