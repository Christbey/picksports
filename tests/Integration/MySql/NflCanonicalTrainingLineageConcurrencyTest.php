<?php

use App\Models\DatasetExportManifest;
use App\Models\FeatureSchema;
use App\Models\ModelRun;
use App\Services\ML\MlArtifactStorage;
use App\Services\ML\MlStoredObject;
use App\Services\NFL\NflCanonicalTrainingLineage;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;
use Tests\Support\NflCanonicalTrainingLineageFixture;

uses(StandaloneEloTestCase::class, NflCanonicalTrainingLineageFixture::class)->group('ml', 'canonical-lineage');

beforeEach(function () {
    $this->setUpCanonicalTrainingLineageFixture();
});

afterEach(function () {
    $this->tearDownCanonicalTrainingLineageFixture();
});

it('serializes independently contending native registrations without replacing the winning receipt', function () {
    expect(DB::connection()->getDriverName())->toBe('mysql')
        ->and(function_exists('pcntl_fork'))->toBeTrue()->and(function_exists('posix_kill'))->toBeTrue();
    $barrier = $this->root.'/contending';
    mkdir($barrier, 0700);
    $storage = new class($barrier) extends MlArtifactStorage
    {
        public function __construct(private string $barrier) {}

        public function storeReport(ModelRun $trainingRun, string $artifactId, string $sourcePath, ?string $contentType = null, ?int $expectedBytes = null, ?string $expectedSha256 = null): MlStoredObject
        {
            $object = parent::storeReport($trainingRun, $artifactId, $sourcePath, $contentType, $expectedBytes, $expectedSha256);
            file_put_contents($this->barrier.'/ready-'.getmypid(), 'ready');
            $deadline = microtime(true) + 15;
            while (count(glob($this->barrier.'/ready-*')) < 2) {
                if (microtime(true) >= $deadline) {
                    throw new RuntimeException('Synthetic contender barrier timed out.');
                }
                usleep(10000);
            }

            return $object;
        }
    };
    app()->instance(MlArtifactStorage::class, $storage);
    $service = app(NflCanonicalTrainingLineage::class);
    $plan = $service->inspect($this->artifact->id);
    // Never fork an active PDO socket or a transaction; each process obtains its own connection.
    DB::disconnect();
    $child = pcntl_fork();
    if ($child === -1) {
        throw new RuntimeException('Could not start isolated test contender.');
    }
    if ($child === 0) {
        try {
            DB::reconnect();
            $result = $service->apply($this->artifact->id, $plan['plan_sha256']);
        } catch (Throwable $error) {
            $result = ['status' => 'refused', 'reason' => get_class($error), 'message' => $error->getMessage()];
        }
        file_put_contents($barrier.'/child-result.json', json_encode($result, JSON_THROW_ON_ERROR));
        exit(0);
    }
    try {
        DB::reconnect();
        try {
            $parent = $service->apply($this->artifact->id, $plan['plan_sha256']);
        } catch (RuntimeException $error) {
            $parent = ['status' => 'refused', 'message' => $error->getMessage()];
        }
        $deadline = microtime(true) + 20;
        while (pcntl_waitpid($child, $status, WNOHANG) === 0) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Synthetic contender did not terminate.');
            }
            usleep(10000);
        }
        $child = null;
        expect(pcntl_wifexited($status))->toBeTrue()->and(pcntl_wexitstatus($status))->toBe(0);
        $other = json_decode(file_get_contents($barrier.'/child-result.json'), true, 32, JSON_THROW_ON_ERROR);
        $states = [$parent['status'], $other['status']];
        sort($states);
        expect($states)->toBe(['refused', 'registered'])
            ->and(FeatureSchema::query()->count())->toBe(1)->and(DatasetExportManifest::query()->count())->toBe(1);
        $refused = $parent['status'] === 'refused' ? $parent : $other;
        expect($refused['message'])->toContain('target changed');
        $before = DatasetExportManifest::query()->sole()->getRawOriginal();
        expect($service->apply($this->artifact->id, $plan['plan_sha256'])['status'])->toBe('retained')
            ->and(DatasetExportManifest::query()->sole()->getRawOriginal())->toBe($before);
    } finally {
        if (is_int($child)) {
            posix_kill($child, SIGTERM);
            pcntl_waitpid($child, $status);
        }
        foreach (glob($barrier.'/*') as $file) {
            unlink($file);
        }
        rmdir($barrier);
    }
});
