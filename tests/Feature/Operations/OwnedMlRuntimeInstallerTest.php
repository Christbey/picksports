<?php

use App\Models\ModelArtifact;
use App\Services\Infrastructure\MlRuntimeProbe;
use App\Services\Infrastructure\OwnedMlRuntimeInstaller;
use App\Services\Infrastructure\OwnedMlRuntimeRelease;
use App\Services\ML\ModelArtifactRegistry;
use App\Services\NFL\NflTabularModelBundle;
use App\Services\NFL\NflTabularModelInferenceService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Console\Output\BufferedOutput;

beforeEach(function (): void {
    $this->runtimeRoot = sys_get_temp_dir().'/owned-runtime-test-'.Str::uuid();
    mkdir($this->runtimeRoot, 0700);
    mkdir($this->runtimeRoot.'/ml/runtime', 0700, true);
    $this->runtimeArchive = 'INERT TRANSPORT FIXTURE; never executed';
    $this->runtimeManifest = ['schema' => 1, 'kind' => 'complete_owned_pbs_runtime_archive_v1',
        'archive' => ['sha256' => hash('sha256', $this->runtimeArchive), 'bytes' => strlen($this->runtimeArchive),
            'expanded_file_bytes' => 1000, 'entries' => 3],
        'receipt_sha256' => hash('sha256', 'INERT RECEIPT'), 'packager_sha256' => str_repeat('a', 64),
        'qualification_result_sha256' => str_repeat('b', 64), 'activation_performed' => false,
        // The producer sorts JSON keys; admission must not depend on object insertion order.
        'target' => ['machine' => 'aarch64', 'implementation' => 'cpython', 'system' => 'Linux', 'version' => '3.12.16']];
    $this->runtimePinPath = $this->runtimeRoot.'/ml/runtime/production-runtime.json';
    file_put_contents($this->runtimePinPath, json_encode($this->runtimeManifest, JSON_THROW_ON_ERROR));
    $this->runtimeRelease = new class($this->runtimeRoot) extends OwnedMlRuntimeRelease
    {
        public function __construct(private readonly string $root) {}

        protected function sourceRoot(): string
        {
            return $this->root;
        }
    };
    app()->instance(OwnedMlRuntimeRelease::class, $this->runtimeRelease);
    config(['ml.runtime.owned.enabled' => true, 'ml.storage.disk' => 'runtime-fixture', 'ml.storage.prefix' => 'ml',
        'filesystems.disks.runtime-fixture' => ['driver' => 'local', 'root' => $this->runtimeRoot.'/objects']]);
    $this->runtimeObject = $this->runtimeRoot.'/objects/ml/runtimes/owned/'.$this->runtimeManifest['archive']['sha256'].'.tar.gz';
    mkdir(dirname($this->runtimeObject), 0700, true);
    file_put_contents($this->runtimeObject, $this->runtimeArchive);
});

afterEach(function (): void {
    File::deleteDirectory($this->runtimeRoot);
});

function runtimeWorkPaths(string $root): array
{
    return array_values(array_filter(glob($root.'/.ml-runtime*'), fn (string $path): bool => basename($path) !== '.ml-runtime-install.lock'));
}

function inertRuntimeInstaller(OwnedMlRuntimeRelease $release): OwnedMlRuntimeInstaller
{
    $probe = new class extends MlRuntimeProbe
    {
        protected function verifyOwnedEnvelope(array $selected, ?Closure $beforeStart = null): void
        {
            expect($selected['manifest']['receipt_sha256'])->toBe(hash('sha256', 'INERT RECEIPT'));
        }
    };

    return new class($release, $probe) extends OwnedMlRuntimeInstaller
    {
        public ?string $downloaded = null;

        protected function extract(array $selected, string $archive): array
        {
            $this->downloaded = file_get_contents($archive);
            expect(fileperms($archive) & 0777)->toBe(0600);
            mkdir($selected['root'].'/python/bin', 0700, true);
            // This is a real subprocess argument/environment fixture, not a scientific interpreter.
            file_put_contents($selected['binary'], str_replace('RECEIPT_PIN', $selected['manifest']['receipt_sha256'], <<<'SH'
#!/bin/sh
[ "$1" = '-I' ] && [ "$2" = '-B' ] || exit 9
seen=0
previous=''
for arg in "$@"; do
  if [ "$previous" = '--owned-prefix-receipt-sha256' ]; then
    [ "$arg" = 'RECEIPT_PIN' ] || exit 7
    seen=1
  fi
  previous="$arg"
done
[ "$seen" = 1 ] || exit 8
printf '%s\n' '{"status":"ready","sports":["mlb","nfl"]}'
SH));
            chmod($selected['binary'], 0700);
            file_put_contents($selected['root'].'/runtime-receipt.json', 'INERT RECEIPT');
            $result = ['status' => 'extracted_hash_verified_not_activated',
                'archive_sha256' => $selected['manifest']['archive']['sha256'],
                'receipt_sha256' => $selected['manifest']['receipt_sha256'],
                'manifest_sha256' => $selected['manifest_sha256'], 'interpreter' => $selected['binary'],
                'activation_performed' => false];
            file_put_contents($selected['root'].'/extraction-result.json', json_encode($result, JSON_THROW_ON_ERROR));

            return $result;
        }
    };
}

