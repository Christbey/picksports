<?php

namespace App\Services\Sports\Elo;

use App\Exceptions\EloAdmissionRefused;
use App\Models\MLB\Game;
use App\Models\MLB\Player;
use App\Models\MLB\PlayerStat;
use App\Support\MLB\MlbGameStart;
use Illuminate\Database\Connection;
use Illuminate\Support\Collection;

/** Bounded initial legacy MLB dependencies. No baseline or managed authority. */
final class MlbLegacySourceAdmission
{
    private const MAX_ROWS = 10000;

    private const MAX_BYTES = 33554432;

    private const BATCH = 128;

    private const GAME_FIELDS = ['id', 'home_team_id', 'away_team_id', 'season', 'week', 'season_type', 'game_date', 'game_time', 'status', 'home_score', 'away_score', 'neutral_site', 'espn_event_id'];

    private const STAT_FIELDS = ['id', 'game_id', 'team_id', 'player_id', 'stat_type', 'innings_pitched'];

    private \WeakMap $owners;

    private int $sourceBytes = 0;

    public function __construct()
    {
        $this->owners = new \WeakMap;
    }

    public function lockCurrent(Game $input, Connection $connection, \PDO $pdo): Game
    {
        $this->owner($connection, $pdo);
        $this->sourceBytes = 0;
        foreach ([new Game, new PlayerStat, new Player] as $model) {
            if ($model->getConnection() !== $connection) {
                $this->refuse('legacy_mlb_source_connection_changed');
            }
        }
        $columns = $connection->getSchemaBuilder()->getColumnListing($input->getTable());
        $fields = array_values(array_intersect(array_merge(self::GAME_FIELDS, MlbGameStart::FIELDS), $columns));
        $pre = $this->project($connection, $input->getTable(), [(int) $input->getKey()], $fields, false)->first();
        if ($pre === null) {
            $this->refuse('legacy_source_target_missing');
        }
        $teams = array_values(array_unique(array_filter([(int) $pre->home_team_id, (int) $pre->away_team_id])));
        sort($teams, SORT_NUMERIC);
        $knownTeams = $connection->table($input->homeTeam()->getRelated()->getTable())->whereIn('id', $teams)->limit(3)->pluck('id')->all();
        if (! $this->final($pre) || count($teams) !== 2 || count($knownTeams) !== 2) {
            $current = $this->project($connection, $input->getTable(), [(int) $pre->id], $fields, true)->first();
            $this->owner($connection, $pdo);
            if ($current === null || (array) $current !== (array) $pre) {
                $this->refuse('legacy_mlb_source_target_changed');
            }

            // No admitted owner: a retrieved callback cannot promote this return into a write acknowledgement.
            return $this->model($input, $current, $connection);
        }
        $initialStats = $this->statsForGames($connection, [(int) $pre->id], false);
        $initialSelection = $this->selection($connection, [(int) $pre->id => $pre], $initialStats, false);
        $selectedPlayers = array_values(array_unique(array_filter($initialSelection[(int) $pre->id] ?? [])));
        $existingPlayers = $connection->table((new Player)->getTable())->whereIn('id', $selectedPlayers)->limit(3)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $complete = count($selectedPlayers) === 2 && count($existingPlayers) === 2;
        $ids = [(int) $pre->id => (int) $pre->id];
        // Read-only discovery precedes Game locks. Current stat ranges later must not expand this set.
        if ($complete) {
            foreach ($this->playerStatIds($connection, $selectedPlayers, false) as $row) {
                $ids[(int) $row->game_id] = (int) $row->game_id;
            }
        }
        $this->capacity($ids);
        foreach (['home_team_id', 'away_team_id'] as $field) {
            $found = $connection->table($input->getTable())->whereIn($field, $teams)->orderBy('id')->lockForUpdate()->limit(self::MAX_ROWS + 1)->pluck('id')->all();
            foreach ($found as $id) {
                $ids[(int) $id] = (int) $id;
            }
            $this->capacity($ids);
            $this->owner($connection, $pdo);
        }
        sort($ids, SORT_NUMERIC);
        $games = $this->project($connection, $input->getTable(), $ids, $fields, true)->keyBy('id');
        if ($games->keys()->map(fn ($id) => (int) $id)->all() !== $ids || (array) $games->get((int) $pre->id) !== (array) $pre) {
            $this->refuse('legacy_mlb_source_target_changed');
        }
        // Definite Team ancestry is independent of pitcher selection. Refuse it before per-side SQL selectors.
        if ($this->final($pre)) {
            foreach ($games as $id => $source) {
                if ((int) $id !== (int) $pre->id && $this->final($source)
                    && count(array_intersect($teams, [(int) $source->home_team_id, (int) $source->away_team_id])) > 0) {
                    $this->requireLater($input, $pre, $source, $connection);
                }
            }
        }
        $stats = $this->statsForGames($connection, $ids, true)->keyBy('id');
        if ($complete) {
            foreach ($this->playerStatIds($connection, $selectedPlayers, true) as $row) {
                if (! $games->has((int) $row->game_id) || ! $stats->has((int) $row->id)) {
                    $this->refuse('legacy_mlb_dependency_expanded_requires_retry');
                }
            }
        }
        $selectionGames = [(int) $pre->id => $games->get((int) $pre->id)];
        if ($complete) {
            $candidateIds = $stats->filter(fn ($row) => in_array((int) $row->player_id, $selectedPlayers, true))->pluck('game_id')->unique();
            foreach ($candidateIds as $candidateId) {
                $candidate = $games->get((int) $candidateId);
                if ($candidate === null || ! $this->final($candidate)) {
                    continue;
                }
                $targetDay = $this->day($pre->game_date);
                $candidateDay = $this->day($candidate->game_date);
                if ($targetDay !== null && $candidateDay !== null && $candidateDay > $targetDay) {
                    continue;
                }
                $selectionGames[(int) $candidateId] = $candidate;
            }
        }
        $selections = $this->selection($connection, $selectionGames, $stats, true);
        if (($selections[(int) $pre->id] ?? []) !== ($initialSelection[(int) $pre->id] ?? []) || $this->facts($initialStats) !== $this->facts($stats->filter(fn ($row) => (int) $row->game_id === (int) $pre->id))) {
            $this->refuse('legacy_mlb_pitching_selection_changed');
        }
        $bytes = strlen(json_encode([$games->all(), $stats->all()], JSON_THROW_ON_ERROR));
        if ($bytes > self::MAX_BYTES) {
            $this->refuse('legacy_mlb_source_byte_budget');
        }
        $target = $this->model($input, $games->get((int) $pre->id), $connection);
        if ($this->final($pre)) {
            foreach ($games as $id => $source) {
                if ((int) $id === (int) $pre->id || ! $this->final($source)) {
                    continue;
                }
                $teamDependency = count(array_intersect($teams, [(int) $source->home_team_id, (int) $source->away_team_id])) > 0;
                $priorPlayers = array_values(array_unique(array_filter($selections[(int) $id] ?? [])));
                $pitcherDependency = $complete && count($priorPlayers) === 2 && count(array_intersect($selectedPlayers, $priorPlayers)) > 0;
                if ($teamDependency || ! $pitcherDependency) {
                    continue;
                }
                $this->requireLater($input, $pre, $source, $connection);
            }
        }
        $this->owner($connection, $pdo);
        $this->owners[$target] = compact('connection', 'pdo', 'ids', 'fields', 'games', 'stats', 'selections', 'selectedPlayers', 'complete');

        return $target;
    }

