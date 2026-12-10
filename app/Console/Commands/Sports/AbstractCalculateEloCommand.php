<?php

namespace App\Console\Commands\Sports;

use App\Console\Commands\Concerns\ResolvesRequiredConfig;
use App\DataTransferObjects\ESPN\GameData;
use App\Exceptions\EloAdmissionRefused;
use App\Services\Sports\Elo\EloAdmissionMode;
use App\Services\Sports\Elo\EloEligibilityPolicy;
use App\Services\Sports\Elo\EloLegacySeasonRollover;
use App\Services\Sports\Elo\EloRefusalDiagnostic;
use App\Services\Sports\Elo\EloSeasonRollover;
use App\Services\Sports\Elo\EloSourceContext;
use App\Services\Sports\Elo\EloSportRegistry;
use App\Services\Sports\Elo\EloSqlClockPolicy;
use App\Services\Sports\Elo\EloWriterProtocol;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

abstract class AbstractCalculateEloCommand extends Command
{
    use ResolvesRequiredConfig;

    protected const COMMAND_NAME = '';

    protected const COMMAND_DESCRIPTION = '';

    /**
     * @var array<int, string>
     */
    protected const EXTRA_SIGNATURE_OPTIONS = [];

    protected const SPORT_NAME = '';

    protected const GAME_MODEL = Model::class;

    protected const TEAM_MODEL = Model::class;

    protected const ELO_RATING_MODEL = Model::class;

    protected const CALCULATE_ELO_ACTION = '';

    public function __construct()
    {
        $this->signature = $this->buildSignature();
        $this->description = $this->commandDescription();

        parent::__construct();
    }

    /**
     * Get the sport name for display
     */
    protected function getSportName(): string
    {
        return $this->requiredString(static::SPORT_NAME, 'SPORT_NAME must be defined on calculate-elo command.');
    }

    /**
     * Get the Game model class
     */
    protected function getGameModel(): string
    {
        return $this->requiredNonDefaultString(static::GAME_MODEL, Model::class, 'GAME_MODEL must be defined on calculate-elo command.');
    }

    /**
     * Get the Team model class
     */
    protected function getTeamModel(): string
    {
        return $this->requiredNonDefaultString(static::TEAM_MODEL, Model::class, 'TEAM_MODEL must be defined on calculate-elo command.');
    }

    /**
     * Get the EloRating model class
     */
    protected function getEloRatingModel(): string
    {
        return $this->requiredNonDefaultString(static::ELO_RATING_MODEL, Model::class, 'ELO_RATING_MODEL must be defined on calculate-elo command.');
    }

    /**
     * Get the CalculateElo action class
     */
    protected function getCalculateEloAction(): string
    {
        return $this->requiredString(static::CALCULATE_ELO_ACTION, 'CALCULATE_ELO_ACTION must be defined on calculate-elo command.');
    }

    /**
     * Get the default Elo rating
     */
    protected function getDefaultElo(): int
    {
        return 1500;
    }

    /**
     * Get season types eligible for analytics (e.g., exclude spring training).
     * Return null to include all season types.
     *
     * @return array<int, string>|null
     */
    protected function getAnalyticsSeasonTypes(): ?array
    {
        return null;
    }

    protected function buildSignature(): string
    {
        $segments = [
            $this->commandName(),
            '{--season= : Calculate Elo for a specific season}',
            '{--from-date= : Calculate Elo starting from this date (YYYY-MM-DD)}',
            '{--to-date= : Calculate Elo up to this date (YYYY-MM-DD)}',
            '{--reset : Retired destructive full reset; use a reviewed isolated rebuild}',
        ];

        return implode("\n ", array_merge($segments, static::EXTRA_SIGNATURE_OPTIONS));
    }

    protected function commandName(): string
    {
        return $this->requiredString(static::COMMAND_NAME, 'COMMAND_NAME must be defined.');
    }

    protected function commandDescription(): string
    {
        return $this->requiredString(static::COMMAND_DESCRIPTION, 'COMMAND_DESCRIPTION must be defined.');
    }

    private function reportAdmissionRefusal(EloAdmissionRefused $exception): void
    {
        EloRefusalDiagnostic::record(static::SPORT_NAME, static::COMMAND_NAME, $exception->reason);
        $this->error(json_encode($exception->context(), JSON_THROW_ON_ERROR));
    }

