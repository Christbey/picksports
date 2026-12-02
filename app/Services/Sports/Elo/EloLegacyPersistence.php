<?php

namespace App\Services\Sports\Elo;

use App\Exceptions\EloAdmissionRefused;
use DateTimeInterface;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;

/** Persistence admission only: no change to rating arithmetic or managed authority. */
class EloLegacyPersistence
{
    public function updateRating(Model $entity, int|float $rating, Connection $connection): void
    {
        if ($entity->getConnection() !== $connection) {
            $this->refuse();
        }
        $pdo = $connection->getPdo();
        $table = $entity->getTable();
        $id = $entity->getKey();
        $key = $entity->getKeyName();
        $expected = $this->decimal($rating);
        if (! $entity->exists || $id === null || $connection->transactionLevel() < 1
            || $entity->update(['elo_rating' => $rating]) !== true
            || $entity->getKey() !== $id || $entity->getKeyName() !== $key || $entity->getTable() !== $table
            || $entity->getConnection() !== $connection || $connection->getPdo() !== $pdo) {
            $this->refuse();
        }
        $stored = $connection->table($table)->useWritePdo()->where($key, $id)->first(['elo_rating']);
        if ($stored === null || $this->decimal($stored->elo_rating) !== $expected || $connection->getPdo() !== $pdo) {
            $this->refuse();
        }
    }

    /** Caller holds the Game/entity locks; selected connection owns the history too. */
    public function history(Model $prototype, Connection $connection, array $identity, array $values, bool $insertOnly = false): Model
    {
        if ($prototype->getConnection() !== $connection) {
            $this->refuse();
        }
        $pdo = $connection->getPdo();
        $table = $prototype->getTable();
        if ($connection->transactionLevel() < 1) {
            $this->refuse();
        }
        // Stage canonical storage scalars before any save callbacks can rewrite model memory.
        $planned = $prototype->newInstance();
        $planned->setConnection($connection->getName());
        $planned->fill([...$identity, ...$values]);
        $expected = $planned->getAttributes();
        foreach ($identity as $field => $value) {
            if (! array_key_exists($field, $expected) || $this->scalar($field, $expected[$field]) !== $this->scalar($field, $value)) {
                $this->refuse();
            }
        }
        $record = $insertOnly ? null : $prototype->newQuery()->where($identity)->lockForUpdate()->first();
        $record ??= $prototype->newInstance();
        $record->setConnection($connection->getName());
        $record->fill([...$identity, ...$values]);
        $oldId = $record->exists ? $record->getKey() : null;
        $key = $prototype->getKeyName();
        if ($record->getConnection() !== $connection || $record->getTable() !== $table || $record->getKeyName() !== $key) {
            $this->refuse();
        }
        if ($record->save() !== true || ! $record->exists || $record->getKey() === null
            || ($oldId !== null && $record->getKey() !== $oldId) || $record->getKeyName() !== $key || $record->getTable() !== $table
            || $record->getConnection() !== $connection || $connection->getPdo() !== $pdo) {
            $this->refuse();
        }
        $stored = $connection->table($table)->useWritePdo()->where($key, $record->getKey())->first(array_keys($expected));
        if ($stored === null) {
            $this->refuse();
        }
        foreach ($expected as $field => $value) {
            if ($this->scalar($field, $stored->{$field}) !== $this->scalar($field, $value)) {
                $this->refuse();
            }
        }

        if ($record->getConnection() !== $connection || $connection->getPdo() !== $pdo) {
            $this->refuse();
        }

        return $record;
    }

    public function insertRow(Connection $connection, string $table, array $values): int
    {
        $pdo = $connection->getPdo();
        if ($connection->transactionLevel() < 1) {
            $this->refuse();
        }
        $expected = [];
        foreach ($values as $field => $value) {
            $expected[$field] = $this->scalar($field, $value);
        }
        $id = $connection->table($table)->insertGetId($values);
        $stored = $connection->table($table)->useWritePdo()->where('id', $id)->first(array_keys($values));
        if (! is_int($id) || $id < 1 || $stored === null || $connection->getPdo() !== $pdo) {
            $this->refuse();
        }
        foreach ($expected as $field => $value) {
            if ($this->scalar($field, $stored->{$field}) !== $value) {
                $this->refuse();
            }
        }
        if ($connection->getPdo() !== $pdo) {
            $this->refuse();
        }

        return $id;
    }

