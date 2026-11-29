<?php

namespace App\Actions\Sports;

use App\Exceptions\EloAdmissionRefused;
use App\Models\NFL\Game;
use App\Services\Sports\Elo\EloAdmissionMode;
use App\Services\Sports\Elo\EloCoordinatedWriter;
use App\Services\Sports\Elo\EloLegacyPersistence;
use App\Services\Sports\Elo\EloLegacySourceAdmission;
use Illuminate\Database\Eloquent\Model;

abstract class AbstractEloCalculator
{
    protected const SPORT_KEY = '';

    protected const ELO_RATING_MODEL = Model::class;

    /**
     * Get the sport identifier for config lookups (e.g., 'nba', 'nfl')
     */
    protected function getSport(): string
    {
        if (static::SPORT_KEY === '') {
            throw new \RuntimeException('SPORT_KEY must be defined on elo calculator.');
        }

        return static::SPORT_KEY;
    }

    /**
     * Get the EloRating model class for this sport
     */
    protected function getEloRatingModel(): string
    {
        if (static::ELO_RATING_MODEL === Model::class) {
            throw new \RuntimeException('ELO_RATING_MODEL must be defined on elo calculator.');
        }

        return static::ELO_RATING_MODEL;
    }

    /**
     * Calculate sport-specific K-factor
     */
    abstract protected function calculateKFactor(Model $game): float;

    /**
     * Determine if game is a playoff game (sport-specific logic)
     */
    abstract protected function isPlayoffGame(Model $game): bool;

    /**
     * Calculate margin of victory multiplier (sport-specific logic)
     */
    abstract protected function calculateMarginMultiplier(Model $game): float;

    protected function applyPlayoffMultiplier(Model $game, float $value): float
    {
        if (! $this->isPlayoffGame($game)) {
            return $value;
        }

        $sport = $this->getSport();

        return $value * (float) config("{$sport}.elo.playoff_multiplier", 1.0);
    }

    protected function calculateStandardKFactor(Model $game, string $baseKey = 'base_k_factor'): float
    {
        $sport = $this->getSport();
        $kFactor = (float) config("{$sport}.elo.{$baseKey}");
        $kFactor = $this->applyPlayoffMultiplier($game, $kFactor);
        $kFactor *= $this->calculateMarginMultiplier($game);

        return $kFactor;
    }

    protected function applyRecencyWeekMultiplier(Model $game, float $kFactor, mixed $regularSeasonType): float
    {
        $sport = $this->getSport();
        $week = (int) ($game->week ?? 0);
        $recencyWeeks = (int) config("{$sport}.elo.recency_weeks", 0);

        if ($week < 1 || $week > $recencyWeeks || ! $this->gameMatchesSeasonType($game, $regularSeasonType)) {
            return $kFactor;
        }

        return $kFactor * (float) config("{$sport}.elo.recency_multiplier", 1.0);
    }

    protected function gameMatchesSeasonType(Model $game, mixed $seasonType): bool
    {
        return in_array((string) $game->season_type, $this->resolveSeasonTypeCandidates($seasonType), true);
    }

    /**
     * @return array<int, string>
     */
    protected function resolveSeasonTypeCandidates(mixed $seasonType): array
    {
        if ($seasonType === null || $seasonType === '') {
            return [];
        }

        $sportSlug = $this->getSport();
        $typeNames = config("{$sportSlug}.season.type_names", []);
        $typesByKey = config("{$sportSlug}.season.types", []);
        $candidates = [(string) $seasonType];

        if (is_string($seasonType) && isset($typeNames[$seasonType])) {
            $candidates[] = (string) $typeNames[$seasonType];
        }

        if (is_string($seasonType) && isset($typesByKey[$seasonType])) {
            $resolved = $typesByKey[$seasonType];
            $candidates[] = (string) $resolved;
        }

        if (is_numeric($seasonType)) {
            $code = (int) $seasonType;
            $matchedKey = array_search($code, $typesByKey, true);
            if ($matchedKey !== false) {
                $candidates[] = (string) $matchedKey;
                if (isset($typeNames[$matchedKey])) {
                    $candidates[] = (string) $typeNames[$matchedKey];
                }
            }
        }

        return array_values(array_unique(array_filter($candidates, fn ($value) => $value !== '')));
    }