    public function verifyFinal(Game $target, array $pitchers): void
    {
        $state = $this->owners[$target] ?? null;
        if (! is_array($state)) {
            $this->refuse('legacy_mlb_source_owner_missing');
        }
        ['connection' => $connection, 'pdo' => $pdo] = $state;
        $this->owner($connection, $pdo);
        $actualPlayers = array_values(array_unique(array_map(fn ($player) => (int) $player->id, array_filter($pitchers))));
        sort($actualPlayers, SORT_NUMERIC);
        $expectedPlayers = $state['selectedPlayers'];
        sort($expectedPlayers, SORT_NUMERIC);
        if (count($actualPlayers) === 2 && (! $state['complete'] || $actualPlayers !== $expectedPlayers)) {
            $this->refuse('legacy_mlb_pitcher_effect_changed');
        }
        $targetFacts = (array) $state['games']->get((int) $target->id);
        foreach ($targetFacts as $field => $value) {
            if (($target->getAttributes()[$field] ?? null) !== $value || $target->getRawOriginal($field) !== $value) {
                $this->refuse('legacy_mlb_target_model_changed');
            }
        }
        $teams = [(int) $targetFacts['home_team_id'], (int) $targetFacts['away_team_id']];
        foreach (['home_team_id', 'away_team_id'] as $field) {
            $inventory = $connection->table($target->getTable())->whereIn($field, $teams)->orderBy('id')->limit(self::MAX_ROWS + 1)->pluck('id')->all();
            $this->capacity($inventory);
            foreach ($inventory as $id) {
                if (! in_array((int) $id, $state['ids'], true)) {
                    $this->refuse('legacy_mlb_final_dependency_expanded');
                }
            }
        }
        if ($state['complete']) {
            foreach ($this->playerStatIds($connection, $state['selectedPlayers'], false) as $row) {
                if (! $state['games']->has((int) $row->game_id) || ! $state['stats']->has((int) $row->id)) {
                    $this->refuse('legacy_mlb_final_dependency_expanded');
                }
            }
        }
        $games = $this->project($connection, $target->getTable(), $state['ids'], $state['fields'], true)->keyBy('id');
        $stats = $this->statsForGames($connection, $state['ids'], true)->keyBy('id');
        if ($this->facts($games) !== $this->facts($state['games']) || $this->facts($stats) !== $this->facts($state['stats'])) {
            $this->refuse('legacy_mlb_final_source_changed');
        }
        $this->owner($connection, $pdo);
    }

