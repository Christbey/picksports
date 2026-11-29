<?php

use App\Models\ModelRun;
use App\Models\ModelTrainingAttempt;
use App\Services\ML\TrainingAttemptService;
use App\Services\Predictions\ModelRunRecorder;
use Illuminate\Support\Facades\DB;

it('refuses a vetoed training state write and preserves both persisted records', function (string $phase, string $target): void {
    $cycle = app(ModelRunRecorder::class)->create(
        sport: 'nfl', runType: 'weekly_training_cycle', modelVersion: 'synthetic', featureVersion: 'synthetic', blendVersion: 'synthetic',
    );
    $cycle->update(['status' => 'running']);
    $service = app(TrainingAttemptService::class);
    $owner = $phase === 'claim' ? null : $service->claim($cycle->id, 60);
    $before = [DB::table('model_runs')->orderBy('id')->get()->toJson(), DB::table('model_training_attempts')->orderBy('id')->get()->toJson()];
    $model = $target === 'attempt' ? ModelTrainingAttempt::class : ModelRun::class;
    $hits = 0;
    $event = $phase === 'claim' && $target === 'attempt' ? 'creating' : 'updating';
    $originalDispatcher = ModelRun::getEventDispatcher();
    $ownedDispatcher = clone $originalDispatcher;
    ModelRun::setEventDispatcher($ownedDispatcher);
    $model::$event(function () use (&$hits): bool {
        $hits++;

        return false;
    });
    $caught = null;
    $result = null;
    try {
        $result = match ($phase) {
            'claim' => $service->claim($cycle->id, 60),
            'complete' => $service->complete($owner, str_repeat('a', 64), fn (): array => ['artifact_id' => 'synthetic-no-artifact']),
            'fail' => $service->fail($owner, new RuntimeException('synthetic failure')),
        };
    } catch (RuntimeException $error) {
        $caught = $error;
    } finally {
        ModelRun::setEventDispatcher($originalDispatcher);
    }
    $after = [DB::table('model_runs')->orderBy('id')->get()->toJson(), DB::table('model_training_attempts')->orderBy('id')->get()->toJson()];
    if (strlen(json_encode([$before, $after], JSON_THROW_ON_ERROR)) > 65536) {
        throw new RuntimeException('synthetic state trace budget');
    }
    fwrite(STDERR, json_encode(['phase' => $phase, 'target' => $target, 'veto_hits' => $hits,
        'normal_return' => $caught === null, 'before' => $before, 'after' => $after, 'exception_class' => $caught === null ? null : $caught::class], JSON_THROW_ON_ERROR)."\n");
    expect($hits)->toBeGreaterThan(0)->and($caught)->toBeInstanceOf(RuntimeException::class);
    expect($after)->toBe($before);
})->with([
    'claim attempt' => ['claim', 'attempt'], 'claim cycle' => ['claim', 'cycle'],
    'complete attempt' => ['complete', 'attempt'], 'complete cycle' => ['complete', 'cycle'],
    'fail attempt' => ['fail', 'attempt'], 'fail cycle' => ['fail', 'cycle'],
]);