    protected function resolveLogMarginMultiplier(int $margin, float $coefficient, float $maxMultiplier): float
    {
        return min($maxMultiplier, 1.0 + (log($margin + 1) * $coefficient));
    }

    /**
     * Resolve margin-of-victory multiplier from configured tiers.
     *
     * @param  array<int, array{max_margin:int|null,multiplier:float|int}>  $tiers
     */
    protected function resolveMarginMultiplier(int $margin, array $tiers): float
    {
        foreach ($tiers as $tier) {
            if (($tier['max_margin'] ?? null) === null || $margin <= (int) $tier['max_margin']) {
                return (float) ($tier['multiplier'] ?? 1.0);
            }
        }

        return 1.0;
    }

    /**
     * Execute Elo calculation for a game
     */
    public function execute(Model $game, bool $skipIfExists = true): array
    {
        $legacyGameClasses = [
            'nfl' => Game::class, 'nba' => \App\Models\NBA\Game::class,
            'cbb' => \App\Models\CBB\Game::class, 'wcbb' => \App\Models\WCBB\Game::class,
        ];
        $gameClass = $legacyGameClasses[$this->getSport()] ?? null;
        if ($gameClass !== null) {
            if (! $game instanceof $gameClass || $game->getTable() !== (new $gameClass)->getTable() || $game->getKeyName() !== 'id') {
                throw new EloAdmissionRefused('legacy_game_target_mismatch', [], []);
            }
        }
        if ($game->exists && $game->getKey() !== null
            && in_array($this->getSport(), ['nfl', 'nba', 'mlb', 'cbb', 'wcbb'], true)
            && ($game->getConnection()->transactionLevel() !== 0 || $game->getConnection()->getPdo()->inTransaction())) {
            throw new EloAdmissionRefused('elo_foreign_transaction_requires_standalone_entry', [], []);
        }
        if (app(EloAdmissionMode::class)->managed($this->getSport(), $game->getConnection())) {
            return app(EloCoordinatedWriter::class)->execute($this->getSport(), $game, $this);
        }
        if (! in_array($this->getSport(), ['nfl', 'nba', 'cbb', 'wcbb'], true)) {
            // WNBA owns its existing publication gate and current-row transaction.
            return $this->executeLegacy($game, $skipIfExists);
        }
        if (! $game->exists || $game->getKey() === null) {
            if ($game->status !== 'STATUS_FINAL' || $game->home_score === null || $game->away_score === null) {
                return $this->executeLegacy($game, $skipIfExists);
            }
            throw new EloAdmissionRefused('legacy_persisted_game_required', [], []);
        }
        $connection = $game->getConnection();
        $pdo = $connection->getPdo();
        $id = $game->getKey();

        $sources = app(EloLegacySourceAdmission::class);

        return $sources->runOwned($connection, $pdo, function () use ($game, $connection, $pdo, $skipIfExists, $sources): array {
            $sources->lockGate($game, $this->getSport(), $connection, $pdo);
            $current = $sources->lockCurrent($game, $connection, $pdo);
            if ($current->getConnection() !== $connection || $connection->getPdo() !== $pdo) {
                throw new \RuntimeException('Legacy Elo database connection changed.');
            }
            if ($current->status !== 'STATUS_FINAL' || $current->home_score === null || $current->away_score === null) {
                $sources->verifyFinal($current);

                return $this->executeLegacy($current, $skipIfExists);
            }
            $team = $current->homeTeam()->getRelated();
            $team->setConnection($connection->getName());
            $teams = $team->newQuery()->whereIn('id', [$current->home_team_id, $current->away_team_id])
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($current->home_team_id !== null && $current->away_team_id !== null
                && (int) $current->home_team_id === (int) $current->away_team_id) {
                throw new EloAdmissionRefused('legacy_distinct_teams_required', [], []);
            }
            foreach ($teams as $locked) {
                if ($locked->getConnection() !== $connection || $locked->getConnection()->getPdo() !== $pdo) {
                    throw new \RuntimeException('Legacy Elo teams must use the game connection.');
                }
            }
            $current->setRelation('homeTeam', $teams->get($current->home_team_id));
            $current->setRelation('awayTeam', $teams->get($current->away_team_id));
            if ($teams->count() !== 2) {
                // Preserve the existing no-write missing-team result.
                $sources->verifyFinal($current);

                return $this->executeLegacy($current, $skipIfExists);
            }
            $sources->requireWriteCohort($current);
            // Validate pair integrity even for an explicitly forced calculation.
            $already = $this->eloAlreadyCalculated($current, $current->homeTeam, $current->awayTeam);
            if (! $skipIfExists || ! $already) {
                app(EloLegacyPersistence::class)->requireLegacyLineageAdmission($current, $this->getEloRatingModel(), $teams->keys()->all());
            }
            $result = $this->executeLegacy($current, $skipIfExists);
            $sources->verifyFinal($current);
            if ($current->getConnection() !== $connection || $connection->getPdo() !== $pdo) {
                throw new EloAdmissionRefused('legacy_connection_changed', [], []);
            }

            return $result;
        });
    }

