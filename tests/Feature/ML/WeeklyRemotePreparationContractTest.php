<?php

use App\Models\ModelTrainingWorker;
use App\Services\ML\ShadowArtifactSelector;
use App\Services\ML\WeeklyChallengerTrainingService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

it('prepares NFL remote work through the real historical command without the retired regrade operation', function () {
    Http::preventStrayRequests();
    $root = sys_get_temp_dir().'/weekly-contract-'.Str::uuid();
    Storage::fake('weekly-contract-source');
    Storage::fake('weekly-contract-cache');
    config(['ml.remote.enabled' => true, 'nfl_ml.weekly_training.enabled' => true,
        'ml.storage.disk' => 'weekly-contract-source', 'ml.storage.cache_disk' => 'weekly-contract-cache',
        'nfl_ml.weekly_training.work_directory' => $root]);
    $worker = ModelTrainingWorker::query()->create(['id' => (string) Str::uuid(), 'name' => 'Synthetic mini',
        'token_hash' => hash('sha256', 'synthetic-worker-token'), 'sports' => ['nfl'],
        'abilities' => ['training:read', 'training:claim', 'training:upload', 'training:complete'],
        'expires_at' => now()->addDay()]);
    $selector = Mockery::mock(ShadowArtifactSelector::class);
    $selector->shouldReceive('activeChallenger')->andReturnNull();
    app()->instance(ShadowArtifactSelector::class, $selector);
    $kernel = app(Kernel::class);
    $historicalCalls = 0;
    Artisan::shouldReceive('call')->with('nfl:backfill-historical-predictions', Mockery::type('array'))
        ->once()->andReturnUsing(function ($command, $arguments) use ($kernel, &$historicalCalls) {
            $historicalCalls++;

            return $kernel->call($command, $arguments); // Real refusal/success, no output-only mock.
        });
    Artisan::shouldReceive('output')->andReturnUsing(fn () => $kernel->output());
    Artisan::shouldReceive('call')->with('nfl:export-training-data', Mockery::type('array'))
        ->once()->andReturnUsing(function ($command, $arguments) {
            File::put($arguments['--path'], "target_home_win\n1\n");

            return 0; // Transport preparation only; no numeric training claim.
        });
    try {
        $receipt = app(WeeklyChallengerTrainingService::class)->run('nfl', true, false, true, $worker->id);
        expect($receipt['status'])->toBe('prepared')->and($historicalCalls)->toBe(1);
    } finally {
        File::deleteDirectory($root);
    }
});
