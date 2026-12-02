<?php

use App\Services\ML\TrainingAttemptService;
use App\Services\Predictions\ModelRunRecorder;

it('retains the supported eight thousand character UTF8 failure message', function (): void {
    $cycle = app(ModelRunRecorder::class)->create(sport: 'nfl', runType: 'weekly_training_cycle', modelVersion: 'synthetic', featureVersion: 'synthetic', blendVersion: 'synthetic');
    $cycle->update(['status' => 'running']);
    $service = app(TrainingAttemptService::class);
    $owner = $service->claim($cycle->id, 60);
    $message = str_repeat('é', 8000);
    expect($service->fail($owner, new RuntimeException($message)))->toBeTrue()
        ->and($owner->fresh()->failure_message)->toBe($message)
        ->and($cycle->fresh()->metadata['error'])->toBe($message)
        ->and($cycle->fresh()->status)->toBe('failed');
});
