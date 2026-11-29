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
use App\Support\BasketballSeason;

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
