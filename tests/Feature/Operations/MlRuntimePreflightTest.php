<?php

use App\Services\Infrastructure\MlRuntimePreflight;
use App\Services\Infrastructure\MlRuntimeProbe;
use App\Services\Infrastructure\OwnedMlRuntimeRelease;
use App\Services\Infrastructure\ProductionMlMigrationGuard;
use App\Services\NFL\Predictions\NflPrivateShadowCollector;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

beforeEach(function (): void {
    foreach (['nfl_ml.private_shadow.enabled', 'nfl_ml.shadow.enabled', 'nfl_ml.weekly_training.enabled', 'mlb_ml.shadow.enabled', 'mlb_ml.weekly_training.enabled', 'mlb_ml.period_models.enabled'] as $flag) {
        config([$flag => false]);
    }
});

it('does not start any interpreter when all effective roles are disabled', function (): void {
    $probe = Mockery::mock(MlRuntimeProbe::class);
    $probe->shouldNotReceive('verify');
    (new MlRuntimePreflight($probe))->verify();
    expect(true)->toBeTrue();
});

it('deduplicates enabled sport roles using the same interpreter', function (): void {
    config([
        'nfl_ml.shadow.enabled' => true,
        'nfl_ml.weekly_training.enabled' => true,
        'mlb_ml.period_models.enabled' => true,
        'nfl_ml.process.command' => ['/owned/runtime/bin/python', '-m', 'picksports_nfl_ml'],
        'nfl_ml.weekly_training.python_command' => ['/owned/runtime/bin/python', '-m', 'picksports_nfl_ml'],
        'mlb_ml.process.command' => ['/owned/runtime/bin/python', '-m', 'picksports_mlb_ml'],
    ]);
    $probe = Mockery::mock(MlRuntimeProbe::class);
    $probe->shouldReceive('verify')->once()->with('/owned/runtime/bin/python', ['mlb', 'nfl']);
    (new MlRuntimePreflight($probe))->verify();
});

it('refuses an enabled role with an unsupported module command', function (): void {
    config(['nfl_ml.shadow.enabled' => true, 'nfl_ml.process.command' => ['/owned/python', '-c', 'unreviewed']]);
    $probe = Mockery::mock(MlRuntimeProbe::class);
    $probe->shouldNotReceive('verify');
    expect(fn () => (new MlRuntimePreflight($probe))->verify())->toThrow(RuntimeException::class, 'unsupported command contract');
});

it('blocks a real production migrate command before the migrator can run', function (): void {
    config(['nfl_ml.shadow.enabled' => true, 'nfl_ml.process.command' => ['/missing-qualified-runtime/python', '-m', 'picksports_nfl_ml']]);
    $migrator = Mockery::mock(Migrator::class);
    $migrator->shouldNotReceive('run');
    app()->instance('migrator', $migrator);
    // Laravel intentionally suppresses Symfony event routing while runningUnitTests.
    $kernel = app(Kernel::class);
    $kernel->rerouteSymfonyCommandEvents();
    $artisanProperty = new ReflectionProperty($kernel, 'artisan');
    $console = $artisanProperty->getValue($kernel);
    if ($console !== null) {
        $console->setDispatcher((new ReflectionProperty($kernel, 'symfonyDispatcher'))->getValue($kernel));
    }
    $original = app()->environment();
    app()->instance('env', 'production');
    try {
        expect(fn () => Artisan::call('migrate', ['--force' => true]))->toThrow(RuntimeException::class, 'absolute executable');
    } finally {
        app()->instance('env', $original);
    }
});

it('leaves explicit nonproduction command events outside the production guard', function (): void {
    config(['nfl_ml.shadow.enabled' => true]);
    $preflight = Mockery::mock(MlRuntimePreflight::class);
    $preflight->shouldNotReceive('verify');
    $event = new CommandStarting('migrate', new ArrayInput([]), new NullOutput);
    (new ProductionMlMigrationGuard($preflight))->handle($event);
    expect(app()->environment('testing'))->toBeTrue();
});

it('admits a real bounded subprocess response and passes isolated no-bytecode flags', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'ml-probe-');
    file_put_contents($path, <<<'SH'
#!/bin/sh
[ "$1" = "-I" ] && [ "$2" = "-B" ] || exit 9
[ "$OMP_NUM_THREADS" = "1" ] && [ "$OPENBLAS_NUM_THREADS" = "1" ] && [ "$NUMBA_NUM_THREADS" = "1" ] || exit 8
printf '%s\n' '{"status":"ready","sports":["nfl"]}'
SH);
    chmod($path, 0700);
    try {
        (new MlRuntimeProbe)->verify($path, ['nfl']);
        expect(true)->toBeTrue();
    } finally {
        unlink($path);
    }
});

it('sanitizes real child failures and refuses output overflow', function (string $body): void {
    $path = tempnam(sys_get_temp_dir(), 'ml-probe-');
    file_put_contents($path, '#!/bin/sh'."\n".$body."\n");
    chmod($path, 0700);
    try {
        try {
            (new MlRuntimeProbe)->verify($path, ['nfl']);
            test()->fail('Expected runtime refusal');
        } catch (RuntimeException $error) {
            expect($error->getMessage())->toBe('ML runtime preflight refused; provision and qualify the release-matched runtime before migrations.');
            expect($error->getMessage())->not->toContain('SYNTHETIC_SECRET');
        }
    } finally {
        unlink($path);
    }
})->with(['failure' => 'echo SYNTHETIC_SECRET >&2; exit 3', 'overflow' => '/usr/bin/head -c 40000 /dev/zero']);

