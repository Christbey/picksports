<?php

namespace App\Services\Sports\Elo;

use App\Exceptions\EloAdmissionRefused;
use App\Services\WNBA\WnbaEloPublicationGate;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Throwable;

/** Initial legacy source admission, never baseline or managed authority. */
final class EloLegacySourceAdmission
{
    public const MAX_GAMES = 10000;

    public const SOURCE_BATCH = 128;

    public const MAX_SCALAR_BYTES = 256;

    /** Server-created returned objects only; caller-set model flags are not authority. */
    private \WeakMap $noWriteTargets;

    private \WeakMap $admittedTargets;

    public function __construct()
    {
        $this->noWriteTargets = new \WeakMap;
        $this->admittedTargets = new \WeakMap;
    }

    private const FIELDS = ['id', 'home_team_id', 'away_team_id', 'season', 'week', 'season_type',
        'game_date', 'game_time', 'status', 'home_score', 'away_score', 'neutral_site'];

    /** Public entry owned depth zero; unwind only its original PDO after a failed owned cohort. */
    public function runOwned(Connection $connection, \PDO $pdo, \Closure $work, int $attempts = 1): array
    {
        if ($connection->getRawPdo() !== $pdo || $connection->transactionLevel() !== 0 || $pdo->inTransaction()) {
            $this->refuse('legacy_source_standalone_owner_required');
        }
        try {
            return $connection->transaction($work, $attempts);
        } catch (Throwable $error) {
            if ($connection->getRawPdo() === $pdo && $connection->transactionLevel() > 0) {
                $connection->rollBack(0);
            } elseif ($pdo->inTransaction()) {
                // This cleanup operates only on the original PDO; no claim about outer Laravel replacement behavior.
                $pdo->rollBack();
            }

            throw $error;
        }
    }

    /** Own transaction already started; preserve WNBA's existing anchor before its sport gate. */
    public function lockGate(Model $game, string $sport, Connection $connection, \PDO $pdo): void
    {
        if ($game->getConnection() !== $connection) {
            $this->refuse('legacy_source_connection_changed');
        }
        $this->requireOwner($connection, $pdo);
        if ($sport === 'wnba') {
            app(WnbaEloPublicationGate::class)->lock($connection);
        }
        $schema = $connection->getSchemaBuilder();
        $sql = $schema->getConnection()->getSchemaGrammar()->compileTableExists(null, $connection->getTablePrefix().'sport_elo_writer_gates');
        if (! is_string($sql)) {
            $this->refuse('legacy_source_gate_metadata_unsupported');
        }
        if ($connection->scalar($sql, [], false)) {
            $gate = $connection->table('sport_elo_writer_gates')->where('sport', $sport)->lockForUpdate()->first(['sport']);
            if ($gate === null) {
                $this->refuse('legacy_source_gate_missing');
            }
        } elseif ($sport !== 'wnba') {
            // Old-schema compatibility only. Schema cutover still requires a reviewed writer drain.
            $team = $game->homeTeam()->getRelated()->setConnection($connection->getName());
            if ($team->getConnection() !== $connection) {
                $this->refuse('legacy_source_connection_changed');
            }
            // The empty range also preserves missing-team no-write behavior on a pristine roster.
            $team->newQuery()->orderBy('id')->lockForUpdate()->first(['id']);
        }
        if (app(EloAdmissionMode::class)->managed($sport, $connection)) {
            $this->refuse('legacy_source_managed_mode_requires_standalone_entry');
        }
        $this->requireOwner($connection, $pdo);
        if ($connection->getDriverName() === 'mysql') {
            if (($connection->selectOne('SELECT @@transaction_isolation AS isolation_level', [], false)->isolation_level ?? null) !== 'REPEATABLE-READ') {
                $this->refuse('legacy_source_repeatable_read_required');
            }
        } elseif ($connection->getDriverName() === 'sqlite') {
            if ((int) ($connection->selectOne('PRAGMA read_uncommitted', [], false)->read_uncommitted ?? 1) !== 0) {
                $this->refuse('legacy_source_uncommitted_reads_refused');
            }
        } else {
            $this->refuse('legacy_source_driver_unsupported');
        }
        $this->requireOwner($connection, $pdo);
    }