    private function playerStatIds(Connection $connection, array $players, bool $lock): Collection
    {
        $query = $connection->table((new PlayerStat)->getTable())->whereIn('player_id', $players)->where('stat_type', 'pitching')->orderBy('id')->limit(self::MAX_ROWS + 1);
        if ($lock) {
            $query->lockForUpdate();
        }
        $rows = $query->get(['id', 'game_id']);
        $this->capacity($rows->all());

        return $rows;
    }

    private function statsForGames(Connection $connection, array $ids, bool $lock): Collection
    {
        $table = (new PlayerStat)->getTable();
        $query = $connection->table($table)->whereIn('game_id', $ids)->where('stat_type', 'pitching')->orderBy('id')->limit(self::MAX_ROWS + 1);
        if ($lock) {
            $query->lockForUpdate();
        }
        $found = $query->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->capacity($found);

        return $this->project($connection, $table, $found, self::STAT_FIELDS, $lock);
    }

    /** Preserve the actual SQL max-innings selector, including its existing tie behavior. */
    private function selection(Connection $connection, array $games, Collection $stats, bool $lock): array
    {
        $out = [];
        foreach ($games as $game) {
            foreach ([(int) $game->home_team_id, (int) $game->away_team_id] as $team) {
                $query = $connection->table((new PlayerStat)->getTable())->where('game_id', $game->id)->where('team_id', $team)->where('stat_type', 'pitching')->whereNotNull('innings_pitched')->orderByDesc('innings_pitched');
                if ($lock) {
                    $query->lockForUpdate();
                }
                $row = $query->first(['id', 'player_id']);
                if ($row !== null && ! $stats->contains(fn ($stat) => (int) $stat->id === (int) $row->id)) {
                    $this->refuse('legacy_mlb_selection_outside_source');
                }
                $out[(int) $game->id][] = $row === null ? null : (int) $row->player_id;
            }
        }

        return $out;
    }

