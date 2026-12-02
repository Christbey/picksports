<?php

use App\Services\Predictions\PredictionPersistenceChecks;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

it('refuses an owner PDO replacement without rolling back an unrelated active transaction', function (): void {
    $connection = DB::connection();
    expect($connection->getDriverName())->toBe('sqlite')->and($connection->getDatabaseName())->toBe(':memory:');
    $owner = $connection->getPdo();
    $readOwner = $connection->getRawReadPdo();
    $reconnectorProperty = new ReflectionProperty($connection, 'reconnector');
    $originalReconnector = $reconnectorProperty->getValue($connection);
    expect(is_callable($originalReconnector))->toBeTrue();
    $reconnects = 0;
    $connection->setReconnector(function () use (&$reconnects): never {
        $reconnects++;
        throw new LogicException('The ownership cleanup must not reconnect any database.');
    });
    $owner->exec('CREATE TABLE prepared_owner_probe (value INTEGER NOT NULL)');
    $owner->exec('INSERT INTO prepared_owner_probe VALUES (0)');
    $replacement = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $replacement->exec('CREATE TABLE prepared_replacement_probe (value INTEGER NOT NULL)');
    $replacement->exec('INSERT INTO prepared_replacement_probe VALUES (0)');
    $state = static fn (PDO $pdo, string $table): array => [
        'in_transaction' => $pdo->inTransaction(),
        'value' => (int) $pdo->query('SELECT value FROM '.$table)->fetchColumn(),
    ];
    $trace = ['owner_before' => $state($owner, 'prepared_owner_probe'),
        'replacement_before' => $state($replacement, 'prepared_replacement_probe')];
    $failure = null;
    try {
        try {
            (new PredictionPersistenceChecks($connection, $owner))->transaction(function () use ($connection, $owner, $replacement, $state, &$trace): void {
                $owner->exec('UPDATE prepared_owner_probe SET value = 1');
                $connection->setPdo($replacement);
                $connection->beginTransaction();
                $replacement->exec('UPDATE prepared_replacement_probe SET value = 2');
                $trace['owner_at_handoff'] = $state($owner, 'prepared_owner_probe');
                $trace['replacement_at_handoff'] = $state($replacement, 'prepared_replacement_probe');
            });
        } catch (Throwable $error) {
            $failure = $error;
        }
        $trace['owner_after_guard'] = $state($owner, 'prepared_owner_probe');
        $trace['replacement_after_guard'] = $state($replacement, 'prepared_replacement_probe');
        $trace['reconnects_before_cleanup'] = $reconnects;
        $trace['exception'] = $failure === null ? null : ['class' => $failure::class, 'message' => $failure->getMessage()];
        $path = getenv('REVIEW_PREDICTION_PDO_TRACE');
        if ($path !== false && $path !== '') {
            $json = json_encode($trace, JSON_THROW_ON_ERROR)."\n";
            if (is_link($path) || strlen($json) + (is_file($path) ? filesize($path) : 0) > 4194304
                || file_put_contents($path, $json, FILE_APPEND | LOCK_EX) !== strlen($json)) {
                throw new RuntimeException('Owned PDO replacement trace refused.');
            }
        }
        if ($failure instanceof PDOException || $failure instanceof QueryException) {
            throw $failure;
        }
        expect($failure)->toBeInstanceOf(RuntimeException::class)
            ->and($trace['owner_after_guard'])->toBe(['in_transaction' => false, 'value' => 0])
            ->and($trace['replacement_at_handoff'])->toBe(['in_transaction' => true, 'value' => 2])
            ->and($trace['replacement_after_guard'])->toBe($trace['replacement_at_handoff'])
            ->and($reconnects)->toBe(0);
    } finally {
        // The fixture owns both isolated PDOs and restores the original connection only after evidence/assertions.
        if ($replacement->inTransaction()) {
            $replacement->rollBack();
        }
        if ($owner->inTransaction()) {
            $owner->rollBack();
        }
        $connection->setPdo($owner);
        $connection->setReadPdo($readOwner);
        $connection->setReconnector($originalReconnector);
    }
});
