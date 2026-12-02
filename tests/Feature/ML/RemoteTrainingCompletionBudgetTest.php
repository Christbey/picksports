<?php

use App\Services\ML\RemoteTrainingCompletionBudget;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    $this->completionRoot = sys_get_temp_dir().'/ml-completion-'.Str::uuid();
    config(['ml.remote.staging_directory' => $this->completionRoot, 'ml.remote.maximum_total_bytes' => 1024,
        'ml.remote.maximum_input_bytes' => 1024, 'ml.remote.maximum_staging_bytes' => 1024,
        'ml.remote.minimum_free_disk_bytes' => 1024, 'ml.storage.cache_disk' => 'ml-cache']);
    Storage::fake('ml-cache');
});

afterEach(function () {
    File::deleteDirectory($this->completionRoot);
});

it('refuses a concurrent completion before its callback and releases admission after success', function () {
    $budget = new RemoteTrainingCompletionBudget;
    expect($budget->run(function () use ($budget) {
        expect(fn () => $budget->run(fn () => throw new RuntimeException('must not run')))
            ->toThrow(HttpException::class, 'busy');

        return 'complete';
    }))->toBe('complete');
    expect($budget->run(fn () => 'next'))->toBe('next');
});

it('releases completion admission after callback failure', function () {
    $budget = new RemoteTrainingCompletionBudget;
    expect(fn () => $budget->run(fn () => throw new RuntimeException('failed')))->toThrow(RuntimeException::class, 'failed');
    expect($budget->run(fn () => 'next'))->toBe('next');
});

it('refuses insufficient capacity before any completion work', function () {
    $budget = new class extends RemoteTrainingCompletionBudget
    {
        protected function freeBytes(string $directory): float|false
        {
            return 1;
        }
    };
    expect(fn () => $budget->run(fn () => throw new RuntimeException('must not run')))
        ->toThrow(HttpException::class, 'disk budget');
});

it('reserves upload, input and registration copy peaks plus remaining disk floor', function () {
    expect((new RemoteTrainingCompletionBudget)->requiredBytes())->toBe(9 * 1024);
});