    private function project(Connection $connection, string $table, array $ids, array $fields, bool $lock): Collection
    {
        $out = collect();
        foreach (array_chunk($ids, self::BATCH) as $batch) {
            $query = $connection->table($table)->whereIn('id', $batch)->orderBy('id');
            if ($lock) {
                $query->lockForUpdate();
            }
            foreach ($fields as $field) {
                $column = $connection->getQueryGrammar()->wrap($field);
                $bytes = $connection->getDriverName() === 'mysql' ? "OCTET_LENGTH(CAST({$column} AS CHAR))" : "length(CAST({$column} AS BLOB))";
                $query->selectRaw("CASE WHEN {$bytes} <= 256 THEN {$column} ELSE NULL END AS {$column}")->selectRaw("CASE WHEN {$bytes} > 256 THEN 1 ELSE 0 END AS ".$connection->getQueryGrammar()->wrap($field.'_oversized'));
            }
            foreach ($query->get() as $row) {
                foreach ($fields as $field) {
                    if ((int) $row->{$field.'_oversized'} !== 0) {
                        $this->refuse('legacy_mlb_scalar_budget');
                    }
                    unset($row->{$field.'_oversized'});
                }
                $this->sourceBytes += strlen(json_encode((array) $row, JSON_THROW_ON_ERROR));
                if ($this->sourceBytes > self::MAX_BYTES) {
                    $this->refuse('legacy_mlb_source_byte_budget');
                }
                $out->push($row);
            }
        }

        return $out;
    }

    private function requireLater(Game $input, object $target, object $source, Connection $connection): void
    {
        $targetDay = $this->day($target->game_date);
        $sourceDay = $this->day($source->game_date);
        if ($targetDay !== null && $sourceDay !== null && $targetDay !== $sourceDay) {
            if ($sourceDay < $targetDay) {
                $this->refuse('legacy_unrecorded_predecessor_requires_cutover');
            }

            return;
        }
        $a = MlbGameStart::for($this->model($input, $target, $connection));
        $b = MlbGameStart::for($this->model($input, $source, $connection));
        if ($a === null || $b === null) {
            $this->refuse('legacy_source_clock_requires_review');
        }
        if ($b->lessThanOrEqualTo($a)) {
            $this->refuse('legacy_unrecorded_predecessor_requires_cutover');
        }
    }

    private function model(Game $input, object $row, Connection $connection): Game
    {
        $model = $input->newFromBuilder((array) $row, $connection->getName());
        foreach ((array) $row as $field => $value) {
            if ($model->getAttributes()[$field] !== $value || $model->getRawOriginal($field) !== $value) {
                $this->refuse('legacy_mlb_retrieved_source_changed');
            }
        }

        return $model;
    }

    private function day(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/\A([0-9]{4}-[0-9]{2}-[0-9]{2})(?: [0-9:.]+)?\z/', $value, $m) !== 1 || ! checkdate((int) substr($m[1], 5, 2), (int) substr($m[1], 8, 2), (int) substr($m[1], 0, 4))) {
            return null;
        }

        return $m[1];
    }

    private function final(object $row): bool
    {
        return $row->status === 'STATUS_FINAL' && $row->home_score !== null && $row->away_score !== null;
    }

    private function facts(Collection $rows): array
    {
        return $rows->mapWithKeys(fn ($row) => [(int) $row->id => (array) $row])->sortKeys()->all();
    }

    private function capacity(array $rows): void
    {
        if (count($rows) > self::MAX_ROWS) {
            $this->refuse('legacy_mlb_source_capacity_requires_review');
        }
    }

    private function owner(Connection $connection, \PDO $pdo): void
    {
        if ($connection->getRawPdo() !== $pdo || $connection->transactionLevel() !== 1 || ! $pdo->inTransaction()) {
            $this->refuse('legacy_mlb_source_owner_changed');
        }
    }

    private function refuse(string $reason): never
    {
        throw new EloAdmissionRefused($reason, [], [], ['action' => 'Obtain reviewed MLB cutover admission; do not invent observations or replay unreceipted history.']);
    }
}
