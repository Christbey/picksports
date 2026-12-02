<?php

namespace App\Actions\MLB;

use App\Actions\Sports\AbstractEloCalculator;
use App\Exceptions\EloAdmissionRefused;
use App\Models\MLB\EloRating;
use App\Models\MLB\Game;
use App\Models\MLB\PitcherEloRating;
use App\Models\MLB\Player;
use App\Models\MLB\PlayerStat;
use App\Models\MLB\Team;
use App\Services\Sports\Elo\EloAdmissionMode;
use App\Services\Sports\Elo\EloCoordinatedWriter;
use App\Services\Sports\Elo\EloLegacyPersistence;
use App\Services\Sports\Elo\EloLegacySourceAdmission;
use App\Services\Sports\Elo\MlbLegacySourceAdmission;
use App\Support\ESPN\ObservedStatValue;
use DomainException;
use Illuminate\Database\Eloquent\Model;

class CalculateElo extends AbstractEloCalculator
{
    protected const SPORT_KEY = 'mlb';

    protected const ELO_RATING_MODEL = EloRating::class;

    /**
     * Execute Elo calculation for MLB (handles both team and pitcher Elo)
     */
    public function execute(Model $game, bool $skipIfExists = true): array
    {
        if (! $game instanceof Game || $game->getTable() !== (new Game)->getTable() || $game->getKeyName() !== 'id') {
            throw new EloAdmissionRefused('legacy_game_target_mismatch', [], []);
        }
        if ($game->exists && $game->getKey() !== null
            && in_array($this->getSport(), ['nfl', 'nba', 'mlb', 'cbb', 'wcbb'], true)
            && ($game->getConnection()->transactionLevel() !== 0 || $game->getConnection()->getPdo()->inTransaction())) {
            throw new EloAdmissionRefused('elo_foreign_transaction_requires_standalone_entry', [], []);
        }
        if (app(EloAdmissionMode::class)->managed('mlb', $game->getConnection())) {
            return app(EloCoordinatedWriter::class)->execute('mlb', $game, $this);
        }
        if (! $game->exists || $game->getKey() === null) {
            if ($game->status !== 'STATUS_FINAL' || $game->home_score === null || $game->away_score === null) {
                return $this->executeLegacyMlb($game, $skipIfExists);
            }
            throw new EloAdmissionRefused('legacy_persisted_game_required', [], []);
        }
        // Validate changed malformed observations without Eloquent's numeric-string dirty comparison (which cannot stringify NAN).
        $attributes = $game->getAttributes();
        $original = $game->getRawOriginal();
        foreach (['home_score', 'away_score'] as $scoreField) {
            $value = $attributes[$scoreField] ?? null;
            if (array_key_exists($scoreField, $attributes) === array_key_exists($scoreField, $original)
                && $value === ($original[$scoreField] ?? null)) {
                continue;
            }
            try {
                ObservedStatValue::integer($value);
            } catch (DomainException) {
                return ['home_team_change' => 0, 'away_team_change' => 0,
                    'home_pitcher_change' => 0, 'away_pitcher_change' => 0,
                    'skipped' => true, 'reason' => 'missing_or_invalid_final_scores'];
            }
        }
        $connection = $game->getConnection();
        $pdo = $connection->getPdo();
        $id = $game->getKey();

        $entry = app(EloLegacySourceAdmission::class);
        $source = app(MlbLegacySourceAdmission::class);

        return $entry->runOwned($connection, $pdo, function () use ($connection, $pdo, $game, $skipIfExists, $entry, $source): array {
            $entry->lockGate($game, 'mlb', $connection, $pdo);
            $current = $source->lockCurrent($game, $connection, $pdo);
            $id = $current->getKey();
            if ($current->getConnection() !== $connection || $connection->getPdo() !== $pdo) {
                throw new EloAdmissionRefused('legacy_connection_changed', [], []);
            }
            try {
                ObservedStatValue::integer($current->home_score);
                ObservedStatValue::integer($current->away_score);
            } catch (DomainException) {
                return $this->executeLegacyMlb($current, $skipIfExists);
            }
            if ($current->status !== 'STATUS_FINAL') {
                return $this->executeLegacyMlb($current, $skipIfExists);
            }
            // Source identity/range locks precede entity locks; only required scalar columns are loaded.
            $stats = PlayerStat::on($connection->getName())->where('game_id', $id)->where('stat_type', 'pitching')
                ->orderBy('id')->lockForUpdate()->limit(10001)->get(['id', 'game_id', 'team_id', 'player_id', 'stat_type', 'innings_pitched']);
            if ($stats->count() > 10000 || $stats->contains(fn ($row) => $row->getConnection() !== $connection)) {
                throw new EloAdmissionRefused('legacy_pitching_source_scope', [], []);
            }
            $selected = [];
            foreach ([$current->home_team_id, $current->away_team_id] as $teamId) {
                $selected[$teamId] = PlayerStat::on($connection->getName())->where('game_id', $id)->where('team_id', $teamId)
                    ->where('stat_type', 'pitching')->whereNotNull('innings_pitched')->orderByDesc('innings_pitched')
                    ->lockForUpdate()->first(['id', 'player_id']);
                if ($selected[$teamId] !== null && ! $stats->contains('id', $selected[$teamId]->id)) {
                    throw new EloAdmissionRefused('legacy_pitching_source_changed', [], []);
                }
            }
            $teams = Team::on($connection->getName())->whereIn('id', [$current->home_team_id, $current->away_team_id])
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $current->setRelation('homeTeam', $teams->get($current->home_team_id));
            $current->setRelation('awayTeam', $teams->get($current->away_team_id));
            if ($current->home_team_id !== null && $current->away_team_id !== null
                && (int) $current->home_team_id === (int) $current->away_team_id) {
                throw new EloAdmissionRefused('legacy_team_identity_invalid', [], []);
            }
            if ($teams->count() !== 2) {
                return $this->executeLegacyMlb($current, $skipIfExists);
            }
            if ($teams->contains(fn ($team) => $team->getConnection() !== $connection)) {
                throw new EloAdmissionRefused('legacy_team_identity_invalid', [], []);
            }
            $playerIds = collect($selected)->filter()->pluck('player_id')->filter()->unique()->sort()->values();
            $players = Player::on($connection->getName())->whereIn('id', $playerIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($players->contains(fn ($player) => $player->getConnection() !== $connection)) {
                throw new EloAdmissionRefused('legacy_pitcher_connection_changed', [], []);
            }
            $pitchers = [];
            foreach ($selected as $teamId => $stat) {
                $pitchers[$teamId] = $stat === null ? null : $players->get($stat->player_id);
            }
            $current->setRelation('legacyEloPitchers', $pitchers);
            $already = $this->eloAlreadyCalculated($current, $current->homeTeam, $current->awayTeam);
            $pitcherRows = PitcherEloRating::on($connection->getName())->where('game_id', $id)->orderBy('id')
                ->lockForUpdate()->limit(3)->get(['id', 'player_id', 'team_id']);
            $expected = [];
            if (count(array_filter($pitchers)) === 2) {
                foreach ($pitchers as $teamId => $pitcher) {
                    $expected[(int) $pitcher->id] = (int) $teamId;
                }
                if (count($expected) !== 2) {
                    throw new EloAdmissionRefused('legacy_pitcher_identity_invalid', [], []);
                }
            }
            if ((! $already && $pitcherRows->isNotEmpty()) || ($already && ($pitcherRows->count() !== count($expected)
                || $pitcherRows->contains(fn ($row) => ($expected[(int) $row->player_id] ?? null) !== (int) $row->team_id)))) {
                throw new EloAdmissionRefused('legacy_pitcher_history_pair_invalid', [], []);
            }
            if (! $skipIfExists || ! $already) {
                app(EloLegacyPersistence::class)->requireLegacyLineageAdmission($current, EloRating::class, $teams->keys()->all());
                if (count($expected) === 2) {
                    $priorPitcher = PitcherEloRating::on($connection->getName())->whereIn('player_id', array_keys($expected))
                        ->where(fn ($query) => $query->where('game_id', '!=', $id)->orWhereNull('game_id'))
                        ->orderBy('id')->lockForUpdate()->limit(1)->first(['id']);
                    if ($priorPitcher !== null) {
                        throw new EloAdmissionRefused('legacy_unreceipted_pitcher_lineage_requires_cutover', [], []);
                    }
                }
            }
            $result = $this->executeLegacyMlb($current, $skipIfExists);
            $source->verifyFinal($current, $pitchers);
            if ($current->getConnection() !== $connection || $connection->getPdo() !== $pdo) {
                throw new EloAdmissionRefused('legacy_connection_changed', [], []);
            }

            return $result;
        });
    }

    private function executeLegacyMlb(Model $game, bool $skipIfExists): array
    {
        if ($game->status !== 'STATUS_FINAL') {
            return [
                'home_team_change' => 0,
                'away_team_change' => 0,
                'home_pitcher_change' => 0,
                'away_pitcher_change' => 0,
                'skipped' => false,
            ];
        }

        try {
            ObservedStatValue::integer($game->home_score);
            ObservedStatValue::integer($game->away_score);
        } catch (DomainException) {
            return ['home_team_change' => 0, 'away_team_change' => 0,
                'home_pitcher_change' => 0, 'away_pitcher_change' => 0,
                'skipped' => true, 'reason' => 'missing_or_invalid_final_scores'];
        }

        $homeTeam = $game->homeTeam;
        $awayTeam = $game->awayTeam;

        if (! $homeTeam || ! $awayTeam) {
            return [
                'home_team_change' => 0,
                'away_team_change' => 0,
                'home_pitcher_change' => 0,
                'away_pitcher_change' => 0,
                'skipped' => false,
            ];
        }

        // Check if Elo has already been calculated for this game
        if ($skipIfExists && $this->eloAlreadyCalculated($game, $homeTeam, $awayTeam)) {
            return [
                'home_team_change' => 0,
                'away_team_change' => 0,
                'home_pitcher_change' => 0,
                'away_pitcher_change' => 0,
                'skipped' => true,
            ];
        }

        // Identify starting pitchers
        $homeStartingPitcher = $this->getStartingPitcher($game, $homeTeam);
        $awayStartingPitcher = $this->getStartingPitcher($game, $awayTeam);

        // Calculate team Elo changes
        $teamEloResult = $this->calculateTeamElo($game, $homeTeam, $awayTeam);

        // Calculate pitcher Elo changes (if pitchers exist)
        $pitcherEloResult = $this->calculatePitcherElo(
            $game,
            $homeStartingPitcher,
            $awayStartingPitcher,
            $teamEloResult['home_won']
        );

        return [
            'home_team_change' => $teamEloResult['home_change'],
            'away_team_change' => $teamEloResult['away_change'],
            'home_team_new_elo' => $teamEloResult['home_new_elo'],
            'away_team_new_elo' => $teamEloResult['away_new_elo'],
            'home_pitcher_change' => $pitcherEloResult['home_change'],
            'away_pitcher_change' => $pitcherEloResult['away_change'],
            'home_pitcher_new_elo' => $pitcherEloResult['home_new_elo'] ?? null,
            'away_pitcher_new_elo' => $pitcherEloResult['away_new_elo'] ?? null,
            'skipped' => false,
        ];
    }

    /** Non-persisting counterpart for the coordinated transaction; observed ties score one half. */
    public function previewPitcherChanges(Model $game, int|float $homeElo, int|float $awayElo): array
    {
        ObservedStatValue::integer($game->home_score);
        ObservedStatValue::integer($game->away_score);
        $expected = $this->calculateExpectedScore($homeElo + (float) config('mlb.elo.pitcher_home_field_advantage'), $awayElo);
        $actual = $game->home_score == $game->away_score ? 0.5 : ($game->home_score > $game->away_score ? 1.0 : 0.0);
        $factor = $this->calculatePitcherKFactor($game);
        $homeChange = round($factor * ($actual - $expected), 1);
        $awayChange = round($factor * ((1 - $actual) - (1 - $expected)), 1);

        return ['home_change' => $homeChange, 'away_change' => $awayChange,
            'home_new_elo' => (int) round($homeElo + $homeChange), 'away_new_elo' => (int) round($awayElo + $awayChange)];
    }

    protected function getStartingPitcher(Game $game, Team $team): ?Player
    {
        if (! $game->relationLoaded('legacyEloPitchers')) {
            throw new EloAdmissionRefused('legacy_pitching_context_missing', [], []);
        }

        return $game->getRelation('legacyEloPitchers')[$team->id] ?? null;
    }

    protected function calculateTeamElo(Game $game, Team $homeTeam, Team $awayTeam): array
    {
        // Get current Elo ratings
        $defaultElo = config('mlb.elo.default_rating');
        $homeElo = $homeTeam->elo_rating ?? $defaultElo;
        $awayElo = $awayTeam->elo_rating ?? $defaultElo;

        // Adjust for home field advantage
        $adjustedHomeElo = $homeElo + config('mlb.elo.home_field_advantage');

        // Calculate expected win probabilities
        $homeExpected = $this->calculateExpectedScore($adjustedHomeElo, $awayElo);
        $awayExpected = 1 - $homeExpected;

        // Determine actual scores (1 for win, 0 for loss)
        $homeWon = $game->home_score > $game->away_score;
        $homeActual = $homeWon ? 1 : 0;
        $awayActual = 1 - $homeActual;

        // Calculate K-factor with margin of victory and playoff multiplier
        $kFactor = $this->calculateKFactor($game);

        // Calculate Elo changes
        $homeChange = round($kFactor * ($homeActual - $homeExpected), 1);
        $awayChange = round($kFactor * ($awayActual - $awayExpected), 1);

        // Update team Elo ratings
        $newHomeElo = round($homeElo + $homeChange);
        $newAwayElo = round($awayElo + $awayChange);

        app(EloLegacyPersistence::class)->updateRating($homeTeam, $newHomeElo, $game->getConnection());
        app(EloLegacyPersistence::class)->updateRating($awayTeam, $newAwayElo, $game->getConnection());

        // Save Elo history
        $this->saveEloHistory($homeTeam, $game, $newHomeElo, $homeChange);
        $this->saveEloHistory($awayTeam, $game, $newAwayElo, $awayChange);

        return [
            'home_change' => $homeChange,
            'away_change' => $awayChange,
            'home_new_elo' => $newHomeElo,
            'away_new_elo' => $newAwayElo,
            'home_won' => $homeWon,
        ];
    }

    protected function calculatePitcherElo(
        Game $game,
        ?Player $homeStartingPitcher,
        ?Player $awayStartingPitcher,
        bool $homeWon
    ): array {
        $result = [
            'home_change' => 0,
            'away_change' => 0,
        ];

        // If either pitcher is missing, we can't calculate pitcher Elo
        if (! $homeStartingPitcher || ! $awayStartingPitcher) {
            return $result;
        }

        // Get current pitcher Elo ratings
        $defaultElo = config('mlb.elo.default_rating');
        $homeElo = $homeStartingPitcher->elo_rating ?? $defaultElo;
        $awayElo = $awayStartingPitcher->elo_rating ?? $defaultElo;

        // Pitcher Elo uses its own HFA (default 0 — pitchers don't get home advantage)
        $pitcherHfa = config('mlb.elo.pitcher_home_field_advantage');
        $adjustedHomeElo = $homeElo + $pitcherHfa;

        // Calculate expected win probabilities
        $homeExpected = $this->calculateExpectedScore($adjustedHomeElo, $awayElo);
        $awayExpected = 1 - $homeExpected;

        // Use game outcome (pitchers win/lose with their team)
        $homeActual = $homeWon ? 1 : 0;
        $awayActual = 1 - $homeActual;

        // Use pitcher-specific K-factor
        $kFactor = $this->calculatePitcherKFactor($game);

        // Calculate Elo changes
        $homeChange = round($kFactor * ($homeActual - $homeExpected), 1);
        $awayChange = round($kFactor * ($awayActual - $awayExpected), 1);

        // Update pitcher Elo ratings
        $newHomeElo = round($homeElo + $homeChange);
        $newAwayElo = round($awayElo + $awayChange);

        app(EloLegacyPersistence::class)->updateRating($homeStartingPitcher, $newHomeElo, $game->getConnection());
        app(EloLegacyPersistence::class)->updateRating($awayStartingPitcher, $newAwayElo, $game->getConnection());

        // Save pitcher Elo history with team context
        $homeTeam = $game->homeTeam;
        $awayTeam = $game->awayTeam;
        $this->savePitcherEloHistory($homeStartingPitcher, $game, $newHomeElo, $homeChange, $homeTeam);
        $this->savePitcherEloHistory($awayStartingPitcher, $game, $newAwayElo, $awayChange, $awayTeam);

        $result['home_change'] = $homeChange;
        $result['away_change'] = $awayChange;
        $result['home_new_elo'] = $newHomeElo;
        $result['away_new_elo'] = $newAwayElo;

        return $result;
    }

    protected function calculatePitcherKFactor(Model $game): float
    {
        $kFactor = config('mlb.elo.pitcher_k_factor');
        $kFactor = $this->applyPlayoffMultiplier($game, (float) $kFactor);

        // Apply dampened margin of victory multiplier
        $marginMultiplier = $this->calculateMarginMultiplier($game);
        $dampening = config('mlb.elo.pitcher_margin_dampening');
        $dampenedMultiplier = 1.0 + (($marginMultiplier - 1.0) * $dampening);
        $kFactor *= $dampenedMultiplier;

        return $kFactor;
    }

    protected function calculateKFactor(Model $game): float
    {
        return $this->calculateStandardKFactor($game);
    }

    protected function isPlayoffGame(Model $game): bool
    {
        return $this->gameMatchesSeasonType($game, config('mlb.season.types.postseason'));
    }

    protected function calculateMarginMultiplier(Model $game): float
    {
        $margin = abs($game->home_score - $game->away_score);
        $multipliers = config('mlb.elo.margin_multipliers', []);

        return $this->resolveMarginMultiplier($margin, $multipliers);
    }

    protected function savePitcherEloHistory(Player $pitcher, Game $game, int $newElo, float $eloChange, ?Team $team = null): void
    {
        $connection = $game->getConnection();
        $prototype = (new PitcherEloRating)->setConnection($connection->getName());
        // A forced recalculation updates its per-game receipt; it does not invent an extra start.
        $priorStarts = $prototype->newQuery()->where('player_id', $pitcher->id)->where('season', $game->season)
            ->where(fn ($query) => $query->whereNull('game_id')->orWhere('game_id', '<>', $game->id))
            ->orderBy('id')->lockForUpdate()->limit(10001)->get(['id']);
        if ($priorStarts->count() > 10000) {
            throw new EloAdmissionRefused('legacy_pitcher_history_scope', [], []);
        }
        app(EloLegacyPersistence::class)->history($prototype, $connection,
            ['player_id' => $pitcher->id, 'game_id' => $game->id], [
                'team_id' => $team?->id, 'season' => $game->season, 'date' => $game->game_date,
                'elo_rating' => $newElo, 'elo_change' => $eloChange, 'games_started' => $priorStarts->count() + 1,
            ]);
    }

    /**
     * Apply offseason regression to mean for a team's Elo rating
     */
    public function applyTeamRegression(Team $team, ?float $regressionFactor = null): int
    {
        if (app(EloAdmissionMode::class)->managed('mlb', $team->getConnection())) {
            throw new \RuntimeException('Use the coordinated explicit-season MLB rollover; unversioned regression is refused.');
        }
        $regressionFactor ??= config('mlb.elo.team_regression_factor');
        $connection = $team->getConnection();

        return $connection->transaction(function () use ($team, $connection, $regressionFactor): int {
            $current = Team::on($connection->getName())->whereKey($team->id)->lockForUpdate()->firstOrFail();
            $defaultElo = config('mlb.elo.default_rating');
            $currentElo = $current->elo_rating ?? $defaultElo;
            $regressedElo = round($currentElo + ($regressionFactor * ($defaultElo - $currentElo)));
            app(EloLegacyPersistence::class)->updateRating($current, $regressedElo, $connection);
            $team->setRawAttributes($current->getAttributes(), true);

            return $regressedElo;
        });
    }

    /**
     * Apply offseason regression to mean for a pitcher's Elo rating
     * Uses a stronger regression factor since pitcher performance is more volatile
     */
    public function applyPitcherRegression(Player $pitcher, ?float $regressionFactor = null): int
    {
        if (app(EloAdmissionMode::class)->managed('mlb', $pitcher->getConnection())) {
            throw new \RuntimeException('Use the coordinated explicit-season MLB rollover; unversioned regression is refused.');
        }
        $regressionFactor ??= config('mlb.elo.pitcher_regression_factor');
        $connection = $pitcher->getConnection();

        return $connection->transaction(function () use ($pitcher, $connection, $regressionFactor): int {
            $current = Player::on($connection->getName())->whereKey($pitcher->id)->lockForUpdate()->firstOrFail();
            $defaultElo = config('mlb.elo.default_rating');
            $currentElo = $current->elo_rating ?? $defaultElo;
            $regressedElo = round($currentElo + ($regressionFactor * ($defaultElo - $currentElo)));
            app(EloLegacyPersistence::class)->updateRating($current, $regressedElo, $connection);
            $pitcher->setRawAttributes($current->getAttributes(), true);

            return $regressedElo;
        });
    }
}