    public function handle(): int
    {
        if ($this->option('reset')) {
            $this->error('Destructive Elo reset is disabled. Use a separately reviewed sport-specific isolated rebuild.');

            return Command::FAILURE;
        }

        $coordinatedSport = strtolower($this->getSportName());
        try {
            $teamModel = $this->getTeamModel();
            $entry = (new $teamModel)->getConnection();
            if ($entry->transactionLevel() !== 0 || $entry->getPdo()->inTransaction()) {
                throw new EloAdmissionRefused('elo_command_requires_standalone_entry', [], []);
            }
            $coordinated = app(EloAdmissionMode::class)->managed($coordinatedSport, (new $teamModel)->getConnection());
        } catch (EloAdmissionRefused $exception) {
            $this->reportAdmissionRefusal($exception);

            return Command::FAILURE;
        } catch (\RuntimeException) {
            $this->error('Durably admitted Elo cannot fall back to disabled legacy writers.');

            return Command::FAILURE;
        }
        if ($coordinated) {
            try {
                app(EloWriterProtocol::class)->requireCapability($coordinatedSport);
            } catch (\RuntimeException) {
                $this->error('A complete coordinated Elo adapter is required; no legacy fallback is allowed.');

                return Command::FAILURE;
            }
        }

        $calculateEloClass = $this->getCalculateEloAction();
        $calculateElo = new $calculateEloClass;
        $targetSeason = $this->option('season');

        if ($this->hasOption('regress') && $this->option('regress') && ! $this->option('reset')) {
            if ($targetSeason === null || $targetSeason === '') {
                $this->error('The --regress option requires --season for an idempotent offseason rollover.');

                return Command::FAILURE;
            }

            if ($coordinated) {
                $validatedSeason = filter_var($targetSeason, FILTER_VALIDATE_INT);
                if ($validatedSeason === false) {
                    $this->error('A valid explicit rollover season is required.');

                    return Command::FAILURE;
                }
                try {
                    app(EloSeasonRollover::class)->execute($coordinatedSport, $validatedSeason,
                        ['team' => config($coordinatedSport.'.elo.offseason_regression_factor', 0.3)]);
                } catch (\RuntimeException|\InvalidArgumentException|\DomainException) {
                    $this->error('Elo rollover was refused; inspect baseline, version, target and season evidence.');

                    return Command::FAILURE;
                }
            } else {
                $validatedSeason = filter_var($targetSeason, FILTER_VALIDATE_INT);
                if ($validatedSeason === false) {
                    $this->error('A valid explicit rollover season is required.');

                    return Command::FAILURE;
                }
                try {
                    $this->applyRegressionTowardMean($validatedSeason);
                } catch (EloAdmissionRefused $exception) {
                    $this->reportAdmissionRefusal($exception);

                    return Command::FAILURE;
                }
            }
        }

        // Build query for completed games
        $gameModel = $this->getGameModel();
        $query = $gameModel::query()
            ->when($coordinated, fn (Builder $finals) => $finals->whereIn('status', GameData::finalStatuses()),
                fn (Builder $finals) => $finals->where('status', 'STATUS_FINAL'))
            ->with(['homeTeam', 'awayTeam'])
            ->orderBy('game_date')
            ->when($coordinated, fn (Builder $ordered) => $ordered->orderBy('game_time'))
            ->orderBy('id');

        // Filter to analytics-eligible season types (e.g., exclude spring training)
        $analyticsTypes = $this->getAnalyticsSeasonTypes();
        if (! $coordinated && $analyticsTypes) {
            $query->whereIn('season_type', $analyticsTypes);
        }

        if (! $coordinated) {
            $this->applyAdditionalAnalyticsFilters($query);
        }

        // Apply filters
        if ($season = $this->option('season')) {
            $query->where('season', $season);
        }

        if ($this->hasOption('week') && ($week = $this->option('week'))) {
            $query->where('week', $week);
        }

        if ($fromDate = $this->option('from-date')) {
            $query->where('game_date', '>=', $fromDate);
        }

        if ($toDate = $this->option('to-date')) {
            $query->where('game_date', '<=', $toDate);
        }

        if ($coordinated) {
            $gameIds = (clone $query)->limit(EloEligibilityPolicy::LIMITS['games'] + 1)->toBase()->pluck('id');
            if ($gameIds->count() > EloEligibilityPolicy::LIMITS['games']) {
                $this->error('Guarded Elo command game budget exceeded: considered '.$gameIds->count().'; no games applied.');

                return Command::FAILURE;
            }
            $query->whereIn('id', $gameIds->all());
        }
        $games = $query->get();
        $excluded = 0;
        if ($coordinated) {
            if ($games->count() > EloEligibilityPolicy::LIMITS['games']) {
                $this->error('Guarded Elo command game budget exceeded: considered '.$games->count().'; no games applied.');

                return Command::FAILURE;
            }
            $eligibility = app(EloEligibilityPolicy::class);
            foreach ($games as $key => $game) {
                $classification = $eligibility->classify($coordinatedSport, $game->getRawOriginal('season_type'));
                if ($classification === 'excluded') {
                    $games->forget($key);
                    $excluded++;

                    continue;
                }
                if ($classification !== 'competitive') {
                    $this->error('Guarded Elo source reconciliation required: unknown final season type; considered '.$games->count().' games; no games applied.');

                    return Command::FAILURE;
                }
                try {
                    app(EloSourceContext::class)->source($coordinatedSport, $game, []);
                } catch (\Throwable) {
                    $this->error('Guarded Elo source reconciliation required: incomplete observed final facts; considered '.$games->count().' games; no games applied.');

                    return Command::FAILURE;
                }
            }
        }

        $covered = 0;
        if ($coordinated && $games->isNotEmpty()) {
            try {
                $pending = $this->pendingCoordinatedGames($games);
                $covered = $games->count() - $pending->count();
                $games = $pending;
            } catch (EloAdmissionRefused $exception) {
                $this->reportAdmissionRefusal($exception);

                return Command::FAILURE;
            } catch (\RuntimeException $exception) {
                $this->error($exception->getMessage());

                return Command::FAILURE;
            }
        }

        if ($games->isEmpty()) {
            if ($covered > 0) {
                $this->info("Verified {$covered} covered games; no new Elo history required.");

                return Command::SUCCESS;
            }
            $this->warn('No completed games found matching the criteria.');

            return Command::SUCCESS;
        }

        $this->info("Calculating Elo for {$games->count()} completed games...");

        $bar = $this->output->createProgressBar($games->count());
        $bar->start();

        $processed = 0;
        $skipped = $excluded + $covered;

        foreach ($games as $game) {
            try {
                $result = $calculateElo->execute($game, skipIfExists: ! $this->option('reset'));
            } catch (EloAdmissionRefused $exception) {
                $this->newLine();
                $this->reportAdmissionRefusal($exception);

                return Command::FAILURE;
            }

            if ($result['skipped']) {
                $skipped++;
            } else {
                $processed++;
            }

            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);

        $this->info("Processed {$processed} games.");
        $this->comment($coordinated
            ? "Skipped {$skipped} games (stored receipts, excluded types or explicit reviewed baseline cutoffs; no new history)."
            : "Skipped {$skipped} games (already calculated).");

        return Command::SUCCESS;
    }