    /** Existing formulas and output keys; callers own current rows and atomic persistence. */
    private function executeLegacy(Model $game, bool $skipIfExists): array
    {
        if ($game->status !== 'STATUS_FINAL') {
            return ['home_change' => 0, 'away_change' => 0, 'skipped' => false];
        }
        if ($game->home_score === null || $game->away_score === null) {
            return ['home_change' => 0, 'away_change' => 0, 'skipped' => true, 'reason' => 'missing_final_scores'];
        }

        $homeTeam = $game->homeTeam;
        $awayTeam = $game->awayTeam;

        if (! $homeTeam || ! $awayTeam) {
            return ['home_change' => 0, 'away_change' => 0, 'skipped' => false];
        }

        // Check if Elo has already been calculated for this game
        if ($skipIfExists && $this->eloAlreadyCalculated($game, $homeTeam, $awayTeam)) {
            return ['home_change' => 0, 'away_change' => 0, 'skipped' => true];
        }

        $sport = $this->getSport();
        $defaultElo = config("{$sport}.elo.default") ?? config("{$sport}.elo.default_rating");
        $changes = $this->previewChanges($game, $homeTeam->elo_rating ?? $defaultElo, $awayTeam->elo_rating ?? $defaultElo);
        $homeChange = $changes['home_change'];
        $awayChange = $changes['away_change'];
        $newHomeElo = $changes['home_new_elo'];
        $newAwayElo = $changes['away_new_elo'];

        // Update team Elo ratings
        app(EloLegacyPersistence::class)->updateRating($homeTeam, $newHomeElo, $game->getConnection());
        app(EloLegacyPersistence::class)->updateRating($awayTeam, $newAwayElo, $game->getConnection());

        // Save Elo history
        $this->saveEloHistory($homeTeam, $game, $newHomeElo, $homeChange);
        $this->saveEloHistory($awayTeam, $game, $newAwayElo, $awayChange);

        return [
            'home_change' => $homeChange,
            'away_change' => $awayChange,
            'home_new_elo' => (int) $newHomeElo,
            'away_new_elo' => (int) $newAwayElo,
            'skipped' => false,
        ];
    }

