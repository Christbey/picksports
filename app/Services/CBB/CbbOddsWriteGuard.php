<?php

namespace App\Services\CBB;

use App\Models\CBB\Game;
use App\Models\GameOddsSnapshot;
use App\Models\MarketQuote;
use App\Models\SportEvent;
use App\Models\SportEventProviderMapping;
use App\Services\Sports\Exceptions\SportEventIdentityConflict;
use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\Query\Builder;
use PDO;
use Throwable;

/** Odds-only commit: no canonical creation, projection, mapping registration or correction. */
final class CbbOddsWriteGuard
{
    public function persist(Game $matched, string $incomingId, Closure $write): void
    {
        $this->need($incomingId !== '' && strlen($incomingId) <= 255);
        $connection = $matched->getConnection();
        $pdo = $connection->getPdo();
        $depth = $connection->transactionLevel();
        $read = $connection->getRawReadPdo();
        $this->need($pdo->inTransaction() === ($depth > 0), 'owner_depth');
        $this->isolation($connection, $pdo, $depth);
        foreach ([new GameOddsSnapshot, new MarketQuote, new SportEvent, new SportEventProviderMapping] as $model) {
            $this->need($model->getConnection() === $connection);
        }
        $expected = $this->context($matched->getRawOriginal());
        $references = $this->references($matched->getRawOriginal(), $incomingId);
        $mappings = $this->mappings($connection, $references, false);
        $eventIds = $this->eventIds($expected, $mappings);
        $gameIds = $this->gameIds($connection, $matched->id, $references, $eventIds, false);

        $nextArmed = false;
        $marker = null;
        $transactionWitness = null;
        try {
            if ($connection->getDriverName() === 'mysql' && $depth === 0) {
                // The acknowledgement itself can be uncertain. Never reuse a
                // possibly armed owner if BEGIN is not positively established.
                $nextArmed = true;
                $this->need($pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') === 0, 'isolation_pin');
            }
            // Manual framing avoids Laravel transaction() rolling back a
            // replacement PDO automatically when a fenced callback refuses.
            $connection->beginTransaction();
            $this->owner($connection, $pdo, $read, $depth + 1);
            $nextArmed = false;
            if ($connection->getDriverName() === 'mysql') {
                $transactionWitness = $this->transactionWitness($pdo);
                $this->need($transactionWitness['ISOLATION_LEVEL'] === 'REPEATABLE READ', 'isolation_unsupported');
            }

            $candidate = 'ps_cbb_odds_'.bin2hex(random_bytes(8));
            $this->need($pdo->exec('SAVEPOINT '.$candidate) !== false, 'savepoint_unavailable');
            $marker = $candidate;

            $events = $connection->table('sport_events')->whereIn('id', $eventIds)->orderBy('id')->lockForUpdate()->get()->map(fn ($row) => (array) $row)->all();
            $this->need(count($events) === count($eventIds));
            foreach ($events as $event) {
                $this->need($event['sport'] === 'cbb');
            }
            $games = $this->gameQuery($connection, $matched->id, $references, $eventIds)->lockForUpdate()->get()->keyBy('id');
            $this->need($games->keys()->map(fn ($id) => (int) $id)->all() === $gameIds);
            $this->need($games->count() === count($gameIds));
            $before = (array) $games->get($matched->id);
            $this->need($before !== [] && $this->context($before) === $expected, 'context_changed');
            $this->need($this->mappings($connection, $references, true) === $mappings, 'mapping_changed');
            $this->need($this->gameIds($connection, $matched->id, $references, $eventIds, true) === $gameIds, 'claim_changed');
            $this->compatible($before, $incomingId, $mappings, $games->map(fn ($row) => (array) $row)->all());

            // No observer/model hydration runs until all source-identity checks have passed.
            $locked = $matched->newInstance([], true);
            $locked->setConnection($connection->getName());
            $locked->setRawAttributes($before, true);
            $this->owner($connection, $pdo, $read, $depth + 1);
            $projection = $write($locked);
            $this->owner($connection, $pdo, $read, $depth + 1);
            $seal = function () use ($connection, $pdo, $read, $depth, $matched, $incomingId, $references, $mappings, $eventIds, $gameIds, $events, $before, $locked, $projection, $transactionWitness): void {
                $this->owner($connection, $pdo, $read, $depth + 1);
                $this->lineage($connection, $pdo, $transactionWitness);
                // Final reads must not dispatch QueryExecuted after materializing
                // a row. All current reads below use only the captured owner PDO.
                $unowned = fn (array $row): array => array_diff_key($row, array_flip(['odds_api_event_id', 'odds_data', 'odds_updated_at', 'updated_at']));
                $raw = $this->rawRows($connection, $pdo, $connection->table('cbb_games')->where('id', $matched->id)->limit(1)->lockForUpdate());
                $this->need(count($raw) === 1 && $unowned($raw[0]) === $unowned($before) && $raw[0]['odds_api_event_id'] === $incomingId, 'context_changed');
                $this->projection($connection, $pdo, $locked, $raw[0], $projection, $incomingId);
                $this->need($this->rawRows($connection, $pdo, $this->mappingQuery($connection, $references, true)) === $mappings, 'mapping_changed');
                $this->need($this->rawRows($connection, $pdo, $connection->table('sport_events')->whereIn('id', $eventIds)->orderBy('id')->lockForUpdate()) === $events);
                $claims = $this->rawRows($connection, $pdo, $this->gameQuery($connection, $matched->id, $references, $eventIds)->select('id')->lockForUpdate());
                $this->need(array_map('intval', array_column($claims, 'id')) === $gameIds, 'claim_changed');
                $this->owner($connection, $pdo, $read, $depth + 1);
                $this->lineage($connection, $pdo, $transactionWitness);
            };
            $seal();
            if ($depth === 0) {
                $this->commit($connection, $seal);
            } else {
                // The enclosing caller owns its later physical commit.
                $connection->commit();
                $this->owner($connection, $pdo, $read, $depth);
                $this->lineage($connection, $pdo, $transactionWitness);
                $this->need($pdo->exec('RELEASE SAVEPOINT '.$marker) !== false, 'savepoint_release');
                $marker = null;
            }

        } catch (Throwable $error) {
            // A same physical PDO is not evidence of the same logical transaction.
            // Never commit/roll back a callback's newly opened transaction.
            $owned = false;
            if ($pdo->inTransaction()) {
                try {
                    if ($connection->getDriverName() === 'mysql') {
                        $owned = $transactionWitness !== null && $this->transactionWitness($pdo) === $transactionWitness;
                    } elseif ($marker !== null) {
                        // This unique acknowledged marker cannot survive COMMIT;
                        // it also bounds undo to our writes in an inherited frame.
                        $owned = $pdo->exec('ROLLBACK TO SAVEPOINT '.$marker) !== false;
                    }
                } catch (Throwable) {
                    $owned = false;
                }
                if ($owned) {
                    if ($connection->getRawPdo() === $pdo && $connection->transactionLevel() > $depth) {
                        $connection->rollBack($depth);
                    } elseif ($depth === 0) {
                        $pdo->rollBack();
                        $this->quarantine($connection, $pdo);
                    } elseif ($marker !== null) {
                        $pdo->exec('ROLLBACK TO SAVEPOINT '.$marker);
                        $pdo->exec('RELEASE SAVEPOINT '.$marker);
                    }
                }
            }
            // Keep a different/unknown active logical frame attached: even
            // dropping its last PDO reference could roll it back implicitly.
            if ($nextArmed && ! $pdo->inTransaction()) {
                $this->quarantine($connection, $pdo);
            }
            throw $error;
        }
        $this->need($connection->getRawPdo() === $pdo && $connection->getRawReadPdo() === $read && $connection->transactionLevel() === $depth && $pdo->inTransaction() === ($depth > 0), 'owner_changed');
    }

    private function commit(Connection $connection, Closure $seal): void
    {
        $originalDispatcher = $connection->getEventDispatcher();
        $dispatcher = new class($originalDispatcher, $connection, $seal) implements Dispatcher
        {
            public function __construct(private readonly ?Dispatcher $delegate, private readonly Connection $owner, private readonly Closure $verify) {}

            public function dispatch($event, $payload = [], $halt = false)
            {
                $response = $this->delegate?->dispatch($event, $payload, $halt);
                if ($event instanceof TransactionCommitting && $event->connection === $this->owner) {
                    if ($this->owner->getEventDispatcher() !== $this) {
                        throw new SportEventIdentityConflict('CBB odds write refused: committing_dispatcher_changed');
                    }
                    ($this->verify)();
                }

                return $response;
            }

            public function listen($events, $listener = null)
            {
                return $this->delegate?->listen($events, $listener);
            }

            public function hasListeners($eventName)
            {
                return $this->delegate?->hasListeners($eventName);
            }

            public function subscribe($subscriber)
            {
                return $this->delegate?->subscribe($subscriber);
            }

            public function until($event, $payload = [])
            {
                return $this->dispatch($event, $payload, true);
            }

            public function push($event, $payload = [])
            {
                return $this->delegate?->push($event, $payload);
            }

            public function flush($event)
            {
                return $this->delegate?->flush($event);
            }

            public function forget($event)
            {
                return $this->delegate?->forget($event);
            }

            public function forgetPushed()
            {
                return $this->delegate?->forgetPushed();
            }
        };
        $connection->setEventDispatcher($dispatcher);
        try {
            $connection->commit();
        } finally {
            if ($connection->getEventDispatcher() === $dispatcher) {
                if ($originalDispatcher === null) {
                    $connection->unsetEventDispatcher();
                } else {
                    $connection->setEventDispatcher($originalDispatcher);
                }
            }
        }
    }

    private function quarantine(Connection $connection, PDO $pdo): void
    {
        if ($connection->getRawReadPdo() === $pdo) {
            $connection->setReadPdo(null);
        }
        if ($connection->getRawPdo() === $pdo) {
            $connection->setPdo(null);
            $connection->setReconnector(fn () => throw new SportEventIdentityConflict('CBB odds write refused: owner_quarantined'));
        }
    }

    /** No Connection query dispatch, reconnect, model hydration or source callbacks. */
    private function rawRows(Connection $connection, PDO $pdo, Builder $query): array
    {
        $statement = $pdo->prepare($query->toSql());
        $this->need($statement->execute($connection->prepareBindings($query->getBindings())), 'final_read_refused');
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $statement->closeCursor();

        return $rows;
    }

    private function context(array $row): array
    {
        return array_intersect_key($row, array_flip(['id', 'espn_event_id', 'espn_uid', 'sport_event_id', 'odds_api_event_id', 'home_team_id', 'away_team_id', 'season', 'season_type', 'game_date', 'game_time', 'status']));
    }

    private function references(array $game, string $incomingId): array
    {
        $references = [['odds_api', $incomingId, null]];
        foreach (['espn_event_id' => 'espn', 'odds_api_event_id' => 'odds_api'] as $field => $provider) {
            if (isset($game[$field]) && trim((string) $game[$field]) !== '') {
                $references[] = [$provider, (string) $game[$field], $provider === 'espn' ? ($game['espn_uid'] ?? null) : null];
            }
        }

        return array_values(array_unique($references, SORT_REGULAR));
    }

    private function mappings(Connection $connection, array $references, bool $lock): array
    {
        return $this->mappingQuery($connection, $references, $lock)->get()->map(fn ($row) => (array) $row)->all();
    }

    private function mappingQuery(Connection $connection, array $references, bool $lock): Builder
    {
        return $connection->table('sport_event_provider_mappings')->where(function ($query) use ($references): void {
            foreach ($references as [$provider, $id, $uid]) {
                $query->orWhere(fn ($query) => $query->where('provider', $provider)->where(fn ($query) => $query->where('provider_event_id', $id)->when($uid !== null && $uid !== '', fn ($query) => $query->orWhere('provider_uid', $uid))));
            }
        })->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->limit(9);
    }

    private function eventIds(array $game, array $mappings): array
    {
        $this->need(count($mappings) <= 8);
        $ids = array_column($mappings, 'sport_event_id');
        if ($game['sport_event_id'] !== null) {
            $ids[] = $game['sport_event_id'];
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        return $ids;
    }

    private function gameIds(Connection $connection, int $target, array $references, array $eventIds, bool $lock): array
    {
        $ids = $this->gameQuery($connection, $target, $references, $eventIds)
            ->when($lock, fn ($q) => $q->lockForUpdate())->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->need(count($ids) <= 8);

        return $ids;
    }

    private function gameQuery(Connection $connection, int $target, array $references, array $eventIds): Builder
    {
        $oddsIds = array_column(array_filter($references, fn ($ref) => $ref[0] === 'odds_api'), 1);

        return $connection->table('cbb_games')->where(fn ($q) => $q->where('id', $target)->orWhereIn('odds_api_event_id', $oddsIds)->orWhereIn('sport_event_id', $eventIds))->orderBy('id')->limit(9);
    }

    private function compatible(array $game, string $incomingId, array $mappings, array $games): void
    {
        $owners = $game['sport_event_id'] === null ? [] : [(int) $game['sport_event_id']];
        foreach ($mappings as $mapping) {
            if ($mapping['provider'] === 'espn' && (string) $mapping['provider_event_id'] === (string) $game['espn_event_id']) {
                $owners[] = (int) $mapping['sport_event_id'];
            }
        }
        $owners = array_values(array_unique($owners));
        $this->need(count($owners) <= 1);
        foreach ($mappings as $mapping) {
            $this->need($owners !== [] && (int) $mapping['sport_event_id'] === $owners[0]);
        }
        foreach ($games as $other) {
            if ((int) $other['id'] !== (int) $game['id']) {
                $this->need(! in_array((string) $other['odds_api_event_id'], array_filter([$incomingId, (string) $game['odds_api_event_id']], fn ($id) => $id !== ''), true) && ($owners === [] || (int) $other['sport_event_id'] !== $owners[0]));
            }
        }
    }

    /** No SESSION mutation; unknown actual MySQL transaction isolation is a refusal. */
    private function isolation(Connection $connection, PDO $pdo, int $depth): void
    {
        if ($connection->getDriverName() === 'sqlite') {
            $this->need((int) $pdo->query('PRAGMA read_uncommitted')->fetchColumn() === 0, 'isolation_unsupported');

            return;
        }
        $this->need($connection->getDriverName() === 'mysql', 'isolation_unsupported');
        if ($depth === 0) {
            return;
        }
        $witness = $this->transactionWitness($pdo);
        $this->need($witness['ISOLATION_LEVEL'] === 'REPEATABLE READ', 'isolation_unsupported');
    }

    private function transactionWitness(PDO $pdo): array
    {
        try {
            $statement = $pdo->query("SELECT t.THREAD_ID, t.EVENT_ID, t.ISOLATION_LEVEL, t.AUTOCOMMIT FROM performance_schema.events_transactions_current t JOIN performance_schema.threads c ON c.THREAD_ID=t.THREAD_ID WHERE c.PROCESSLIST_ID=CONNECTION_ID() AND t.STATE='ACTIVE' AND t.END_EVENT_ID IS NULL");
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
            $statement->closeCursor();
        } catch (Throwable) {
            $this->need(false, 'isolation_unavailable');
        }
        $this->need(count($rows) === 1 && $rows[0]['AUTOCOMMIT'] === 'NO', 'isolation_unsupported');

        return array_map('strval', $rows[0]);
    }

    private function lineage(Connection $connection, PDO $pdo, ?array $witness): void
    {
        if ($connection->getDriverName() === 'mysql') {
            $this->need($witness !== null && $this->transactionWitness($pdo) === $witness, 'owner_lineage_changed');
        }
    }

    private function projection(Connection $connection, PDO $pdo, Game $game, array $after, mixed $projection, string $incomingId): void
    {
        $this->need(is_array($projection) && array_keys($projection) === ['odds_api_event_id', 'odds_data', 'odds_updated_at']
            && $projection['odds_api_event_id'] === $incomingId && is_array($projection['odds_data'])
            && $projection['odds_updated_at'] instanceof \DateTimeInterface, 'projection_contract');
        $json = json_encode($projection['odds_data'], JSON_THROW_ON_ERROR);
        $this->need(strlen($json) <= 20971520, 'projection_bound');
        if ($connection->getDriverName() === 'mysql') {
            // Compare the intended data through the SAME native JSON representation
            // used by storage; no float rounding or global hasher change.
            $q = $pdo->prepare('SELECT CAST(? AS JSON)');
            $this->need($q->execute([$json]), 'projection_contract');
            $json = $q->fetchColumn();
            $q->closeCursor();
        }
        $this->need($this->jsonValue(json_decode($json, false, 512, JSON_THROW_ON_ERROR))
            === $this->jsonValue(json_decode($after['odds_data'], false, 512, JSON_THROW_ON_ERROR))
            && $after['odds_updated_at'] === $game->fromDateTime($projection['odds_updated_at']), 'projection_changed');
    }

    private function jsonValue(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $properties = get_object_vars($value);
            ksort($properties);

            return ['object', array_map(fn ($item) => $this->jsonValue($item), $properties)];
        }
        if (is_array($value)) {
            return ['list', array_map(fn ($item) => $this->jsonValue($item), $value)];
        }

        return $value;
    }

    private function owner(Connection $connection, PDO $pdo, mixed $read, int $depth): void
    {
        $this->need($connection->getRawPdo() === $pdo && $connection->getRawReadPdo() === $read, 'owner_changed');
        $this->need($connection->transactionLevel() === $depth && $pdo->inTransaction(), 'owner_depth');
    }

    private function need(bool $ok, string $reason = 'identity_conflict'): void
    {
        if (! $ok) {
            throw new SportEventIdentityConflict('CBB odds write refused: '.$reason);
        }
    }
}
