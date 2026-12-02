<?php

use App\Models\ModelRun;
use App\Models\ModelTrainingAttempt;
use App\Services\ML\TrainingAttemptService;
use App\Services\Predictions\ModelRunRecorder;
use Illuminate\Support\Facades\DB;

it('refuses rewritten training completion state before acknowledging its receipt', function (string $fault): void {
    $cycle = app(ModelRunRecorder::class)->create(
        sport: 'nfl', runType: 'weekly_training_cycle', modelVersion: 'synthetic', featureVersion: 'synthetic', blendVersion: 'synthetic',
    );
    $cycle->update(['status' => 'running']);
    $service = app(TrainingAttemptService::class);
    $owner = $service->claim($cycle->id, 60);
    $snapshot = fn (): array => [DB::table('model_runs')->orderBy('id')->get()->toArray(), DB::table('model_training_attempts')->orderBy('id')->get()->toArray()];
    $before = $snapshot();
    $original = ModelRun::getEventDispatcher();
    ModelRun::setEventDispatcher(clone $original);
    $hits = 0;
    if ($fault === 'rewrite_attempt') {
        ModelTrainingAttempt::updating(function (ModelTrainingAttempt $attempt) use (&$hits): void {
            $hits++;
            $attempt->status = 'failed';
        });
    } else {
        ModelRun::updating(function () use (&$hits, $owner): void {
            $hits++;
            DB::table('model_training_attempts')->where('id', $owner->id)->update(['output_hash' => str_repeat('b', 64)]);
        });
    }
    $caught = null;
    try {
        $service->complete($owner, str_repeat('a', 64), fn (): array => ['artifact_id' => 'synthetic-no-artifact']);
    } catch (RuntimeException $error) {
        $caught = $error;
    } finally {
        ModelRun::setEventDispatcher($original);
    }
    $after = $snapshot();
    fwrite(STDERR, json_encode(['fault' => $fault, 'callback_hits' => $hits,
        'normal_return' => $caught === null, 'exception_class' => $caught === null ? null : $caught::class,
        'pre' => $before, 'post' => $after], JSON_THROW_ON_ERROR)."\n");
    expect(ModelRun::getEventDispatcher())->toBe($original)
        ->and($hits)->toBeGreaterThan(0)->and($caught)->toBeInstanceOf(RuntimeException::class)
        ->and($after)->toEqual($before);
})->with(['rewrite_attempt', 'later_cycle_corruption']);
