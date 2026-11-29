<?php

namespace App\Services\CFB\Elo;

use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\EloRating;
use App\Models\CFB\EloSeasonInitialization;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Models\CFB\TeamSeasonAffiliation;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use PDO;

/** Owned CFB source-world predicate fence. Call only under the CFB cache gate. */
final class CfbEloSourceFence
{
    public const MAX_GAMES = 10000;

    public const MAX_TEAMS = 10000;

    public const MAX_AFFILIATIONS = 20000;

    /**
     * MySQL's complete primary-index scan also locks gaps/supremum under RR.
     * A named-row inventory alone would not protect a newly inserted earlier game.
     * Event, when needed, must already be locked; order is Games -> Teams -> affiliations.
     *
     * @return array{game_ids:array<int>,teams:Collection}
     */
    public function lock(Connection $connection): array
    {
        $pdo = $connection->getPdo();
        $this->assertOwned($connection, $pdo);
        $this->assertModelTargets($connection, $pdo);
        $driver = $connection->getDriverName();
        if ($driver === 'mysql') {
            $row = $connection->selectOne('SELECT @@transaction_isolation AS isolation_level', [], false);
            if (strtoupper((string) ($row->isolation_level ?? '')) !== 'REPEATABLE-READ') {
                throw new EloAdmissionRefused('cfb_source_fence_requires_repeatable_read', [], []);
            }
        } elseif ($driver === 'sqlite') {
            $row = $connection->selectOne('PRAGMA read_uncommitted', [], false);
            if ((int) ($row->read_uncommitted ?? -1) !== 0) {
                throw new EloAdmissionRefused('cfb_source_fence_forbids_uncommitted_reads', [], []);
            }
        } else {
            throw new EloAdmissionRefused('cfb_source_fence_driver_unsupported', [], []);
        }
        // FORCE INDEX avoids an alternative access path that does not fence the full PK range.
        $games = Game::query();
        if ($driver === 'mysql') {
            $games->fromRaw('`cfb_games` FORCE INDEX (`PRIMARY`)');
        }
        $ids = $games->orderBy('id')->lockForUpdate()->limit(self::MAX_GAMES + 1)->pluck('id');
        $this->requireCapacity($ids->count(), self::MAX_GAMES, 'games');
        $this->assertModelTargets($connection, $pdo);
        $teams = Team::query()->orderBy('id')->lockForUpdate()->limit(self::MAX_TEAMS + 1)->get()->keyBy('id');
        $this->requireCapacity($teams->count(), self::MAX_TEAMS, 'teams');
        $this->assertModelTargets($connection, $pdo);
        $affiliations = TeamSeasonAffiliation::query()->orderBy('id')->lockForUpdate()
            ->limit(self::MAX_AFFILIATIONS + 1)->get();
        $this->requireCapacity($affiliations->count(), self::MAX_AFFILIATIONS, 'affiliations');
        $byTeam = $affiliations->groupBy('team_id');
        foreach ($teams as $id => $team) {
            $team->setRelation('seasonAffiliations', $byTeam->get($id, new Collection));
        }
        $this->assertOwned($connection, $pdo);
        $this->assertModelTargets($connection, $pdo);

        return ['game_ids' => $ids->map(fn ($id) => (int) $id)->all(), 'teams' => $teams];
    }

    private function assertModelTargets(Connection $connection, PDO $pdo): void
    {
        foreach ([Game::class => 'cfb_games', Team::class => 'cfb_teams', TeamSeasonAffiliation::class => 'cfb_team_season_affiliations',
            EloRating::class => 'cfb_elo_ratings', EloSeasonInitialization::class => 'cfb_elo_season_initializations'] as $class => $table) {
            $model = new $class;
            if ($model->getConnection() !== $connection || $model->getConnection()->getPdo() !== $pdo
                || $model->getTable() !== $table || $model->getKeyName() !== 'id') {
                throw new EloAdmissionRefused('cfb_source_fence_model_target_changed', [], []);
            }
        }
    }

    private function assertOwned(Connection $connection, PDO $pdo): void
    {
        if ($connection !== DB::connection() || $connection->getPdo() !== $pdo
            || $connection->transactionLevel() !== 1 || ! $pdo->inTransaction()) {
            throw new EloAdmissionRefused('cfb_source_fence_requires_original_owned_transaction', [], []);
        }
    }

    private function requireCapacity(int $actual, int $maximum, string $kind): void
    {
        if ($actual > $maximum) {
            throw new EloAdmissionRefused('cfb_source_fence_capacity_requires_review', [$kind => $actual], [$kind => $maximum]);
        }
    }
}
