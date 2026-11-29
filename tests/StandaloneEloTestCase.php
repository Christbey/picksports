<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;

/** No wrapping transaction: exercises the real gate-before-source transaction boundary. */
abstract class StandaloneEloTestCase extends StandaloneDatabaseTestCase
{
    protected function tearDown(): void
    {
        try {
            if (isset($this->app) && $this->app->bound('db')) {
                $connection = DB::connection();
                if ($connection->getDriverName() === 'mysql') {
                    // Mixed native partitions may run a transaction-wrapped Feature test next.
                    $this->truncateDatabaseTables();
                } else {
                    RefreshDatabaseState::$migrated = false;
                    RefreshDatabaseState::$inMemoryConnections = [];
                    $connection->disconnect();
                }
            }
        } finally {
            parent::tearDown();
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetStandaloneDatabase();
    }
}
