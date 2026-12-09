<?php

namespace App\Services\CBB\Data;

use App\Support\SportsViewCache;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/** One reviewed secondary-edge correction. No provider observation or historical reparenting. */
class CbbSecondaryIdentityRepair
{
    public const COMMAND = 'cbb:repair-secondary-event-identity';

    public function __construct(private readonly SportsViewCache $cache) {}

    public function inspect(): array
    {
        $db = $this->owner();

        return $this->describe($db);
    }

    public function apply(array $plan, string $fingerprint): array
    {
        return $this->execute($plan, $fingerprint, false);
    }

    /** Undo intentionally restores the old conflicting secondary edges; separate review is mandatory. */
    public function restore(array $plan, string $fingerprint): array
    {
        return $this->execute($plan, $fingerprint, true);
    }

    private function execute(array $plan, string $fingerprint, bool $restore): array
    {
        $db = $this->owner();
        $this->need($fingerprint === ($plan['fingerprint'] ?? null), 'Reviewed fingerprint differs.');
        $pdo = $db->getPdo();
        $readPdo = $db->getRawReadPdo();
        $commitAttempted = false;
        $acknowledged = false;
        try {
            $db->beginTransaction();
            // Match canonical identity writer order: events, games, mappings, then immutable restore source.
            $db->table('sport_events')->whereIn('id', [16372, 16383])->orderBy('id')->lockForUpdate()->get();
            $db->table('cbb_games')->whereIn('id', [8363, 8374])->orderBy('id')->lockForUpdate()->get();
            $db->table('sport_event_provider_mappings')->where(function ($query) {
                $query->whereIn('sport_event_id', [16372, 16383])->orWhere('provider_event_id', $this->spec()['provider_event_id']);
            })->orderBy('id')->lockForUpdate()->get();
            $db->table('game_odds_snapshots')->whereIn('id', [104043, 104125])->orderBy('id')->lockForUpdate()->get();
            $fresh = $this->describe($db);
            $this->need($fresh === $plan, 'Fresh locked plan or target differs.');
            if ((! $restore && $fresh['state'] === 'applied') || ($restore && $fresh['state'] === 'restored')) {
                $db->rollBack();

                return ['outcome' => 'acknowledged_repeat', 'rows_written' => 0, 'audit_id' => $fresh['audit_id']];
            }
            $this->need($fresh['state'] === ($restore ? 'applied' : 'original'), 'Reviewed operation state differs.');
            $before = $this->raw($db, 'cbb_games', 8363);
            $mapping = $this->raw($db, 'sport_event_provider_mappings', 32073);
            $gameChanges = ['odds_api_event_id' => null, 'odds_data' => null, 'odds_updated_at' => null];
            if ($restore) {
                $snapshot = $this->raw($db, 'game_odds_snapshots', 104043);
                $gameChanges = ['odds_api_event_id' => $this->spec()['provider_event_id'], 'odds_data' => $snapshot['odds_data'], 'odds_updated_at' => $snapshot['captured_at']];
            }
            $this->need($this->cas($db, 'cbb_games', $before, $fresh['game_sha256'])->update($gameChanges) === 1, 'Game CAS affected-row count differs.');
            $this->need($this->cas($db, 'sport_event_provider_mappings', $mapping, $fresh['mapping_sha256'])->update(['sport_event_id' => $restore ? 16372 : 16383]) === 1, 'Mapping CAS affected-row count differs.');
            $after = $this->raw($db, 'cbb_games', 8363);
            $afterMapping = $this->raw($db, 'sport_event_provider_mappings', 32073);
            $this->need(array_diff_key($after, $gameChanges) === array_diff_key($before, $gameChanges), 'Unowned game field changed.');
            $this->need(array_diff_key($afterMapping, ['sport_event_id' => true]) === array_diff_key($mapping, ['sport_event_id' => true]), 'Unowned mapping field changed.');
            $this->need($this->protected($db) === $fresh['protected'], 'Protected historical or unrelated state changed.');
            $expected = $before;
            foreach ($gameChanges as $field => $value) {
                $expected[$field] = $value;
            }
            $this->need($this->sameRow($db, 'cbb_games', $expected, $after), 'Exact game postimage differs.');
            $metadata = ['kind' => $restore ? 'manual_secondary_identity_restore' : 'manual_secondary_identity_repair',
                'case' => $this->spec()['case'], 'review_reference' => $this->spec()['review_reference'],
                'plan_fingerprint' => $fingerprint, 'execution_target' => $fresh['execution_target'],
                'policy_sha256' => $fresh['policy_sha256'], 'source_evidence' => $this->spec()['source_evidence'],
                'restore_snapshot_id' => 104043, 'restore_native_json_sha256' => $this->spec()['restore_native_json_sha256'],
                'before_game_sha256' => $fresh['game_sha256'], 'before_mapping_sha256' => $fresh['mapping_sha256'],
                'after_game_sha256' => $this->rowHash($db, 'cbb_games', 8363),
                'after_mapping_sha256' => $this->rowHash($db, 'sport_event_provider_mappings', 32073),
                'prior_audit_id' => $fresh['audit_id'], 'protected' => $fresh['protected'], 'new_provider_observation' => false];
            $metadata['receipt_hash'] = $this->hash($metadata);
            // Strict audit append belongs to this same transaction; never a normal scoreboard health name.
            $audit = $db->table('command_heartbeats')->insertGetId(['sport' => 'cbb', 'command' => self::COMMAND,
                'status' => 'success', 'source' => 'manual', 'error' => null,
                'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'ran_at' => now()->format('Y-m-d H:i:s'), 'created_at' => now(), 'updated_at' => now()]);
            $readback = $this->describe($db);
            $this->need(array_slice($readback['audit_history'], 0, -1) === $fresh['audit_history'], 'Prior manual audit changed.');
            $this->need($readback['state'] === ($restore ? 'restored' : 'applied') && $readback['audit_id'] === $audit, 'Audit or final raw postimage differs.');
            $this->need($db === DB::connection() && $db->getRawPdo() === $pdo && $db->getRawReadPdo() === $readPdo && $db->transactionLevel() === 1 && $pdo->inTransaction(), 'Owned transaction lost.');
            $expectedAudit = $db->table('command_heartbeats')->where('id', $audit)->first();
            $seal = function () use ($db, $pdo, $readPdo, $readback, $audit, $expectedAudit, $fresh): void {
                $this->need($db->getRawPdo() === $pdo && $db->getRawReadPdo() === $readPdo && $db->transactionLevel() === 1 && $pdo->inTransaction(), 'Final captured owner differs.');
                $this->need($this->auditHistory($db, true, $fresh['audit_id'] ?? 0) === $fresh['audit_history'], 'Prior raw manual audit changed.');
                $this->need($this->protected($db, true) === $readback['protected'], 'Final raw protected seal differs.');
                foreach ([['cbb_games', 8363, 'game_sha256'], ['sport_event_provider_mappings', 32073, 'mapping_sha256']] as [$table, $id, $key]) {
                    $columns = $this->rawColumns($db, $table);
                    if ($db->getDriverName() === 'mysql') {
                        $wrapped = array_map(fn ($column) => $db->getQueryGrammar()->wrap($column), $columns);
                        $rows = $this->pdoRows($db, 'SELECT SHA2(CAST(JSON_ARRAY('.implode(',', $wrapped).') AS CHAR CHARACTER SET utf8mb4),256) digest FROM '.$table.' WHERE id=?', [$id]);
                        $actual = $rows[0]->digest ?? null;
                    } else {
                        $rows = $this->pdoRows($db, 'SELECT * FROM '.$table.' WHERE id=?', [$id]);
                        $actual = count($rows) === 1 ? $this->hash((array) $rows[0]) : null;
                    }
                    $this->need($actual === $readback[$key], 'Final raw owned row differs.');
                }
                $rows = $this->pdoRows($db, 'SELECT * FROM command_heartbeats WHERE id=?', [$audit]);
                $this->need(count($rows) === 1 && $this->hash((array) $rows[0]) === $this->hash((array) $expectedAudit), 'Final raw audit seal differs.');
            };
            $seal();
            // Existing committing listeners run first; the final captured-PDO seal runs last before commit.
            $originalDispatcher = $db->getEventDispatcher();
            $dispatcher = clone $originalDispatcher;
            $dispatcher->listen(TransactionCommitting::class, function ($event) use ($db, $seal, &$commitAttempted): void {
                if ($event->connection === $db) {
                    $seal();
                    $commitAttempted = true;
                }
            });
            $db->setEventDispatcher($dispatcher);
            try {
                $db->commit();
            } finally {
                $db->setEventDispatcher($originalDispatcher);
            }
            $acknowledged = true;
        } catch (Throwable $error) {
            if (! $commitAttempted && $db->transactionLevel() === 1 && $db->getPdo()->inTransaction()) {
                $db->rollBack();
            }
            throw new RuntimeException($commitAttempted ? 'Commit acknowledgement uncertain; independent readback required, no retry.' : $error->getMessage(), previous: $error);
        }
        try {
            $this->cache->bustSegments([SportsViewCache::SEGMENT_DASHBOARD, SportsViewCache::SEGMENT_PREDICTIONS_INDEX, SportsViewCache::SEGMENT_TEAM_GAMES_BY_TEAM]);
        } catch (Throwable) {
            return ['outcome' => $restore ? 'restored' : 'applied', 'audit_id' => $audit, 'commit_acknowledged' => $acknowledged, 'cache_invalidation' => 'failed_after_commit_no_repair_retry'];
        }

        return ['outcome' => $restore ? 'restored' : 'applied', 'audit_id' => $audit, 'commit_acknowledged' => true, 'cache_invalidation' => 'completed'];
    }

    private function describe(Connection $db): array
    {
        $spec = $this->spec();
        $game = $this->raw($db, 'cbb_games', 8363);
        $other = $this->raw($db, 'cbb_games', 8374);
        foreach ([[$game, 16372, '401921806', 135, 31, '00:30:00'], [$other, 16383, '401906786', 72, 98, '02:00:00']] as [$row, $event, $espn, $home, $away, $time]) {
            $this->need((int) $row['sport_event_id'] === $event && (string) $row['espn_event_id'] === $espn && (int) $row['home_team_id'] === $home && (int) $row['away_team_id'] === $away && (int) $row['season'] === 2027 && substr((string) $row['game_date'], 0, 10) === '2026-12-09' && $row['game_time'] === $time, 'Fixed game identity context differs.');
        }
        $this->need($other['odds_api_event_id'] === $spec['provider_event_id'], 'Correct game secondary alias differs.');
        foreach ([[16372, '401921806'], [16383, '401906786']] as [$id, $espn]) {
            $event = $this->raw($db, 'sport_events', $id);
            $this->need($event['sport'] === 'cbb' && (int) $event['season'] === 2027, 'Canonical event context differs.');
            $mapping = $db->table('sport_event_provider_mappings')->where('provider', 'espn')->where('provider_event_id', $espn)->get();
            $this->need($mapping->count() === 1 && (int) $mapping[0]->sport_event_id === $id, 'ESPN mapping differs.');
        }
        $mapping = $this->raw($db, 'sport_event_provider_mappings', 32073);
        $this->need($mapping['provider'] === 'odds_api' && $mapping['provider_event_id'] === $spec['provider_event_id'] && $mapping['provider_uid'] === null && $db->table('sport_event_provider_mappings')->where('provider', 'odds_api')->where('provider_event_id', $spec['provider_event_id'])->count() === 1, 'Unique reviewed secondary mapping differs.');
        $source = $this->raw($db, 'game_odds_snapshots', 104043);
        $latest = $this->raw($db, 'game_odds_snapshots', 104125);
        foreach ([[$source, 8363, 'restore'], [$latest, 8374, 'latest']] as [$row, $owner, $prefix]) {
            $this->need($row['sport'] === 'cbb' && $row['game_table'] === 'cbb_games' && (int) $row['game_id'] === $owner && $row['odds_api_event_id'] === $spec['provider_event_id'] && $row['payload_hash'] === $spec[$prefix.'_payload_hash'] && $this->jsonHash($db, 'game_odds_snapshots', (int) $row['id']) === $spec[$prefix.'_native_json_sha256'], 'Retained source native JSON or ownership differs.');
            $data = json_decode($row['odds_data'], true, 32, JSON_THROW_ON_ERROR);
            $this->need(($data['event_id'] ?? null) === $spec['provider_event_id'], 'Retained normalized provider identity differs.');
        }
        $sourceData = json_decode($source['odds_data'], true, 32, JSON_THROW_ON_ERROR);
        $latestData = json_decode($latest['odds_data'], true, 32, JSON_THROW_ON_ERROR);
        $this->need(CarbonImmutable::parse($sourceData['commence_time'])->utc()->format('Y-m-d H:i:s') === '2026-12-09 02:00:00' && CarbonImmutable::parse($latestData['commence_time'])->utc()->getTimestamp() - CarbonImmutable::parse('2026-12-09 02:00:00', 'UTC')->getTimestamp() === 1020, 'Reviewed source clock context differs.');
        $audit = $db->table('command_heartbeats')->where('command', self::COMMAND)->where('sport', 'cbb')->orderByDesc('id')->first();
        $auditData = $audit === null ? null : json_decode($audit->metadata, true, 64, JSON_THROW_ON_ERROR);
        $original = $game['odds_api_event_id'] === $spec['provider_event_id'] && $game['odds_updated_at'] === $source['captured_at'] && $this->jsonHash($db, 'cbb_games', 8363) === $spec['restore_native_json_sha256'] && (int) $mapping['sport_event_id'] === 16372;
        $applied = $game['odds_api_event_id'] === null && $game['odds_data'] === null && $game['odds_updated_at'] === null && (int) $mapping['sport_event_id'] === 16383;
        $this->need($original || $applied, 'Unacknowledged secondary-edge projection differs.');
        $state = $original ? 'original' : 'applied';
        if ($audit !== null) {
            $auditHash = $auditData['receipt_hash'] ?? null;
            unset($auditData['receipt_hash']);
            $this->need(is_string($auditHash) && hash_equals($auditHash, $this->hash($auditData)), 'Prior audit receipt hash differs.');
            $this->need($audit->source === 'manual' && $audit->status === 'success' && ($auditData['case'] ?? null) === $spec['case'] && ($auditData['policy_sha256'] ?? null) === $this->hash($spec) && $this->hash($auditData['execution_target'] ?? []) === $this->hash($this->target($db)), 'Prior audit authority differs.');
            $this->need(($auditData['after_game_sha256'] ?? null) === $this->rowHash($db, 'cbb_games', 8363) && ($auditData['after_mapping_sha256'] ?? null) === $this->rowHash($db, 'sport_event_provider_mappings', 32073) && $this->hash($auditData['protected'] ?? []) === $this->hash($this->protected($db)), 'Prior committed postimage drifted.');
            $this->need(($auditData['kind'] ?? null) === ($applied ? 'manual_secondary_identity_repair' : 'manual_secondary_identity_restore'), 'Prior audit transition differs.');
            $state = $applied ? 'applied' : 'restored';
        } else {
            $this->need(! $applied, 'Orphan applied projection has no audit.');
        }
        $result = ['schema' => 'cbb-secondary-identity-repair-plan-v1', 'case' => $spec['case'], 'state' => $state, 'audit_id' => $audit === null ? null : (int) $audit->id,
            'execution_target' => $this->target($db), 'policy_sha256' => $this->hash($spec),
            'game_sha256' => $this->rowHash($db, 'cbb_games', 8363), 'mapping_sha256' => $this->rowHash($db, 'sport_event_provider_mappings', 32073),
            'protected' => $this->protected($db), 'audit_history' => $this->auditHistory($db)];
        $result['fingerprint'] = $this->hash($result);

        return $result;
    }

    private function cas(Connection $db, string $table, array $before, string $expectedHash): Builder
    {
        $query = $db->table($table)->where('id', $before['id']);
        if ($db->getDriverName() === 'mysql') {
            $columns = array_map(fn ($column) => $db->getQueryGrammar()->wrap($column), array_keys($before));
            $query->whereRaw('SHA2(CAST(JSON_ARRAY('.implode(',', $columns).') AS CHAR CHARACTER SET utf8mb4),256)=?', [$expectedHash]);
        } else {
            foreach ($before as $column => $value) {
                $value === null ? $query->whereNull($column) : $query->where($column, $value);
            }
        }

        return $query;
    }

    private function protected(Connection $db, bool $raw = false): array
    {
        $scopes = [
            'cbb_games' => ['id in (8363,8374)', [], 2, ['odds_api_event_id', 'odds_data', 'odds_updated_at']],
            'cbb_teams' => ['id in (135,31,72,98)', [], 4, []],
            'sport_events' => ['id in (16372,16383)', [], 2, []],
            'sport_event_provider_mappings' => ['sport_event_id in (16372,16383) OR id=32073', [], 20, ['sport_event_id']],
            'game_odds_snapshots' => ["sport='cbb' AND game_table='cbb_games' AND game_id in (8363,8374)", [], 100, []],
            'market_quotes' => ["sport='cbb' AND game_table='cbb_games' AND game_id in (8363,8374)", [], 500, []],
            'event_input_snapshots' => ['sport_event_id in (16372,16383)', [], 20, []],
            'calculation_runs' => ['sport_event_id in (16372,16383)', [], 20, []],
            'predictions' => ['sport_event_id in (16372,16383)', [], 20, []],
            'sport_event_results' => ['sport_event_id in (16372,16383)', [], 20, []],
            'prediction_markets' => ['prediction_id in (SELECT id FROM predictions WHERE sport_event_id in (16372,16383))', [], 100, []],
            'prediction_evaluations' => ['prediction_id in (SELECT id FROM predictions WHERE sport_event_id in (16372,16383))', [], 100, []],
            'sport_elo_writer_gates' => ['1=1', [], 6, []],
        ];
        $result = [];
        foreach ($scopes as $table => [$where, $args, $cap, $exclude]) {
            $columns = $raw ? $this->rawColumns($db, $table) : $db->getSchemaBuilder()->getColumnListing($table);
            $this->need($columns !== [] && count($columns) <= 128, 'Protected schema exceeds bound.');
            // Only the reviewed changed row has an excluded field; every other mapping/game is complete.
            $rows = $db->table($table)->whereRaw($where, $args)->orderBy(in_array('id', $columns, true) ? 'id' : 'sport')->limit($cap + 1);
            if ($db->getDriverName() === 'mysql') {
                $wrapped = array_map(fn ($column) => $db->getQueryGrammar()->wrap($column), $columns);
                $hashParts = [];
                foreach ($columns as $index => $column) {
                    $field = $wrapped[$index];
                    if (in_array($column, $exclude, true)) {
                        $changed = $table === 'cbb_games' ? 8363 : 32073;
                        $field = 'CASE WHEN id='.$changed.' THEN NULL ELSE '.$field.' END';
                    }
                    $hashParts[] = $field;
                }
                $rows->selectRaw('SHA2(CAST(JSON_ARRAY('.implode(',', $hashParts).') AS CHAR CHARACTER SET utf8mb4),256) digest');
                // Current locking read closes a stale RR read-view after callbacks, then retains the seal to commit.
                if ($db->transactionLevel() > 0) {
                    $rows->sharedLock();
                }
                $values = ($raw ? collect($this->pdoRows($db, $rows->toSql(), $rows->getBindings())) : $rows->get())->map(fn ($row) => $row->digest)->all();
            } else {
                $values = ($raw ? collect($this->pdoRows($db, $rows->toSql(), $rows->getBindings())) : $rows->get())->map(function ($row) use ($table, $exclude) {
                    $value = (array) $row;
                    if (($table === 'cbb_games' && (int) $value['id'] === 8363) || ($table === 'sport_event_provider_mappings' && (int) $value['id'] === 32073)) {
                        foreach ($exclude as $column) {
                            $value[$column] = null;
                        }
                    }

                    return $this->hash($value);
                })->all();
            }
            $this->need(count($values) <= $cap, 'Protected scope exceeds row cap.');
            $result[$table] = ['count' => count($values), 'sha256' => $this->hash($values)];
        }

        return $result;
    }

    private function auditHistory(Connection $db, bool $raw = false, ?int $through = null): array
    {
        $columns = $this->rawColumns($db, 'command_heartbeats');
        $select = '*';
        if ($db->getDriverName() === 'mysql') {
            $wrapped = array_map(fn ($column) => $db->getQueryGrammar()->wrap($column), $columns);
            $select = 'id,SHA2(CAST(JSON_ARRAY('.implode(',', $wrapped).') AS CHAR CHARACTER SET utf8mb4),256) digest';
        }
        $sql = 'SELECT '.$select.' FROM command_heartbeats WHERE command=? AND sport=?'.($through === null ? '' : ' AND id<=?').' ORDER BY id LIMIT 11';
        $args = [self::COMMAND, 'cbb'];
        if ($through !== null) {
            $args[] = $through;
        }
        $rows = $raw ? $this->pdoRows($db, $sql, $args) : $db->select($sql, $args, false);
        $this->need(count($rows) <= 10, 'Manual audit history exceeds fixed-case cap.');

        return array_map(fn ($row) => ['id' => (int) $row->id, 'sha256' => $db->getDriverName() === 'mysql' ? $row->digest : $this->hash((array) $row)], $rows);
    }

    private function pdoRows(Connection $db, string $sql, array $bindings): array
    {
        $statement = $db->getPdo()->prepare($sql);
        $this->need($statement->execute($bindings), 'Final raw read refused.');

        return $statement->fetchAll(\PDO::FETCH_OBJ);
    }

    private function rawColumns(Connection $db, string $table): array
    {
        $rows = $this->pdoRows($db, $db->getDriverName() === 'mysql' ? 'SHOW COLUMNS FROM '.$table : 'PRAGMA table_info('.$table.')', []);

        return array_map(fn ($row) => $db->getDriverName() === 'mysql' ? $row->Field : $row->name, $rows);
    }

    private function raw(Connection $db, string $table, int $id): array
    {
        $columns = $db->getSchemaBuilder()->getColumnListing($table);
        $this->need($columns !== [] && count($columns) <= 128, 'Raw row schema exceeds bound.');
        if ($db->getDriverName() === 'mysql') {
            $wrapped = array_map(fn ($column) => $db->getQueryGrammar()->wrap($column), $columns);
            $size = $db->selectOne('SELECT OCTET_LENGTH(CAST(JSON_ARRAY('.implode(',', $wrapped).') AS CHAR CHARACTER SET utf8mb4)) bytes FROM '.$table.' WHERE id=?', [$id], false);
            $this->need($size !== null && (int) $size->bytes <= 4194304, 'Raw native pre-read byte cap exceeded.');
        }
        $query = $db->table($table)->where('id', $id);
        if ($db->getDriverName() === 'mysql' && $db->transactionLevel() > 0) {
            $query->lockForUpdate();
        }
        $row = $query->first();
        $this->need($row !== null, 'Required reviewed row missing.');
        $result = (array) $row;
        $this->need(strlen(json_encode($result, JSON_THROW_ON_ERROR)) <= 4194304, 'Bounded row exceeds byte cap.');

        return $result;
    }

    private function jsonHash(Connection $db, string $table, int $id): string
    {
        if ($db->getDriverName() === 'mysql') {
            $row = $db->selectOne('SELECT SHA2(CAST(odds_data AS CHAR CHARACTER SET utf8mb4),256) digest FROM '.$table.' WHERE id=?', [$id], false);

            return (string) $row->digest;
        }

        return hash('sha256', (string) ($this->raw($db, $table, $id)['odds_data'] ?? ''));
    }

    private function rowHash(Connection $db, string $table, int $id): string
    {
        if ($db->getDriverName() === 'mysql') {
            $columns = array_map(fn ($column) => $db->getQueryGrammar()->wrap($column), $db->getSchemaBuilder()->getColumnListing($table));
            $row = $db->selectOne('SELECT SHA2(CAST(JSON_ARRAY('.implode(',', $columns).') AS CHAR CHARACTER SET utf8mb4),256) digest FROM '.$table.' WHERE id=?', [$id], false);

            return (string) $row->digest;
        }

        return $this->hash($this->raw($db, $table, $id));
    }

    private function sameRow(Connection $db, string $table, array $expected, array $actual): bool
    {
        // MySQL JSON object member order is not a source correction; preserve the original native value.
        if ($db->getDriverName() === 'mysql' && is_string($expected['odds_data'] ?? null) && is_string($actual['odds_data'] ?? null)) {
            $expected['odds_data'] = $this->sorted(json_decode($expected['odds_data'], true, 32, JSON_THROW_ON_ERROR));
            $actual['odds_data'] = $this->sorted(json_decode($actual['odds_data'], true, 32, JSON_THROW_ON_ERROR));
        }

        return $expected === $actual;
    }

    private function owner(): Connection
    {
        $this->need(app()->environment(['testing', 'production']), 'Verified operator environment required.');
        $db = DB::connection();
        $pdo = $db->getPdo();
        $this->need($db->transactionLevel() === 0 && ! $pdo->inTransaction() && $db->getConfig('read') === null && $db->getConfig('write') === null && $db->getTablePrefix() === '' && ($db->getRawReadPdo() === null || $db->getRawReadPdo() === $pdo), 'Standalone coherent owner required.');
        $this->target($db);
        $db->setReconnector(static function (): never {
            throw new RuntimeException('Operator reconnect refused.');
        });

        return $db;
    }

    private function target(Connection $db): array
    {
        $pins = [];
        foreach (['app/Services/CBB/Data/CbbSecondaryIdentityRepair.php', 'app/Console/Commands/CBB/RepairSecondaryEventIdentityCommand.php', 'config/cbb_secondary_identity_repair.php', 'app/Support/SportsViewCache.php', 'composer.lock'] as $file) {
            $pins[$file] = hash_file('sha256', base_path($file));
        }
        $result = ['source_pins' => $pins, 'driver' => $db->getDriverName(), 'database' => $db->getDatabaseName(), 'code' => (string) config('app.code_version')];
        if ($db->getDriverName() === 'mysql') {
            $row = $db->selectOne('SELECT @@server_uuid uuid,DATABASE() db,@@session.time_zone zone,@@session.transaction_isolation isolation_level,@@session.transaction_read_only ro,@@global.log_bin log_bin,@@global.binlog_format binlog_format,@@global.binlog_row_image row_image', [], false);
            $this->need($row->zone === '+00:00' && $row->isolation_level === 'REPEATABLE-READ' && (int) $row->ro === 0, 'Literal writable UTC/RR owner required.');
            if (app()->environment('production')) {
                $this->need((int) $row->log_bin === 1 && $row->binlog_format === 'ROW' && $row->row_image === 'FULL', 'Production ROW/FULL logging required.');
                $this->need($row->uuid === $this->spec()['production_uuid'] && $row->db === 'production' && preg_match('/\A[a-f0-9]{40}\z/D', $result['code']) === 1, 'Production target or revision differs.');
            } else {
                $this->need(str_starts_with($row->db, 'picksports_test_'), 'Disposable native target required.');
            }
            $result['uuid'] = $row->uuid;
        } else {
            $this->need(app()->environment('testing') && $db->getDriverName() === 'sqlite' && $db->getDatabaseName() === ':memory:', 'Synthetic in-memory target required.');
        }

        return $result;
    }

    private function spec(): array
    {
        return (array) config('cbb_secondary_identity_repair');
    }

    private function sorted(array $value): array
    {
        foreach ($value as &$child) {
            if (is_array($child)) {
                $child = $this->sorted($child);
            }
        }
        unset($child);
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    private function hash(array $value): string
    {
        return hash('sha256', json_encode($this->sorted($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
    }

    private function need(bool $value, string $reason): void
    {
        if (! $value) {
            throw new RuntimeException($reason);
        }
    }
}