    /** Gate → all participating Game ranges → entities/history. No late foreign Game lock. */
    public function lockCurrent(Model $input, Connection $connection, \PDO $pdo): Model
    {
        if ($input->getConnection() !== $connection) {
            $this->refuse('legacy_source_connection_changed');
        }
        $this->requireOwner($connection, $pdo);
        $table = $input->getTable();
        $preflight = $this->project($connection, $table, [$input->getKey()], false)->first();
        if ($preflight === null) {
            $this->refuse('legacy_source_target_missing');
        }
        if ($preflight->status !== 'STATUS_FINAL' || $preflight->home_score === null || $preflight->away_score === null) {
            $target = $this->project($connection, $table, [$input->getKey()], true)->first();
            $this->requireOwner($connection, $pdo);
            foreach (self::FIELDS as $field) {
                if ($target === null || $target->{$field} !== $preflight->{$field}) {
                    $this->refuse('legacy_source_target_changed');
                }
            }

            $current = $this->model($input, $target, $connection);
            $this->noWriteTargets[$current] = $this->record($current, $connection, $pdo, [(int) $target->id], [(int) $target->id => (array) $target], [], false);

            return $current;
        }
        $teams = array_values(array_unique(array_filter([$preflight->home_team_id, $preflight->away_team_id], fn ($id) => $id !== null)));
        sort($teams, SORT_NUMERIC);
        $team = $input->homeTeam()->getRelated()->setConnection($connection->getName());
        if ($team->getConnection() !== $connection) {
            $this->refuse('legacy_source_connection_changed');
        }
        // Read-only existence hint, not entity authority or an early entity lock.
        $known = $team->newQuery()->whereIn('id', $teams)->limit(3)->pluck('id')->all();
        $this->requireOwner($connection, $pdo);
        if (count($teams) !== 2 || count($known) !== 2) {
            $target = $this->project($connection, $table, [$input->getKey()], true)->first();
            $this->requireOwner($connection, $pdo);
            foreach (self::FIELDS as $field) {
                if ($target === null || $target->{$field} !== $preflight->{$field}) {
                    $this->refuse('legacy_source_target_changed');
                }
            }
            $current = $this->model($input, $target, $connection);
            $this->noWriteTargets[$current] = $this->record($current, $connection, $pdo, [(int) $target->id], [(int) $target->id => (array) $target], [], false);

            return $current;
        }
        $ids = [];
        foreach (['home_team_id', 'away_team_id'] as $field) {
            // Current range reads protect participant inserts/changes under admitted RR isolation.
            $found = $connection->table($table)->whereIn($field, $teams)->orderBy('id')->lockForUpdate()
                ->limit(self::MAX_GAMES + 1)->pluck('id')->all();
            $this->requireOwner($connection, $pdo);
            foreach ($found as $id) {
                $ids[(int) $id] = (int) $id;
            }
            if (count($found) > self::MAX_GAMES || count($ids) > self::MAX_GAMES) {
                $this->refuse('legacy_source_game_capacity_requires_review');
            }
        }
        // A target with no participants cannot write. Lock only that target to preserve its no-write contract.
        if ($teams === []) {
            $ids[(int) $input->getKey()] = (int) $input->getKey();
        }
        if (! isset($ids[(int) $input->getKey()])) {
            $this->refuse('legacy_source_target_changed');
        }
        sort($ids, SORT_NUMERIC);
        $rows = collect();
        foreach (array_chunk($ids, self::SOURCE_BATCH) as $batch) {
            $part = $this->project($connection, $table, $batch, true);
            $this->requireOwner($connection, $pdo);
            if ($part->pluck('id')->map(fn ($id) => (int) $id)->all() !== $batch) {
                $this->refuse('legacy_source_inventory_changed');
            }
            foreach ($part as $row) {
                $rows->put((int) $row->id, $row);
            }
        }
        $target = $rows->get((int) $input->getKey());
        foreach (self::FIELDS as $field) {
            if (($target->{$field} ?? null) !== ($preflight->{$field} ?? null)) {
                $this->refuse('legacy_source_target_changed');
            }
        }
        $current = $this->model($input, $target, $connection);
        if ($current->getConnection() !== $connection) {
            $this->refuse('legacy_source_connection_changed');
        }
        if ($current->status !== 'STATUS_FINAL' || $current->home_score === null || $current->away_score === null || count($teams) !== 2) {
            return $current;
        }
        $targetDay = $this->calendarDay($target->game_date);
        if ($targetDay === null) {
            $this->refuse('legacy_calendar_source_requires_review');
        }
        $played = null;
        foreach ($rows as $id => $row) {
            if ($id === (int) $input->getKey() || $row->status !== 'STATUS_FINAL' || $row->home_score === null || $row->away_score === null) {
                continue;
            }
            $sourceDay = $this->calendarDay($row->game_date);
            if ($sourceDay !== null) {
                $order = strcmp($sourceDay, $targetDay);
                if ($order > 0) {
                    continue;
                }
                if ($order < 0) {
                    $this->refuse('legacy_unrecorded_predecessor_requires_cutover');
                }
            }
            $source = $this->model($input, $row, $connection);
            try {
                // Only same/unknown-calendar comparisons require exact clocks.
                $played ??= EloSourceClock::observed($current);
                $previous = EloSourceClock::observed($source);
            } catch (Throwable $error) {
                $this->refuse('legacy_source_clock_requires_review');
            }
            if ($previous->lessThanOrEqualTo($played)) {
                $this->refuse('legacy_unrecorded_predecessor_requires_cutover');
            }
        }
        $this->requireOwner($connection, $pdo);
        $this->admittedTargets[$current] = $this->record($current, $connection, $pdo, $ids, $rows->map(fn ($row) => (array) $row)->all(), $teams, true);

        return $current;
    }

