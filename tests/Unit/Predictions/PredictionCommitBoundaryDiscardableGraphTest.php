<?php

use App\Services\Predictions\PredictionCommitBoundary;
use App\Services\Predictions\PredictionPersistenceChecks;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Events\Dispatcher;
use Tests\TestCase;

uses(TestCase::class);

it('collects an abandoned separately owned SQLite graph without changing framework lifecycle state', function (bool $checked): void {
    $states = [];
    $makeGraph = static function (bool $checked) use (&$states): array {
        $application = app();
        $originalManager = $application->make('db.transactions');
        $manager = new DatabaseTransactionsManager;
        $pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $connection = new SQLiteConnection($pdo, ':memory:', '', ['name' => 'prediction_discardable_graph', 'driver' => 'sqlite', 'database' => ':memory:']);
        $connection->setEventDispatcher(new Dispatcher($application));
        $connection->setTransactionManager($manager);
        $connection->statement('CREATE TABLE discarded_graph_probe (id INTEGER PRIMARY KEY, value INTEGER NOT NULL)');
        $application->instance('db.transactions', $manager);
        try {
            $connection->beginTransaction();
            if ($checked) {
                $checks = new PredictionPersistenceChecks($connection, $pdo);
                $checks->transaction(static function () use ($connection): void {
                    $connection->table('discarded_graph_probe')->insert(['id' => 1, 'value' => 11]);
                });
            } else {
                $connection->transaction(static function () use ($connection): void {
                    $connection->table('discarded_graph_probe')->insert(['id' => 1, 'value' => 11]);
                });
            }
            $dispatcher = $connection->getEventDispatcher();
            $states['before_drop'] = ['checked' => $checked, 'depth' => $connection->transactionLevel(), 'pdo_active' => $pdo->inTransaction(),
                'value' => (int) $connection->table('discarded_graph_probe')->value('value'), 'boundary_attached' => $dispatcher instanceof PredictionCommitBoundary];

            // The graph is deliberately abandoned, not committed/rolled back/purged/unregistered by the test.
            return ['connection' => WeakReference::create($connection),
                'boundary' => $checked ? WeakReference::create($dispatcher) : null];
        } finally {
            // Only this test-owned temporary binding changes; no manager is reset and no transaction is repaired.
            $application->instance('db.transactions', $originalManager);
        }
    };
    $originalManagerId = spl_object_id(app('db.transactions'));
    $references = $makeGraph($checked);
    $states['manager_restored'] = spl_object_id(app('db.transactions')) === $originalManagerId;
    gc_collect_cycles();
    $connectionReleased = $references['connection']->get() === null;
    $boundaryReleased = $references['boundary'] === null || $references['boundary']->get() === null;
    $states['after_gc'] = ['connection_released' => $connectionReleased, 'boundary_released' => $boundaryReleased];
    if ($path = getenv('REVIEW_PREDICTION_DISCARDABLE_TRACE')) {
        $json = json_encode($states, JSON_THROW_ON_ERROR)."\n";
        if (is_link($path) || strlen($json) > 16384 || strlen($json) + (is_file($path) ? filesize($path) : 0) > 4194304
            || file_put_contents($path, $json, FILE_APPEND | LOCK_EX) !== strlen($json)) {
            throw new RuntimeException('Discardable graph trace refused.');
        }
    }
    expect($states['before_drop']['depth'])->toBe(1)->and($states['before_drop']['pdo_active'])->toBeTrue()
        ->and($states['before_drop']['value'])->toBe(11)->and($states['before_drop']['boundary_attached'])->toBe($checked)
        ->and($states['manager_restored'])->toBeTrue()->and($connectionReleased)->toBeTrue()->and($boundaryReleased)->toBeTrue();
})->with(['plain' => false, 'checked' => true])->group('sqlite-engine-only-contract');