    /** Audit the covered graph once; pending games still use the ordinary guarded writer. */
    protected function pendingCoordinatedGames(Collection $games): Collection
    {
        $sport = strtolower($this->getSportName());
        if (! in_array($sport, ['cbb', 'wcbb'], true)) {
            return $games;
        }
        $teamModel = $this->getTeamModel();
        $connection = (new $teamModel)->getConnection();
        if ($connection->transactionLevel() !== 0 || $connection->getPdo()->inTransaction()) {
            throw new EloAdmissionRefused('elo_command_requires_standalone_entry', [], []);
        }
        $season = (int) $this->option('season');
        $definition = app(EloSportRegistry::class)->resolve($sport, 'team');
        $protocol = app(EloWriterProtocol::class);
        $sources = app(EloSourceContext::class);
        $clocks = app(EloSqlClockPolicy::class);
        $clock = $clocks->capture($connection);
        $teamIds = $games->flatMap(fn (Model $game): array => [(int) $game->home_team_id, (int) $game->away_team_id])
            ->unique()->sort()->values()->all();

        return $connection->transaction(function () use ($connection, $games, $season, $definition, $protocol, $sources, $clocks, $clock, $teamIds, $sport, $teamModel): Collection {
            $clocks->assertUnchanged($clock, $connection);
            $protocol->lockGate($connection, $sport, $definition);
            $sources->beginObservation();
            $locked = $sources->lockGames($connection, $sport, $definition, ['team' => $teamIds],
                $games->modelKeys(), $season, [$season]);
            $eligibility = app(EloEligibilityPolicy::class);
            foreach ($games as $requested) {
                $game = $locked['games'][$requested->id] ?? null;
                // Forced target rows must not bypass the classification checked before locking.
                if ($game === null || $eligibility->classify($sport, $game->getRawOriginal('season_type')) !== 'competitive') {
                    $sources->refuse('eligibility_changed_outside_planned_sources', (int) $requested->id);
                }
            }
            $teams = $teamModel::on($connection->getName())->whereIn('id', $teamIds)->orderBy('id')->lockForUpdate()->get();
            if ($teams->count() !== count($teamIds)) {
                $sources->refuse('command_batch_participants_changed');
            }
            $heads = [];
            foreach ($teams as $team) {
                $head = $protocol->lockHead($connection, $sport, 'team', $team, $definition);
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
            $sources->verifyDependencies($connection, $sport, $definition, $locked, array_values($heads));

            $pending = $games->filter(function (Model $requested) use ($locked, $heads, $cutoffs, $season, $sources): bool {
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

    protected function applyAdditionalAnalyticsFilters(Builder $query): void {}

    protected function seasonAlreadyInitialized(int $season): bool
    {
        $eloRatingModel = $this->getEloRatingModel();

        return $eloRatingModel::query()
            ->where('season', $season)
            ->exists();
    }

    protected function applyRegressionTowardMean(?int $targetSeason = null): void
    {
        if ($targetSeason === null) {
            throw new EloAdmissionRefused('legacy_rollover_explicit_season_required', [], []);
        }
        $sport = strtolower($this->getSportName());
        $result = app(EloLegacySeasonRollover::class)->execute($sport, $targetSeason, $this->getDefaultElo(),
            (float) config($sport.'.elo.offseason_regression_factor', 0.3));
        $this->info('Season regression completed: '.$result['changed'].' changed, '.$result['reused'].' reused.');
        if ($result['unreceipted_history_preserved'] > 0) {
            $this->comment('Existing historical ratings were retained without creating new rollover receipts.');
        }
    }
}