    /** Admit an initial legacy write only; unreceipted prior effects require explicit reviewed cutover. */
    public function requireLegacyLineageAdmission(Model $game, string $historyClass, array $teamIds): void
    {
        $connection = $game->getConnection();
        $pdo = $connection->getPdo();
        $rawDay = $game->getRawOriginal('game_date');
        if (! is_string($rawDay) || preg_match('/\A([0-9]{4}-[0-9]{2}-[0-9]{2})(?: 00:00:00)?\z/', $rawDay, $parts) !== 1) {
            throw new EloAdmissionRefused('legacy_calendar_source_requires_review', [], []);
        }
        $prototype = (new $historyClass)->setConnection($connection->getName());
        if ($prototype->getConnection() !== $connection || $prototype->getConnection()->getPdo() !== $pdo) {
            $this->refuse();
        }
        // History locks follow the already-held Game and sorted Team locks. Never join/lock another Game here.
        $prior = $prototype->newQuery()->whereIn('team_id', $teamIds)
            ->where(fn ($query) => $query->where('game_id', '!=', $game->getKey())->orWhereNull('game_id'))->orderBy('id')->lockForUpdate()->limit(1)->first(['id']);
        if ($prior !== null) {
            throw new EloAdmissionRefused('legacy_unreceipted_lineage_requires_cutover', [], [], [
                'game_id' => $game->getKey(), 'action' => 'Preview current state and obtain reviewed sport-specific baseline admission; historical source truth is not inferred.',
            ]);
        }
        if ($connection->getPdo() !== $pdo) {
            $this->refuse();
        }
    }

    public function scalar(string $field, mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (in_array($field, ['created_at', 'updated_at'], true)) {
            $text = $value instanceof DateTimeInterface ? $value->format('Y-m-d H:i:s') : (string) $value;
            if (preg_match('/\A([0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2})(?:\.0{1,6})?\z/', $text, $match) !== 1) {
                $this->refuse();
            }

            return $match[1];
        }
        if (in_array($field, ['date', 'game_date'], true)) {
            $text = $value instanceof DateTimeInterface ? $value->format('Y-m-d') : (string) $value;
            if (preg_match('/\A([0-9]{4}-[0-9]{2}-[0-9]{2})(?: 00:00:00)?\z/', $text, $match) !== 1) {
                $this->refuse();
            }

            return $match[1];
        }
        if (in_array($field, ['elo_rating', 'elo_change', 'elo_before', 'team_id', 'player_id', 'game_id', 'season', 'week', 'games_started', 'season_initialization_id', 'active_slot', 'rating_before', 'baseline_rating', 'rating_after', 'regression_factor', 'source_history_id', 'initial_rating', 'prior_rating', 'source_rating_id'], true)) {
            return $this->decimal($value);
        }
        if (! is_scalar($value)) {
            $this->refuse();
        }

        return (string) $value;
    }

    /** Exact decimal equivalence, removing only insignificant zeros; never round a stored value. */
    public function decimal(mixed $value): string
    {
        if ((! is_int($value) && ! is_float($value) && ! is_string($value))
            || (is_float($value) && ! is_finite($value))) {
            $this->refuse();
        }
        $text = is_float($value) ? json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION) : (string) $value;
        if (strlen($text) > 128 || preg_match('/\A(-?)([0-9]+)(?:\.([0-9]+))?(?:[eE]([+-]?[0-9]{1,2}))?\z/', $text, $parts) !== 1) {
            $this->refuse();
        }
        $fraction = $parts[3] ?? '';
        $exponent = (int) ($parts[4] ?? 0);
        if (abs($exponent) > 64) {
            $this->refuse();
        }
        $digits = $parts[2].$fraction;
        $point = strlen($parts[2]) + $exponent;
        if ($point < 0) {
            $digits = str_repeat('0', -$point).$digits;
            $point = 0;
        }
        if ($point > strlen($digits)) {
            $digits .= str_repeat('0', $point - strlen($digits));
        }
        $whole = ltrim(substr($digits, 0, $point), '0');
        $whole = $whole === '' ? '0' : $whole;
        $fraction = rtrim(substr($digits, $point), '0');
        $zero = $whole === '0' && $fraction === '';

        return ($parts[1] === '-' && ! $zero ? '-' : '').$whole.($fraction === '' ? '' : '.'.$fraction);
    }

    private function refuse(): never
    {
        throw new EloAdmissionRefused('legacy_persistence_refused', [], []);
    }
}