test('disabled installer performs no download or interpreter probe', function (): void {
    config(['ml.runtime.owned.enabled' => false]);
    $probe = Mockery::mock(MlRuntimeProbe::class);
    $probe->shouldNotReceive('verify');
    unlink($this->runtimePinPath);
    $result = (new OwnedMlRuntimeInstaller($this->runtimeRelease, $probe))->install();
    expect($result)->toBe(['status' => 'disabled', 'activation_performed' => false])
        ->and(runtimeWorkPaths($this->runtimeRoot))->toBe([]);
});

test('missing reviewed release pin refuses before staging', function (): void {
    unlink($this->runtimePinPath);
    expect(fn () => inertRuntimeInstaller($this->runtimeRelease)->install())->toThrow(RuntimeException::class, 'bounded regular release pin')
        ->and(runtimeWorkPaths($this->runtimeRoot))->toBe([]);
});

test('bounded transport passes the release pin through actual metadata subprocess arguments and reuses an existing prefix', function (): void {
    $flags = [config('nfl_ml.shadow.enabled'), config('nfl_ml.weekly_training.auto_promote'), config('nfl_ml.shadow.auto_select')];
    $installer = inertRuntimeInstaller($this->runtimeRelease);
    expect($installer->install()['status'])->toBe('installed_metadata_admitted_not_activated')
        ->and($installer->downloaded)->toBe($this->runtimeArchive);
    $binary = $this->runtimeRoot.'/.ml-runtime/python/bin/python3.12';
    $original = hash_file('sha256', $binary);
    unlink($this->runtimeObject);
    expect($installer->install()['status'])->toBe('existing_runtime_metadata_admitted_not_activated')
        ->and(hash_file('sha256', $binary))->toBe($original)
        ->and([config('nfl_ml.shadow.enabled'), config('nfl_ml.weekly_training.auto_promote'), config('nfl_ml.shadow.auto_select')])->toBe($flags)
        ->and(glob($this->runtimeRoot.'/.ml-runtime-download-*'))->toBe([]);
});

test('archive hash or length mismatch never reaches extraction', function (bool $longer): void {
    file_put_contents($this->runtimeObject, $longer ? $this->runtimeArchive.'extra' : str_repeat('x', strlen($this->runtimeArchive)));
    $installer = inertRuntimeInstaller($this->runtimeRelease);
    expect(fn () => $installer->install())->toThrow(RuntimeException::class)
        ->and($installer->downloaded)->toBeNull()
        ->and(runtimeWorkPaths($this->runtimeRoot))->toBe([]);
})->with([false, true]);

test('an unrelated existing runtime tree is preserved and never overwritten', function (): void {
    mkdir($this->runtimeRoot.'/.ml-runtime', 0700);
    file_put_contents($this->runtimeRoot.'/.ml-runtime/marker', 'old runtime');
    expect(fn () => inertRuntimeInstaller($this->runtimeRelease)->install())->toThrow(RuntimeException::class)
        ->and(file_get_contents($this->runtimeRoot.'/.ml-runtime/marker'))->toBe('old runtime')
        ->and(glob($this->runtimeRoot.'/.ml-runtime-download-*'))->toBe([]);
});

test('changed external release pin refuses an existing extraction receipt', function (): void {
    $installer = inertRuntimeInstaller($this->runtimeRelease);
    $installer->install();
    $manifest = $this->runtimeManifest;
    $manifest['archive']['sha256'] = str_repeat('c', 64);
    file_put_contents($this->runtimePinPath, json_encode($manifest, JSON_THROW_ON_ERROR));
    expect(fn () => $installer->install())->toThrow(RuntimeException::class, 'does not match the reviewed release pin');
});

