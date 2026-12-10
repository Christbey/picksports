<?php

namespace App\Console\Commands\WCBB;

use App\Actions\WCBB\CalculateElo;
use App\Console\Commands\Sports\AbstractCalculateEloCommand;
use App\Exceptions\EloAdmissionRefused;
use App\Models\WCBB\EloRating;
use App\Models\WCBB\Game;
use App\Models\WCBB\Team;
use App\Services\WCBB\EloRebuild;
use App\Support\BasketballSeason;

class CalculateEloCommand extends AbstractCalculateEloCommand
{
    protected const COMMAND_NAME = 'wcbb:calculate-elo';

    protected const COMMAND_DESCRIPTION = 'Calculate WCBB team Elo ratings based on completed games';

    protected const SPORT_NAME = 'WCBB';

    protected const EXTRA_SIGNATURE_OPTIONS = [
        '{--week= : Calculate Elo for a specific week}',
        '{--regress : Apply 30% regression toward mean (1500) before calculating}',
        '{--rebuild : Preview a reviewed prior-season WCBB Elo rebuild without writing}',
        '{--apply-rebuild= : Apply the exact reviewed rebuild fingerprint}',
        '{--review-reference= : Required bounded review reference for rebuild application}',
    ];

    protected const GAME_MODEL = Game::class;

    protected const TEAM_MODEL = Team::class;

    protected const ELO_RATING_MODEL = EloRating::class;

    protected const CALCULATE_ELO_ACTION = CalculateElo::class;

    public function handle(): int
    {
        $fingerprint = $this->option('apply-rebuild');
        if (! $this->option('rebuild') && $fingerprint === null) {
            return parent::handle();
        }
        foreach (['reset', 'regress', 'week', 'from-date', 'to-date'] as $option) {
            if ($this->option($option)) {
                $this->error('WCBB rebuild cannot be combined with partial-date, week, reset or regression options.');

                return self::FAILURE;
            }
        }
        $season = filter_var($this->option('season') ?: BasketballSeason::forDate(), FILTER_VALIDATE_INT);
        if ($season === false) {
            $this->error('WCBB rebuild requires a valid season.');

            return self::FAILURE;
        }
        try {
            $rebuild = app(EloRebuild::class);
            $report = $fingerprint === null ? $rebuild->inspect($season)
                : $rebuild->apply($season, (string) $fingerprint, (string) $this->option('review-reference'));
            $this->line(json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        } catch (EloAdmissionRefused $exception) {
            $this->error($exception->reason);

            return self::FAILURE;
        } catch (\RuntimeException|\InvalidArgumentException|\DomainException) {
            $this->error('WCBB rebuild refused; retain existing rows and inspect the source, clock and physical target.');

            return self::FAILURE;
        }
    }
}
