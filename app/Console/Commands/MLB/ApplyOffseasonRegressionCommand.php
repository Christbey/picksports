<?php

namespace App\Console\Commands\MLB;

use App\Actions\MLB\CalculateElo;
use App\Exceptions\EloAdmissionRefused;
use App\Models\MLB\Player;
use App\Models\MLB\Team;
use App\Services\Sports\Elo\EloAdmissionMode;
use App\Services\Sports\Elo\EloSeasonRollover;
use Illuminate\Console\Command;

class ApplyOffseasonRegressionCommand extends Command
{
    protected $signature = 'mlb:apply-offseason-regression
                            {--team-factor=0.33 : Regression factor for teams (default 1/3)}
                            {--pitcher-factor=0.40 : Regression factor for pitchers (default 0.40)}
                            {--season= : Explicit target season required by the coordinated writer}';

    protected $description = 'Apply offseason regression to MLB team and pitcher Elo ratings';

    public function handle(): int
    {
        $teamFactor = filter_var($this->option('team-factor'), FILTER_VALIDATE_FLOAT);
        $pitcherFactor = filter_var($this->option('pitcher-factor'), FILTER_VALIDATE_FLOAT);
        if ($teamFactor === false || $pitcherFactor === false || ! is_finite($teamFactor) || ! is_finite($pitcherFactor)
            || $teamFactor < 0 || $teamFactor > 1 || $pitcherFactor < 0 || $pitcherFactor > 1) {
            $this->error('Regression factors must be finite numbers between zero and one.');

            return self::FAILURE;
        }
        try {
            $entry = (new Team)->getConnection();
            if ($entry->transactionLevel() !== 0 || $entry->getPdo()->inTransaction()) {
                throw new EloAdmissionRefused('legacy_regression_requires_standalone_entry', [], []);
            }
            $coordinated = app(EloAdmissionMode::class)->managed('mlb', (new Team)->getConnection());
        } catch (EloAdmissionRefused $exception) {
            $this->error(json_encode($exception->context(), JSON_THROW_ON_ERROR));

            return self::FAILURE;
        } catch (\RuntimeException) {
            $this->error('Durably admitted MLB Elo cannot fall back to disabled legacy regression.');

            return self::FAILURE;
        }
        if ($coordinated) {
            $season = filter_var($this->option('season'), FILTER_VALIDATE_INT);
            if ($season === false) {
                $this->error('The coordinated MLB rollover requires an explicit target --season.');

                return self::FAILURE;
            }
            try {
                $result = app(EloSeasonRollover::class)->execute('mlb', $season,
                    ['team' => $this->option('team-factor'), 'pitcher' => $this->option('pitcher-factor')]);
            } catch (\RuntimeException|\InvalidArgumentException|\DomainException) {
                $this->error('MLB rollover was refused; inspect baseline, version, target and season evidence.');

                return self::FAILURE;
            }
            $this->info('Coordinated MLB rollover completed: '.$result['changed_entities'].' changed; '.$result['reused_entities'].' reused.');

            return self::SUCCESS;
        }
        $connection = (new Team)->getConnection();
        $pdo = $connection->getPdo();
        if ((new Player)->getConnection() !== $connection) {
            throw new EloAdmissionRefused('legacy_regression_connection_mismatch', [], []);
        }

        $result = $connection->transaction(function () use ($teamFactor, $pitcherFactor, $connection, $pdo): int {
            if (app(EloAdmissionMode::class)->managed('mlb', $connection)) {
                throw new EloAdmissionRefused('legacy_regression_cannot_write_managed_state', [], []);
            }
            // Bounded explicit manual-operation inventory; no projection writes before complete admission.
            $teamLimit = 1000;
            $pitcherLimit = 20000;
            $batchSize = 128;
            $teams = Team::on($connection->getName())->orderBy('id')->lockForUpdate()->limit($teamLimit + 1)
                ->get(['id', 'elo_rating', 'location', 'name']);
            if ($teams->count() > $teamLimit || $teams->contains(fn ($team) => $team->getConnection() !== $connection)) {
                throw new EloAdmissionRefused('legacy_regression_team_scope', [], []);
            }
            $pitcherCount = Player::on($connection->getName())->whereNotNull('elo_rating')->count();
            if ($pitcherCount > $pitcherLimit) {
                throw new EloAdmissionRefused('legacy_regression_pitcher_scope', [], []);
            }
            $pitcherIds = [];
            $lastId = 0;
            do {
                $batch = Player::on($connection->getName())->whereNotNull('elo_rating')->where('id', '>', $lastId)
                    ->orderBy('id')->lockForUpdate()->limit($batchSize)->get(['id']);
                foreach ($batch as $player) {
                    if ($player->getConnection() !== $connection || ! is_int($player->id) || $player->id <= $lastId) {
                        throw new EloAdmissionRefused('legacy_regression_pitcher_identity', [], []);
                    }
                    $pitcherIds[] = $player->id;
                    $lastId = $player->id;
                    if (count($pitcherIds) > $pitcherLimit) {
                        throw new EloAdmissionRefused('legacy_regression_pitcher_scope', [], []);
                    }
                }
            } while ($batch->count() === $batchSize);
            if (count($pitcherIds) !== $pitcherCount || $connection->getPdo() !== $pdo) {
                throw new EloAdmissionRefused('legacy_regression_roster_changed', [], []);
            }
            $calculateElo = new CalculateElo;
            $this->info('Applying regression to team Elo ratings...');
            $teamChanges = [];
            foreach ($teams as $team) {
                if ($team->elo_rating === null) {
                    continue;
                }
                $oldElo = $team->elo_rating;
                $newElo = $calculateElo->applyTeamRegression($team, $teamFactor);
                $change = $newElo - $oldElo;
                $teamChanges[] = ["{$team->location} {$team->name}", $oldElo, $newElo, $change > 0 ? "+{$change}" : $change];
            }
            $this->table(['Team', 'Old Elo', 'New Elo', 'Change'], $teamChanges);
            $this->newLine();
            $this->info('Applying regression to pitcher Elo ratings...');
            $this->info("Processing {$pitcherCount} pitchers...");
            if (Player::on($connection->getName())->whereNotNull('elo_rating')->count() !== $pitcherCount) {
                throw new EloAdmissionRefused('legacy_regression_roster_changed', [], []);
            }
            $bar = $this->output->createProgressBar($pitcherCount);
            $bar->start();
            foreach (array_chunk($pitcherIds, $batchSize) as $ids) {
                $pitchers = Player::on($connection->getName())->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id', 'elo_rating']);
                if ($pitchers->count() !== count($ids) || $pitchers->contains(fn ($player) => $player->elo_rating === null || $player->getConnection() !== $connection)) {
                    throw new EloAdmissionRefused('legacy_regression_roster_changed', [], []);
                }
                foreach ($pitchers as $pitcher) {
                    $calculateElo->applyPitcherRegression($pitcher, $pitcherFactor);
                    $bar->advance();
                }
            }
            $bar->finish();
            $this->newLine(2);
            if ($connection->getPdo() !== $pdo) {
                throw new EloAdmissionRefused('legacy_regression_connection_changed', [], []);
            }

            return Command::SUCCESS;
        });
        $this->info('Regression applied successfully!');
        $this->info("Team regression factor: {$teamFactor} (1/3 toward mean)");
        $this->info("Pitcher regression factor: {$pitcherFactor} (40% toward mean)");

        return $result;
    }
}