test('real extraction subprocess receives no application secret and malformed output cannot grant admission', function (): void {
    $bootstrap = $this->runtimeRoot.'/bootstrap';
    $marker = $this->runtimeRoot.'/child-environment';
    file_put_contents($bootstrap, '#!/bin/sh'."\n".'[ "$1" = "-I" ] && [ "$2" = "-B" ] || exit 9'."\n"
        .'[ -z "${SYNTHETIC_APP_SECRET+x}" ] || exit 8'."\n"
        .'printf clean > '.escapeshellarg($marker)."\n"
        .'printf \'%s\\n\' \'{"scope":"inert subprocess fixture"}\''."\n");
    chmod($bootstrap, 0700);
    config(['ml.runtime.owned.bootstrap_python' => $bootstrap]);
    $probe = Mockery::mock(MlRuntimeProbe::class);
    $probe->shouldNotReceive('verify');
    putenv('SYNTHETIC_APP_SECRET=synthetic-fixture-only');
    try {
        expect(fn () => (new OwnedMlRuntimeInstaller($this->runtimeRelease, $probe))->install())->toThrow(RuntimeException::class, 'does not match its release pin')
            ->and(file_get_contents($marker))->toBe('clean')
            ->and(runtimeWorkPaths($this->runtimeRoot))->toBe([]);
    } finally {
        putenv('SYNTHETIC_APP_SECRET');
    }
});

test('real probe refuses an unverified envelope before executing the selected runtime', function (): void {
    inertRuntimeInstaller($this->runtimeRelease)->install();
    $binary = $this->runtimeRoot.'/.ml-runtime/python/bin/python3.12';
    $marker = $this->runtimeRoot.'/must-not-execute';
    file_put_contents($binary, '#!/bin/sh'."\n".'touch '.escapeshellarg($marker)."\n".'printf \'{"status":"ready","sports":["nfl"]}\''."\n");
    expect(fn () => (new MlRuntimeProbe)->verify($binary, ['nfl']))->toThrow(RuntimeException::class, 'envelope refused before interpreter execution')
        ->and(file_exists($marker))->toBeFalse();
});

test('registered NFL inference refuses an unverified owned interpreter before artifact transport', function (): void {
    inertRuntimeInstaller($this->runtimeRelease)->install();
    $binary = $this->runtimeRoot.'/.ml-runtime/python/bin/python3.12';
    $marker = $this->runtimeRoot.'/inference-must-not-execute';
    file_put_contents($binary, '#!/bin/sh'."\n".'touch '.escapeshellarg($marker)."\n".'exit 0'."\n");
    config(['nfl_ml.process.command' => [$binary, '-m', 'picksports_nfl_ml']]);
    $artifact = new ModelArtifact(['id' => (string) Str::uuid(), 'sport' => 'nfl',
        'model_type' => 'nfl_tabular_bundle', 'training_run_id' => (string) Str::uuid()]);
    $artifact->exists = true;
    $registry = Mockery::mock(ModelArtifactRegistry::class);
    $registry->shouldNotReceive('materializeArtifact');
    $inference = new NflTabularModelInferenceService($registry, app(NflTabularModelBundle::class));
    expect(fn () => $inference->predict($artifact, ['feature_home_elo' => 1530]))
        ->toThrow(RuntimeException::class, 'envelope refused before interpreter execution')
        ->and(file_exists($marker))->toBeFalse();
});

test('a redirected runtime root is refused before receipt or interpreter admission', function (): void {
    inertRuntimeInstaller($this->runtimeRelease)->install();
    rename($this->runtimeRoot.'/.ml-runtime', $this->runtimeRoot.'/redirected');
    symlink($this->runtimeRoot.'/redirected', $this->runtimeRoot.'/.ml-runtime');
    expect(fn () => $this->runtimeRelease->admissionArguments($this->runtimeRoot.'/.ml-runtime/python/bin/python3.12'))
        ->toThrow(RuntimeException::class, 'regular owned image directory');
});

test('registered install command is a disabled no-op without an interpreter or archive', function (): void {
    config(['ml.runtime.owned.enabled' => false]);
    unlink($this->runtimePinPath);
    $output = new BufferedOutput;
    $exit = Artisan::call('ml:install-owned-runtime', [], $output);
    expect($exit)->toBe(0)->and($output->fetch())->toContain('"status":"disabled"')
        ->and(runtimeWorkPaths($this->runtimeRoot))->toBe([]);
});