it('terminates a real child at the configured hard timeout', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'ml-probe-');
    file_put_contents($path, '#!/bin/sh'."\n".'exec /bin/sleep 3'."\n");
    chmod($path, 0700);
    $probe = new class extends MlRuntimeProbe
    {
        protected function timeoutSeconds(): float
        {
            return 0.05;
        }
    };
    try {
        $started = microtime(true);
        expect(fn () => $probe->verify($path, ['nfl']))->toThrow(RuntimeException::class, 'preflight refused');
        expect(microtime(true) - $started)->toBeLessThan(2.0);
    } finally {
        unlink($path);
    }
});

it('does not require a production Python runtime for explicitly routed remote training', function () {
    config(['nfl_ml.weekly_training.enabled' => true, 'ml.remote.enabled' => true,
        'ml.remote.workers.nfl' => (string) Str::uuid()]);
    $probe = Mockery::mock(MlRuntimeProbe::class);
    $probe->shouldNotReceive('verify');
    (new MlRuntimePreflight($probe))->verify();
});

it('still verifies enabled local inference when weekly training is remote', function () {
    config(['nfl_ml.weekly_training.enabled' => true, 'nfl_ml.shadow.enabled' => true,
        'ml.remote.enabled' => true, 'ml.remote.workers.nfl' => (string) Str::uuid(),
        'nfl_ml.process.command' => ['/owned/python', '-m', 'picksports_nfl_ml']]);
    $probe = Mockery::mock(MlRuntimeProbe::class);
    $probe->shouldReceive('verify')->once()->with('/owned/python', ['nfl']);
    (new MlRuntimePreflight($probe))->verify();
});

it('registers the runtime probe child before start and leaves it terminated on refusal', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'ml-owned-probe-');
    file_put_contents($path, '#!/bin/sh'."\n".'exec /bin/sleep 3'."\n");
    chmod($path, 0700);
    $child = null;
    try {
        expect(function () use ($path, &$child): void {
            (new MlRuntimeProbe)->verify($path, ['nfl'], function ($process) use (&$child): void {
                $child = $process;
                expect($process->isStarted())->toBeFalse();
                throw new RuntimeException('Synthetic ownership refusal before start.');
            });
        })->toThrow(RuntimeException::class, 'preflight refused');
        expect($child)->not->toBeNull()
            ->and($child->isStarted())->toBeFalse()
            ->and($child->isRunning())->toBeFalse();
    } finally {
        unlink($path);
    }
});

it('registers both envelope and scientific preflight children before either owned interpreter starts', function (): void {
    $bootstrap = tempnam(sys_get_temp_dir(), 'ml-envelope-owner-');
    $binary = tempnam(sys_get_temp_dir(), 'ml-science-owner-');
    $receipt = str_repeat('a', 64);
    file_put_contents($bootstrap, str_replace('RECEIPT_PIN', $receipt, <<<'SH'
#!/bin/sh
printf '%s\n' '{"status":"envelope_verified_without_runtime_execution","receipt_sha256":"RECEIPT_PIN"}'
SH));
    file_put_contents($binary, <<<'SH'
#!/bin/sh
printf '%s\n' '{"status":"ready","sports":["nfl"]}'
SH);
    chmod($bootstrap, 0700);
    chmod($binary, 0700);
    config(['ml.runtime.owned.bootstrap_python' => $bootstrap]);
    $release = Mockery::mock(OwnedMlRuntimeRelease::class);
    $release->shouldReceive('admission')->once()->with($binary)->andReturn([
        'selection' => ['source' => base_path(), 'root' => '/inert-test-root', 'manifest' => ['receipt_sha256' => $receipt]],
        'arguments' => [],
    ]);
    app()->instance(OwnedMlRuntimeRelease::class, $release);
    $children = [];
    try {
        (new MlRuntimeProbe)->verify($binary, ['nfl'], function ($process) use (&$children): void {
            expect($process->isStarted())->toBeFalse();
            $children[] = $process;
        });
        expect($children)->toHaveCount(2);
        foreach ($children as $child) {
            expect($child->isStarted())->toBeTrue()->and($child->isRunning())->toBeFalse();
        }
    } finally {
        unlink($bootstrap);
        unlink($binary);
    }
});

it('requires a qualified local runtime for private NFL collection while public shadow and remote training stay disabled', function (): void {
    config(['nfl_ml.private_shadow.enabled' => true, 'nfl_ml.process.command' => ['/owned/python', '-m', 'picksports_nfl_ml']]);
    $probe = Mockery::mock(MlRuntimeProbe::class);
    $probe->shouldReceive('verify')->once()->with('/owned/python', ['nfl']);
    (new MlRuntimePreflight($probe))->verify();
});

it('leaves disabled private collection inert before runtime or database admission', function (): void {
    config(['nfl_ml.private_shadow.enabled' => false]);
    $release = Mockery::mock(OwnedMlRuntimeRelease::class);
    $release->shouldNotReceive('admission');
    app()->instance(OwnedMlRuntimeRelease::class, $release);
    expect(app(NflPrivateShadowCollector::class)->collect(1))->toBe(['status' => 'disabled']);
});

it('keeps the private operating command disabled and rejects unbounded batches', function (): void {
    config(['nfl_ml.private_shadow.enabled' => false]);
    $this->artisan('nfl:collect-private-shadow')->expectsOutputToContain('disabled')->assertSuccessful();
    $this->artisan('nfl:collect-private-shadow', ['--limit' => 4])->assertFailed();
    $this->artisan('nfl:collect-private-shadow', ['--limit' => 0])->assertFailed();
    $this->artisan('nfl:collect-private-shadow', ['--game' => 0])->assertFailed();
});