    /** Called only after the existing authoritative sorted Team locks admit both participants. */
    public function requireWriteCohort(Model $current): void
    {
        $expected = $this->admittedTargets[$current] ?? $this->noWriteTargets[$current] ?? null;
        if (! is_array($expected) || $current->getConnection() !== $expected['connection']
            || $current->getTable() !== $expected['table'] || $current->getKeyName() !== 'id'
            || ! $current->exists || ! isset($expected['rows'][(int) $current->getKey()])) {
            $this->refuse('legacy_source_owner_changed');
        }
        $this->requireOwner($expected['connection'], $expected['pdo']);
        $this->assertModel($current, $expected['rows'][(int) $current->getKey()]);
        if ($current->status === 'STATUS_FINAL' && $current->home_score !== null && $current->away_score !== null
            && ! isset($this->admittedTargets[$current])) {
            // A promoted no-write result or appearing entity must retry through full admission.
            $this->refuse('legacy_source_entity_inventory_changed');
        }
    }

    /** Final publication-source checkpoint: only previously held Game rows are locked again. */
    public function verifyFinal(Model $current): void
    {
        $record = $this->admittedTargets[$current] ?? $this->noWriteTargets[$current] ?? null;
        if (! is_array($record) || $current->getConnection() !== $record['connection']
            || $current->getTable() !== $record['table'] || $current->getKeyName() !== 'id'
            || ! $current->exists || ! isset($record['rows'][(int) $current->getKey()])) {
            $this->refuse('legacy_source_owner_changed');
        }
        $connection = $record['connection'];
        $pdo = $record['pdo'];
        $this->requireOwner($connection, $pdo);
        $this->assertModel($current, $record['rows'][(int) $current->getKey()]);
        if ($record['full']) {
            $ids = [];
            foreach (['home_team_id', 'away_team_id'] as $field) {
                // No late Game locks. Own inserts/changes are visible in this bounded snapshot read.
                // A pre-fence external commit absent from an earlier RR snapshot may conservatively refuse.
                $found = $connection->table($record['table'])->useWritePdo()->whereIn($field, $record['teams'])
                    ->orderBy('id')->limit(self::MAX_GAMES + 1)->pluck('id')->all();
                $this->requireOwner($connection, $pdo);
                foreach ($found as $id) {
                    $ids[(int) $id] = (int) $id;
                }
                if (count($found) > self::MAX_GAMES || count($ids) > self::MAX_GAMES) {
                    $this->refuse('legacy_source_game_capacity_requires_review');
                }
            }
            sort($ids, SORT_NUMERIC);
            if ($ids !== $record['ids']) {
                $this->refuse('legacy_source_inventory_changed_after_publication');
            }
        }
        foreach (array_chunk($record['ids'], self::SOURCE_BATCH) as $batch) {
            $rows = $this->project($connection, $record['table'], $batch, true);
            $this->requireOwner($connection, $pdo);
            if ($rows->pluck('id')->map(fn ($id) => (int) $id)->all() !== $batch) {
                $this->refuse('legacy_source_inventory_changed_after_publication');
            }
            foreach ($rows as $row) {
                if ((array) $row !== $record['rows'][(int) $row->id]) {
                    $this->refuse('legacy_source_changed_after_publication');
                }
            }
        }
        $this->requireOwner($connection, $pdo);
    }

