<?php

namespace App\Services\CFB\Data;

use App\Models\CFB\PlayerStat;
use LogicException;

/** A detached consumer projection; original raw evidence stays on its source model. */
final class CfbPlayerStatReadProjection extends PlayerStat
{
    public function save(array $options = []): never
    {
        throw new LogicException('CFB effective read projections cannot be persisted.');
    }

    public function delete(): never
    {
        throw new LogicException('CFB effective read projections cannot be deleted.');
    }

    protected function incrementOrDecrement($column, $amount, $extra, $method): never
    {
        throw new LogicException('CFB effective read projections cannot change persisted evidence.');
    }
}