test('build-only command admits the inert installed prefix and restores runtime selection', function (): void {
    config(['ml.runtime.owned.enabled' => false]);
    $flags = [config('nfl_ml.shadow.enabled'), config('nfl_ml.shadow.auto_select'), config('nfl_ml.weekly_training.auto_promote')];
    app()->instance(OwnedMlRuntimeInstaller::class, inertRuntimeInstaller($this->runtimeRelease));
    $output = new BufferedOutput;
    $exit = Artisan::call('ml:install-owned-runtime', ['--for-build' => true], $output);
    expect($exit)->toBe(0)->and($output->fetch())->toContain('installed_metadata_admitted_not_activated')
        ->and(config('ml.runtime.owned.enabled'))->toBeFalse()
        ->and([config('nfl_ml.shadow.enabled'), config('nfl_ml.shadow.auto_select'), config('nfl_ml.weekly_training.auto_promote')])->toBe($flags);
});

test('build-only command restores selection and masks unexpected failure details', function (): void {
    config(['ml.runtime.owned.enabled' => false]);
    $installer = Mockery::mock(OwnedMlRuntimeInstaller::class);
    $installer->shouldReceive('install')->once()->andReturnUsing(function (): never {
        expect(config('ml.runtime.owned.enabled'))->toBeTrue();
        throw new LogicException('SYNTHETIC_BUILD_PRIVATE_DETAIL');
    });
    app()->instance(OwnedMlRuntimeInstaller::class, $installer);
    $output = new BufferedOutput;
    $exit = Artisan::call('ml:install-owned-runtime', ['--for-build' => true], $output);
    expect($exit)->toBe(1)->and($output->fetch())->not->toContain('SYNTHETIC_BUILD_PRIVATE_DETAIL')
        ->and(config('ml.runtime.owned.enabled'))->toBeFalse();
});

test('build-only command refuses a cached release before calling the installer', function (): void {
    config(['ml.runtime.owned.enabled' => false]);
    $installer = Mockery::mock(OwnedMlRuntimeInstaller::class);
    $installer->shouldNotReceive('install');
    app()->instance(OwnedMlRuntimeInstaller::class, $installer);
    $original = app()->bootstrapPath();
    mkdir($this->runtimeRoot.'/bootstrap/cache', 0700, true);
    file_put_contents($this->runtimeRoot.'/bootstrap/cache/config.php', '<?php return [];');
    app()->useBootstrapPath($this->runtimeRoot.'/bootstrap');
    app()->forgetInstance('config_loaded_from_cache');
    try {
        $output = new BufferedOutput;
        $exit = Artisan::call('ml:install-owned-runtime', ['--for-build' => true], $output);
        expect($exit)->toBe(1)->and($output->fetch())->toContain('requires uncached release configuration')
            ->and(config('ml.runtime.owned.enabled'))->toBeFalse();
    } finally {
        app()->useBootstrapPath($original);
        app()->forgetInstance('config_loaded_from_cache');
    }
});

test('install command masks unexpected storage or process exception detail', function (): void {
    $installer = Mockery::mock(OwnedMlRuntimeInstaller::class);
    $installer->shouldReceive('install')->once()->andThrow(new LogicException('SYNTHETIC_PRIVATE_EXCEPTION_DETAIL'));
    app()->instance(OwnedMlRuntimeInstaller::class, $installer);
    $output = new BufferedOutput;
    $exit = Artisan::call('ml:install-owned-runtime', [], $output);
    $text = $output->fetch();
    expect($exit)->toBe(1)->and($text)->toContain('Owned runtime installation refused')
        ->and($text)->not->toContain('SYNTHETIC_PRIVATE_EXCEPTION_DETAIL');
});

test('nonexpiring installer lock refuses overlapping work before any transfer', function (): void {
    $path = $this->runtimeRoot.'/.ml-runtime-install.lock';
    $lock = fopen($path, 'x+b');
    chmod($path, 0600);
    flock($lock, LOCK_EX);
    try {
        $installer = inertRuntimeInstaller($this->runtimeRelease);
        expect(fn () => $installer->install())->toThrow(RuntimeException::class, 'already running')
            ->and($installer->downloaded)->toBeNull()
            ->and(runtimeWorkPaths($this->runtimeRoot))->toBe([]);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
});