    private function record(Model $current, Connection $connection, \PDO $pdo, array $ids, array $rows, array $teams, bool $full): array
    {
        return ['connection' => $connection, 'pdo' => $pdo, 'table' => $current->getTable(),
            'ids' => $ids, 'rows' => $rows, 'teams' => $teams, 'full' => $full];
    }

    private function calendarDay(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/\A([0-9]{4}-[0-9]{2}-[0-9]{2})(?: [0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,6})?)?\z/', $value, $parts) !== 1
            || ! checkdate((int) substr($parts[1], 5, 2), (int) substr($parts[1], 8, 2), (int) substr($parts[1], 0, 4))) {
            return null;
        }

        return $parts[1];
    }

    private function model(Model $input, object $row, Connection $connection): Model
    {
        $current = $input->newFromBuilder((array) $row, $connection->getName());
        if ($current->getConnection() !== $connection) {
            $this->refuse('legacy_source_connection_changed');
        }
        $this->assertModel($current, (array) $row);

        return $current;
    }

    private function assertModel(Model $current, array $expected): void
    {
        $attributes = $current->getAttributes();
        foreach (self::FIELDS as $field) {
            if (! array_key_exists($field, $attributes) || $attributes[$field] !== $expected[$field]
                || $current->getRawOriginal($field) !== $expected[$field]) {
                $this->refuse('legacy_source_model_changed');
            }
        }
    }

    /** Fixed-size SQL projections prevent oversized source strings crossing the PDO boundary. */
    private function project(Connection $connection, string $table, array $ids, bool $lock): Collection
    {
        $query = $connection->table($table)->whereIn('id', $ids)->orderBy('id');
        if ($lock) {
            $query->lockForUpdate();
        }
        foreach (self::FIELDS as $field) {
            $column = $connection->getQueryGrammar()->wrap($field);
            $bytes = $connection->getDriverName() === 'mysql' ? "OCTET_LENGTH(CAST({$column} AS CHAR))" : "length(CAST({$column} AS BLOB))";
            $query->selectRaw("CASE WHEN {$bytes} <= ".self::MAX_SCALAR_BYTES." THEN {$column} ELSE NULL END AS {$column}")
                ->selectRaw("CASE WHEN {$bytes} > ".self::MAX_SCALAR_BYTES.' THEN 1 ELSE 0 END AS '.$connection->getQueryGrammar()->wrap($field.'_oversized'));
        }
        $rows = $query->get();
        foreach ($rows as $row) {
            foreach (self::FIELDS as $field) {
                if ((int) $row->{$field.'_oversized'} !== 0) {
                    $this->refuse('legacy_source_scalar_budget_exceeded');
                }
                unset($row->{$field.'_oversized'});
            }
        }

        return $rows;
    }

    private function requireOwner(Connection $connection, \PDO $pdo): void
    {
        if ($connection->getRawPdo() !== $pdo || $connection->transactionLevel() !== 1 || ! $pdo->inTransaction()) {
            $this->refuse('legacy_source_owner_changed');
        }
    }

    private function refuse(string $reason): never
    {
        throw new EloAdmissionRefused($reason, [], [], ['action' => 'Obtain reviewed sport-specific cutover admission; do not reset, invent source timing or automatically replay legacy history.']);
    }
}
