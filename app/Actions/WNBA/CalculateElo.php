<?php

namespace App\Actions\WNBA;

use App\Actions\Sports\AbstractEloCalculator;
use App\Exceptions\EloAdmissionRefused;
use App\Models\WNBA\EloRating;
use App\Models\WNBA\Game;
use App\Models\WNBA\Team;
use App\Services\Sports\Elo\EloAdmissionMode;
use App\Services\Sports\Elo\EloCoordinatedWriter;
use App\Services\Sports\Elo\EloLegacyPersistence;
use App\Services\Sports\Elo\EloLegacySourceAdmission;
use App\Services\WNBA\WnbaEloPublicationGate;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

class CalculateElo extends AbstractEloCalculator
{
    protected const SPORT_KEY = 'wnba';

    protected const ELO_RATING_MODEL = EloRating::class;

    public function execute(Model $game, bool $skipIfExists = true): array
    {
        if (! $game instanceof Game || ! $game->exists || $game->getKey() === null
            || $game->getTable() !== (new Game)->getTable() || $game->getKeyName() !== 'id') {
            throw new RuntimeException('WNBA Elo requires a persisted WNBA game.');
        }
        $connection = $game->getConnection();
        $pdo = $connection->getPdo();
        if ($connection->transactionLevel() !== 0 || $pdo->inTransaction()) {
            throw new EloAdmissionRefused('wnba_foreign_transaction_requires_standalone_entry', [], []);
        }

        if (app(EloAdmissionMode::class)->managed('wnba', $connection)) {
            return app(EloCoordinatedWriter::class)->execute('wnba', $game, $this);
        }

        $sources = app(EloLegacySourceAdmission::class);

        return $sources->runOwned($connection, $pdo, function () use ($connection, $pdo, $game, $skipIfExists, $sources): array {
            app(WnbaEloPublicationGate::class)->lock($connection);
            if (app(EloAdmissionMode::class)->managed('wnba', $connection)) {
                throw new EloAdmissionRefused('wnba_managed_admission_requires_standalone_writer', [], []);
            }
            $sources = app(EloLegacySourceAdmission::class);
            $sources->lockGate($game, 'wnba', $connection, $pdo);
            $current = $sources->lockCurrent($game, $connection, $pdo);
            if ($current->getConnection() !== $connection || $connection->getPdo() !== $pdo) {
                throw new EloAdmissionRefused('wnba_elo_connection_changed', [], []);
            }
            $teams = Team::on($connection->getName())->whereIn('id', [$current->home_team_id, $current->away_team_id])
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($teams->count() !== 2 || $current->home_team_id === $current->away_team_id
                || $teams->contains(fn ($team) => $team->getConnection() !== $connection || $team->getConnection()->getPdo() !== $pdo)) {
                throw new RuntimeException('WNBA Elo requires distinct known teams.');
            }
            $sources->requireWriteCohort($current);
            $current->setRelation('homeTeam', $teams->get($current->home_team_id));
            $current->setRelation('awayTeam', $teams->get($current->away_team_id));

            if ($current->status === 'STATUS_FINAL' && $current->home_score !== null && $current->away_score !== null) {
                $already = $this->eloAlreadyCalculated($current, $current->homeTeam, $current->awayTeam);
                if (! $skipIfExists || ! $already) {
                    app(EloLegacyPersistence::class)->requireLegacyLineageAdmission($current, EloRating::class, $teams->keys()->all());
                }
            }
            $result = parent::execute($current, $skipIfExists);
            $sources->verifyFinal($current);
            if ($current->getConnection() !== $connection || $connection->getPdo() !== $pdo) {
                throw new EloAdmissionRefused('wnba_elo_connection_changed', [], []);
            }

            return $result;
        }, 3);
    }

    protected function eloAlreadyCalculated(Model $game, Model $homeTeam, Model $awayTeam): bool
    {
        $connection = $game->getConnection();
        $pdo = $connection->getPdo();
        $prototype = (new EloRating)->setConnection($connection->getName());
        if ($prototype->getConnection() !== $connection) {
            throw new EloAdmissionRefused('wnba_elo_connection_changed', [], []);
        }
        $rows = $prototype->newQuery()->where('game_id', $game->id)->orderBy('id')->lockForUpdate()->limit(3)->get(['id', 'team_id']);
        $ids = [(int) $homeTeam->id, (int) $awayTeam->id];
        sort($ids);
        if ($rows->isNotEmpty() && ($rows->count() !== 2 || $rows->pluck('team_id')->map(fn ($id): int => (int) $id)->sort()->values()->all() !== $ids)) {
            throw new RuntimeException('Partial WNBA Elo history requires a reviewed scoped replay.');
        }
        if ($connection->getPdo() !== $pdo) {
            throw new EloAdmissionRefused('wnba_elo_connection_changed', [], []);
        }

        if ($rows->count() === 2) {
            throw new EloAdmissionRefused('legacy_unreceipted_history_requires_cutover', [], [], [
                'game_id' => $game->getKey(), 'action' => 'Preview current state and obtain reviewed sport-specific baseline admission; do not reset or automatically replay legacy history.',
            ]);
        }

        return false;
    }

    protected function saveEloHistory(Model $team, Model $game, int $newElo, float $eloChange): void
    {
        $connection = $game->getConnection();
        $prototype = (new EloRating)->setConnection($connection->getName());
        app(EloLegacyPersistence::class)->history($prototype, $connection,
            ['team_id' => $team->id, 'game_id' => $game->id], [
                'season' => $game->season, 'week' => $game->week, 'date' => $game->game_date,
                'elo_rating' => $newElo, 'elo_change' => $eloChange,
            ]);
    }

    protected function calculateKFactor(Model $game): float
    {
        return $this->calculateStandardKFactor($game);
    }

    protected function isPlayoffGame(Model $game): bool
    {
        return $this->gameMatchesSeasonType($game, config('wnba.season.types.postseason'));
    }

    protected function calculateMarginMultiplier(Model $game): float
    {
        $margin = abs($game->home_score - $game->away_score);
        $multipliers = config('wnba.elo.margin_multipliers', []);

        return $this->resolveMarginMultiplier($margin, $multipliers);
    }
}
