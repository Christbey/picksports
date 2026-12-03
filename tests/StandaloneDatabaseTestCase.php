<?php

namespace Tests;

use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\TestDatabaseSafety;

/** Dedicated disposable standalone fixture processes may share their migrated schema. */
abstract class StandaloneDatabaseTestCase extends TestCase
{
    use DatabaseTruncation {
        truncateDatabaseTables as private truncateNativeFixtureTables;
    }

    protected array $exceptTables = ['model_training_transfer_budgets'];

    protected function truncateDatabaseTables(): void
    {
        $connection = DB::connection();
        $pdo = $connection->getPdo();
        $configuration = $connection->getConfig();
        $firstNativeMigration = $connection->getDriverName() === 'mysql' && ! RefreshDatabaseState::$migrated;
        TestDatabaseSafety::assertSafe(config()->all(), app()->configurationIsCached(),
            Env::get('PICKSPORTS_TEST_MYSQL_DATABASE'), Env::get('PICKSPORTS_TEST_MYSQL_SOCKET'));
        if ($connection->transactionLevel() !== 0 || $pdo->inTransaction()) {
            throw new RuntimeException('Standalone fixture reset requires a standalone connection.');
        }
        if ($connection->getDriverName() === 'mysql') {
            $this->truncateNativeFixtureTables();
            $connection->table('nfl_pregame_release_authority')->insertOrIgnore(['id' => 1, 'managed' => false, 'generation' => 0]);
            // These are the only fresh-schema singleton/default rows consumed by these fixtures.
            if ($connection->table('model_training_transfer_budgets')->pluck('id')->all() !== [1]) {
                throw new RuntimeException('Standalone fixture transfer-budget singleton changed.');
            }
            foreach (['nfl', 'nba', 'mlb', 'cbb', 'wcbb', 'wnba'] as $sport) {
                $connection->table('sport_elo_writer_gates')->insertOrIgnore([
                    'sport' => $sport, 'mode' => 'disabled', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $gates = $connection->table('sport_elo_writer_gates')->orderBy('sport')->get();
            if ($gates->pluck('sport')->all() !== ['cbb', 'mlb', 'nba', 'nfl', 'wcbb', 'wnba']) {
                throw new RuntimeException('Standalone fixture Elo default inventory changed.');
            }
            foreach ($gates as $gate) {
                if ($gate->mode !== 'disabled' || (int) $gate->protocol_version !== 1 || (int) $gate->generation !== 0
                    || $gate->calculation_version !== null || $gate->configuration_hash !== null
                    || $gate->drain_reference !== null || $gate->drain_verified_at !== null) {
                    throw new RuntimeException('Standalone fixture Elo migration defaults changed.');
                }
            }
        }
        // Laravel db:wipe intentionally disconnects the PDO during the first migrate:fresh.
        // Subsequent truncations must retain their exact PDO; neither path may consume an open transaction.
        $currentPdo = $connection->getPdo();
        TestDatabaseSafety::assertSafe(config()->all(), app()->configurationIsCached(),
            Env::get('PICKSPORTS_TEST_MYSQL_DATABASE'), Env::get('PICKSPORTS_TEST_MYSQL_SOCKET'));
        if (DB::connection() !== $connection || $connection->getConfig() !== $configuration
            || (! $firstNativeMigration && $currentPdo !== $pdo)
            || $connection->transactionLevel() !== 0 || $pdo->inTransaction() || $currentPdo->inTransaction()) {
            throw new RuntimeException('Standalone fixture reset changed its safe standalone connection or PDO.');
        }
    }

    protected function resetStandaloneDatabase(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
        }
    }
}
