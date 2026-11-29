<?php

use App\Exceptions\EloAdmissionRefused;
use App\Models\NFL\Team;
use App\Services\Sports\Elo\EloPersistenceBatch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

it('closes its original physical PDO before any reconnect can mask failed owned cleanup', function (bool $disconnect): void {
    expect(DB::connection()->getDriverName())->toBe('sqlite');
    Http::preventStrayRequests();
    $team = Team::factory()->create(['elo_rating' => 1500]);
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $readPdo = $connection->getRawReadPdo();
    $reconnectorProperty = new ReflectionProperty($connection, 'reconnector');
    $originalReconnector = $reconnectorProperty->getValue($connection);
    $dispatcher = Model::getEventDispatcher();
    Model::setEventDispatcher(clone $dispatcher);
    $hits = 0;
    $reconnects = 0;
    $connection->setReconnector(function () use (&$reconnects): never {
        $reconnects++;
        throw new RuntimeException('synthetic-reconnector-refusal-no-external-connection');
    });
    Team::updated(function (Team $row) use ($team, $connection, $disconnect, &$hits): void {
        if ((int) $row->id !== (int) $team->id) {
            return;
        }
        $hits++;
        if ($disconnect) {
            $connection->disconnect();
        }
    });
    $caught = null;
    $result = null;
    $boundary = null;
    try {
        try {
            $result = $connection->transaction(function () use ($team, $connection): string {
                $batch = new EloPersistenceBatch($connection);
                $batch->save($team, ['elo_rating' => 1481]);
                $batch->verify();

                return 'acknowledged';
            });
        } catch (Throwable $error) {
            $caught = $error;
        }
        // No getPdo()/ORM query here: inspect the captured original without reconnecting or guardian cleanup.
        $boundary = ['hits' => $hits, 'reconnect_calls' => $reconnects, 'result' => $result,
            'exception' => $caught === null ? null : ['class' => $caught::class, 'message' => $caught->getMessage()],
            'raw_connection_is_original' => $connection->getRawPdo() === $pdo,
            'raw_connection_is_null' => $connection->getRawPdo() === null,
            'depth' => $connection->transactionLevel(), 'original_physical' => $pdo->inTransaction(),
            'original_team_rating' => $pdo->query('SELECT elo_rating FROM nfl_teams WHERE id = '.(int) $team->id)->fetchColumn()];
        fwrite(STDERR, json_encode(['case' => $disconnect ? 'disconnect-reconnector-refuses' : 'unchanged-owner-positive',
            'boundary_before_guardian' => $boundary], JSON_THROW_ON_ERROR).PHP_EOL);
        expect($hits)->toBe(1);
        if ($disconnect) {
            expect($caught)->toBeInstanceOf(EloAdmissionRefused::class)->and($result)->toBeNull()
                ->and($boundary['reconnect_calls'])->toBe(0)->and($boundary['original_physical'])->toBeFalse()
                ->and((float) $boundary['original_team_rating'])->toBe(1500.0);
        } else {
            expect($caught)->toBeNull()->and($result)->toBe('acknowledged')
                ->and($boundary['reconnect_calls'])->toBe(0)->and($boundary['original_physical'])->toBeFalse()
                ->and((float) $boundary['original_team_rating'])->toBe(1481.0);
        }
        expect($boundary['depth'])->toBe(0);
    } finally {
        Model::setEventDispatcher($dispatcher);
        // Guardian acts only after the immutable observation/assertion boundary; it is not proof of service cleanup.
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $reconnectorProperty->setValue($connection, $originalReconnector);
        $connection->setPdo($pdo);
        $connection->setReadPdo($readPdo);
    }
})->with(['disconnected-original-owner' => true, 'unchanged-original-owner' => false]);
