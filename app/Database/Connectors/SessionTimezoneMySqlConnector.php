<?php

namespace App\Database\Connectors;

use Illuminate\Database\Connectors\MySqlConnector;
use InvalidArgumentException;
use PDO;

/** Validate the opt-in before opening a new owner; never repair an existing PDO. */
class SessionTimezoneMySqlConnector extends MySqlConnector
{
    public function connect(array $config): PDO
    {
        $timezone = $config['timezone'] ?? null;
        if ($timezone !== null && $timezone !== '+00:00') {
            throw new InvalidArgumentException('MySQL session timezone must be unset or exactly +00:00.');
        }

        return parent::connect($config);
    }
}