    /** Pure rating math: callers supply the scoped baseline; no team/history writes. */
    public function previewChanges(Model $game, int|float $homeElo, int|float $awayElo): array
    {
        if ($game->home_score === null || $game->away_score === null) {
            throw new \InvalidArgumentException('Elo preview requires observed scores.');
        }
        $sport = $this->getSport();
        $homeAdvantage = (bool) ($game->neutral_site ?? false)
            ? 0
            : (config("{$sport}.elo.home_court_advantage") ?? config("{$sport}.elo.home_field_advantage"));
        $homeExpected = $this->calculateExpectedScore($homeElo + $homeAdvantage, $awayElo);
        $awayExpected = 1 - $homeExpected;
        $homeActual = $game->home_score == $game->away_score ? 0.5 : ($game->home_score > $game->away_score ? 1.0 : 0.0);
        $awayActual = 1 - $homeActual;
        $kFactor = $this->calculateKFactor($game) * $this->calculateSosAdjustment($homeElo, $awayElo);
        $homeChange = round($kFactor * ($homeActual - $homeExpected), 1);
        $awayChange = round($kFactor * ($awayActual - $awayExpected), 1);

        return ['home_change' => $homeChange, 'away_change' => $awayChange,
            'home_new_elo' => (int) round($homeElo + $homeChange), 'away_new_elo' => (int) round($awayElo + $awayChange)];
    }

    /**
     * Check if Elo has already been calculated for this game
     */
    protected function eloAlreadyCalculated(Model $game, Model $homeTeam, Model $awayTeam): bool
    {
        $eloRatingClass = $this->getEloRatingModel();
        $connection = $game->getConnection();
        $pdo = $connection->getPdo();
        $prototype = (new $eloRatingClass)->setConnection($connection->getName());
        if ($prototype->getConnection() !== $connection || $prototype->getConnection()->getPdo() !== $pdo) {
            throw new EloAdmissionRefused('legacy_history_connection_mismatch', [], []);
        }
        $rows = $prototype->newQuery()->where('game_id', $game->id)->orderBy('id')->lockForUpdate()->limit(3)->get(['id', 'team_id']);
        $expected = [(int) $homeTeam->id, (int) $awayTeam->id];
        sort($expected);
        if ($connection->getPdo() !== $pdo || ($rows->isNotEmpty() && ($rows->count() !== 2
            || $rows->pluck('team_id')->map(fn ($id): int => (int) $id)->sort()->values()->all() !== $expected))) {
            throw new EloAdmissionRefused('legacy_history_pair_invalid', [], []);
        }

        if ($rows->count() === 2) {
            throw new EloAdmissionRefused('legacy_unreceipted_history_requires_cutover', [], [], [
                'game_id' => $game->getKey(), 'action' => 'Preview current state and obtain reviewed sport-specific baseline admission; do not reset or automatically replay legacy history.',
            ]);
        }

        return false;
    }

    /**
     * Calculate strength-of-schedule adjustment to dampen K-factor for mismatched games.
     * Override in sport-specific subclasses to enable.
     */
    protected function calculateSosAdjustment(int $homeElo, int $awayElo): float
    {
        return 1.0;
    }

    /**
     * Calculate expected score using Elo formula
     */
    protected function calculateExpectedScore(float $ratingA, float $ratingB): float
    {
        return 1 / (1 + pow(10, ($ratingB - $ratingA) / 400));
    }

    /**
     * Save Elo history record
     */
    protected function saveEloHistory(Model $team, Model $game, int $newElo, float $eloChange): void
    {
        $eloRatingClass = $this->getEloRatingModel();
        $connection = $game->getConnection();
        $prototype = (new $eloRatingClass)->setConnection($connection->getName());
        $attributes = [
            'season' => $game->season, 'week' => $game->week ?? null,
            'date' => $game->game_date, 'game_date' => $game->game_date,
            'elo_rating' => $newElo, 'elo_change' => $eloChange,
        ];
        app(EloLegacyPersistence::class)->history($prototype, $connection,
            ['team_id' => $team->id, 'game_id' => $game->id], $attributes, $game->id === null);
    }
}
