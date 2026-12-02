<?php

use App\Models\ModelRun;
use App\Services\ML\TrainingAttemptService;
use App\Services\Predictions\ModelRunRecorder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->cycle = app(ModelRunRecorder::class)->create(
        sport: 'nfl', runType: 'weekly_training_cycle', modelVersion: 'synthetic', featureVersion: 'synthetic', blendVersion: 'synthetic',
    );
    $this->cycle->update(['status' => 'running']);
    $this->service = app(TrainingAttemptService::class);
    $this->owner = $this->service->claim($this->cycle->id, 60);
});

it('unwinds a leaked inner savepoint while preserving the callers original transaction and complete pair', function (): void {
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $depth = $connection->transactionLevel();
    $active = $pdo->inTransaction();
    $snapshot = fn (): array => [DB::table('model_runs')->orderBy('id')->get()->toJson(), DB::table('model_training_attempts')->orderBy('id')->get()->toJson()];
    $before = $snapshot();
    $original = ModelRun::getEventDispatcher();
    ModelRun::setEventDispatcher(clone $original);
    $hits = 0;
    ModelRun::updating(function () use ($connection, &$hits): void {
        $hits++;
        $connection->beginTransaction();
    });
    $caught = null;
    try {
        $this->service->complete($this->owner, str_repeat('a', 64), fn (): array => ['artifact_id' => 'synthetic']);
    } catch (RuntimeException $error) {
        $caught = $error;
    } finally {
        ModelRun::setEventDispatcher($original);
    }
    $observedDepth = $connection->transactionLevel();
    $samePdo = $connection->getPdo() === $pdo;
    $observedActive = $pdo->inTransaction();
    $after = $snapshot();
    fwrite(STDERR, json_encode(['control' => 'inner_savepoint', 'callback_hits' => $hits, 'normal_return' => $caught === null,
        'exception_class' => $caught === null ? null : $caught::class, 'original_depth' => $depth, 'observed_depth' => $observedDepth,
        'same_pdo' => $samePdo, 'original_pdo_active' => $active, 'observed_pdo_active' => $observedActive,
        'pair_equal' => $after === $before, 'before_sha256' => hash('sha256', json_encode($before)), 'after_sha256' => hash('sha256', json_encode($after))], JSON_THROW_ON_ERROR)."\n");
    try {
        expect($hits)->toBe(1)->and($caught)->toBeInstanceOf(RuntimeException::class)
            ->and($observedDepth)->toBe($depth)->and($samePdo)->toBeTrue()->and($observedActive)->toBe($active)
            ->and(ModelRun::getEventDispatcher())->toBe($original)->and($after)->toBe($before);
    } finally {
        // Correct only this control's leaked inner scope if a regression occurred;
        // assertions above use the observed state before this cleanup.
        if ($connection->getPdo() === $pdo && $connection->transactionLevel() > $depth) {
            $connection->rollBack($depth);
        }
    }
});

it('refuses a later oversized attempt result through scalar SQL before transferring its body', function (): void {
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $depth = $connection->transactionLevel();
    $snapshot = fn (): array => [DB::table('model_runs')->orderBy('id')->get()->toJson(), DB::table('model_training_attempts')->orderBy('id')->get()->toJson()];
    $before = $snapshot();
    $originalModel = ModelRun::getEventDispatcher();
    $originalSql = $connection->getEventDispatcher();
    ModelRun::setEventDispatcher(clone $originalModel);
    $connection->setEventDispatcher(clone $originalSql);
    $hits = 0;
    $capturing = false;
    $lengthProbes = 0;
    $bodyReads = 0;
    $connection->getEventDispatcher()->listen(QueryExecuted::class, function (QueryExecuted $query) use (&$capturing, &$lengthProbes, &$bodyReads): void {
        if (! $capturing) {
            return;
        }
        $sql = strtolower($query->sql);
        if (! str_starts_with(ltrim($sql), 'select') || ! str_contains($sql, 'model_training_attempts')) {
            return;
        }
        $columns = explode(' from ', $sql, 2)[0];
        if (str_contains($columns, 'length(')) {
            $lengthProbes++;
        } elseif (str_contains($columns, 'result') || str_contains($columns, '*')) {
            $bodyReads++;
        }
    });
    $owner = $this->owner;
    ModelRun::updating(function () use (&$hits, &$capturing, $owner): void {
        $hits++;
        $capturing = true;
        DB::table('model_training_attempts')->where('id', $owner->id)->update([
            'result' => json_encode(['oversized' => str_repeat('x', 2097152 + 64)], JSON_THROW_ON_ERROR),
        ]);
    });
    $caught = null;
    try {
        $this->service->complete($this->owner, str_repeat('a', 64), fn (): array => ['artifact_id' => 'synthetic']);
    } catch (RuntimeException $error) {
        $caught = $error;
    } finally {
        $capturing = false;
        ModelRun::setEventDispatcher($originalModel);
        $connection->setEventDispatcher($originalSql);
    }
    $after = $snapshot();
    fwrite(STDERR, json_encode(['control' => 'oversized_result', 'callback_hits' => $hits, 'normal_return' => $caught === null,
        'exception_class' => $caught === null ? null : $caught::class, 'scalar_length_selects' => $lengthProbes, 'result_body_selects' => $bodyReads,
        'pair_equal' => $after === $before, 'before_sha256' => hash('sha256', json_encode($before)), 'after_sha256' => hash('sha256', json_encode($after))], JSON_THROW_ON_ERROR)."\n");
    expect($hits)->toBe(1)->and($caught)->toBeInstanceOf(RuntimeException::class)
        ->and($lengthProbes)->toBeGreaterThan(0)->and($bodyReads)->toBe(0)
        ->and($connection->transactionLevel())->toBe($depth)->and($connection->getPdo())->toBe($pdo)
        ->and(ModelRun::getEventDispatcher())->toBe($originalModel)->and($connection->getEventDispatcher())->toBe($originalSql)
        ->and($after)->toBe($before);
});
