<?php

use App\Models\DatasetExportManifest;
use App\Models\FeatureSchema;
use App\Models\ModelRun;
use App\Services\ML\MlArtifactStorage;
use App\Services\ML\MlStoredObject;
use App\Services\NFL\NflCanonicalTrainingLineage;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\NflCanonicalTrainingLineageFixture;

uses(NflCanonicalTrainingLineageFixture::class)->group('ml', 'canonical-lineage');

beforeEach(function () {
    $this->setUpCanonicalTrainingLineageFixture();
});

afterEach(function () {
    $this->tearDownCanonicalTrainingLineageFixture();
});

it('previews actual content identities without writing registry records or archive objects', function () {
    $before = $this->artifact->fresh()->getRawOriginal();
    $preview = app(NflCanonicalTrainingLineage::class)->inspect($this->artifact->id);
    expect($preview['status'])->toBe('inspection_only')->and($preview['plan']['rows'])->toBe(2)
        ->and($preview['plan']['seasons'])->toBe([2024, 2025])->and($preview['plan']['source_max_id'])->toBeNull()
        ->and(FeatureSchema::query()->count())->toBe(0)->and(DatasetExportManifest::query()->count())->toBe(0)
        ->and(Storage::disk('lineage-archive')->allFiles())->toBe([])
        ->and($this->artifact->fresh()->getRawOriginal())->toBe($before);
});

it('registers and reuses immutable canonical lineage without promoting or renewing it', function () {
    $service = app(NflCanonicalTrainingLineage::class);
    $preview = $service->inspect($this->artifact->id);
    $before = $this->artifact->fresh()->getRawOriginal();
    $result = $service->apply($this->artifact->id, $preview['plan_sha256']);
    expect($result['status'])->toBe('registered')->and(FeatureSchema::query()->count())->toBe(1)
        ->and(DatasetExportManifest::query()->count())->toBe(1);
    $record = DatasetExportManifest::query()->sole()->getRawOriginal();
    $objects = Storage::disk('lineage-archive')->allFiles();
    $this->travel(5)->minutes();
    $again = $service->apply($this->artifact->id, $preview['plan_sha256']);
    expect($again['status'])->toBe('retained')->and($again['dataset_export_manifest_id'])->toBe($result['dataset_export_manifest_id'])
        ->and(DatasetExportManifest::query()->sole()->getRawOriginal())->toBe($record)
        ->and(Storage::disk('lineage-archive')->allFiles())->toBe($objects)
        ->and($this->artifact->fresh()->getRawOriginal())->toBe($before);
    $this->travelBack();
});

it('refuses a stale inspected source before archiving or changing registry rows', function () {
    $service = app(NflCanonicalTrainingLineage::class);
    $preview = $service->inspect($this->artifact->id);
    $this->artifact->update(['model_version' => 'changed-since-preview']);
    expect(fn () => $service->apply($this->artifact->id, $preview['plan_sha256']))->toThrow(RuntimeException::class);
    expect(FeatureSchema::query()->count())->toBe(0)->and(DatasetExportManifest::query()->count())->toBe(0)
        ->and(Storage::disk('lineage-archive')->allFiles())->toBe([]);
});

it('binds the inspected plan to its nonsecret durable storage route', function () {
    $service = app(NflCanonicalTrainingLineage::class);
    $preview = $service->inspect($this->artifact->id);
    config(['filesystems.disks.lineage-archive.root' => $this->root.'/different-archive']);
    expect(fn () => $service->apply($this->artifact->id, $preview['plan_sha256']))
        ->toThrow(RuntimeException::class, 'inspected source changed');
    expect(FeatureSchema::query()->count())->toBe(0)->and(DatasetExportManifest::query()->count())->toBe(0);
});

it('refuses an outer SQL transaction before preparing transport', function () {
    DB::beginTransaction();
    try {
        expect(fn () => app(NflCanonicalTrainingLineage::class)->inspect($this->artifact->id))
            ->toThrow(RuntimeException::class, 'standalone preparation');
    } finally {
        DB::rollBack();
    }
    expect(FeatureSchema::query()->count())->toBe(0)->and(DatasetExportManifest::query()->count())->toBe(0)
        ->and(Storage::disk('lineage-archive')->allFiles())->toBe([]);
});

it('defaults the operator command to inspection and requires an exact plan for apply', function () {
    $this->artisan('nfl:register-canonical-training-lineage', ['artifact' => $this->artifact->id])->assertSuccessful();
    expect(FeatureSchema::query()->count())->toBe(0)->and(DatasetExportManifest::query()->count())->toBe(0);
    $this->artisan('nfl:register-canonical-training-lineage', ['artifact' => $this->artifact->id, '--apply' => true])->assertFailed();
    expect(Storage::disk('lineage-archive')->allFiles())->toBe([]);
    $plan = app(NflCanonicalTrainingLineage::class)->inspect($this->artifact->id);
    $this->artisan('nfl:register-canonical-training-lineage', ['artifact' => $this->artifact->id,
        '--apply' => true, '--expected-plan-sha256' => $plan['plan_sha256']])->assertSuccessful();
    expect(DatasetExportManifest::query()->count())->toBe(1)->and($this->artifact->fresh()->status)->toBe('promotion_eligible')
        ->and($this->artifact->fresh()->promoted_at)->toBeNull();
});

it('rolls back both registry records when a schema callback changes prepared evidence', function () {
    $service = app(NflCanonicalTrainingLineage::class);
    $plan = $service->inspect($this->artifact->id);
    $dispatcher = FeatureSchema::getEventDispatcher();
    FeatureSchema::setEventDispatcher(clone $dispatcher);
    FeatureSchema::creating(function ($row) {
        $row->schema_hash = str_repeat('a', 64);
    });
    try {
        expect(fn () => $service->apply($this->artifact->id, $plan['plan_sha256']))->toThrow(RuntimeException::class);
    } finally {
        FeatureSchema::setEventDispatcher($dispatcher);
    }
    expect(FeatureSchema::query()->count())->toBe(0)->and(DatasetExportManifest::query()->count())->toBe(0)
        ->and($this->artifact->fresh()->status)->toBe('promotion_eligible');
});

it('refuses a storage policy change at the physical commit boundary', function () {
    $service = app(NflCanonicalTrainingLineage::class);
    $plan = $service->inspect($this->artifact->id);
    $connection = DB::connection();
    $dispatcher = $connection->getEventDispatcher();
    $connection->setEventDispatcher(clone $dispatcher);
    $connection->getEventDispatcher()->listen(TransactionCommitting::class, function ($event) use ($connection) {
        if ($event->connection === $connection && $connection->transactionLevel() === 1) {
            config(['ml.storage.prefix' => 'changed-at-commit']);
        }
    });
    try {
        expect(fn () => $service->apply($this->artifact->id, $plan['plan_sha256']))
            ->toThrow(RuntimeException::class, 'context changed');
    } finally {
        $connection->setEventDispatcher($dispatcher);
        config(['ml.storage.prefix' => 'synthetic-lineage']);
    }
    expect(FeatureSchema::query()->count())->toBe(0)->and(DatasetExportManifest::query()->count())->toBe(0)
        ->and($connection->transactionLevel())->toBe(0)->and($connection->getPdo()->inTransaction())->toBeFalse();
});

it('refuses a conflicting immutable schema without replacing it or archiving a dataset', function () {
    $schema = FeatureSchema::query()->create(['sport' => 'nfl', 'version' => 'nfl-pregame-ml-v3',
        'schema_hash' => str_repeat('a', 64), 'definition' => ['incomplete' => true], 'source' => 'conflict-control']);
    $original = $schema->fresh()->getRawOriginal();
    expect(fn () => app(NflCanonicalTrainingLineage::class)->inspect($this->artifact->id))
        ->toThrow(RuntimeException::class, 'schema lineage is incomplete');
    expect($schema->fresh()->getRawOriginal())->toBe($original)->and(DatasetExportManifest::query()->count())->toBe(0)
        ->and(Storage::disk('lineage-archive')->allFiles())->toBe([]);
});

it('refuses an incomplete same-content legacy manifest without rewriting its history', function () {
    $row = DatasetExportManifest::factory()->create(['sport' => 'nfl', 'sha256' => $this->artifact->dataset_hash]);
    $original = $row->fresh()->getRawOriginal();
    expect(fn () => app(NflCanonicalTrainingLineage::class)->inspect($this->artifact->id))->toThrow(RuntimeException::class);
    expect($row->fresh()->getRawOriginal())->toBe($original)->and(FeatureSchema::query()->count())->toBe(0)
        ->and(Storage::disk('lineage-archive')->allFiles())->toBe([]);
});

it('rejects a mismatched storage acknowledgement before opening registry SQL', function (string $field) {
    $storage = new class($field) extends MlArtifactStorage
    {
        public function __construct(private string $field) {}

        public function storeDataset(ModelRun $trainingRun, string $artifactId, string $sourcePath, ?string $contentType = null, ?int $expectedBytes = null, ?string $expectedSha256 = null): MlStoredObject
        {
            $object = parent::storeDataset($trainingRun, $artifactId, $sourcePath, $contentType, $expectedBytes, $expectedSha256);
            $values = get_object_vars($object);
            $values[$this->field] = match ($this->field) {
                'size' => $object->size + 1,
                'sha256' => str_repeat('a', 64),
                default => 'incorrect-acknowledgement',
            };

            return new MlStoredObject(...$values);
        }
    };
    app()->instance(MlArtifactStorage::class, $storage);
    $service = app(NflCanonicalTrainingLineage::class);
    $plan = $service->inspect($this->artifact->id);
    expect(fn () => $service->apply($this->artifact->id, $plan['plan_sha256']))
        ->toThrow(RuntimeException::class, 'archive acknowledgement differs');
    expect(FeatureSchema::query()->count())->toBe(0)->and(DatasetExportManifest::query()->count())->toBe(0)
        ->and($this->artifact->fresh()->status)->toBe('promotion_eligible');
})->with(['disk', 'objectKey', 'uri', 'sha256', 'size', 'contentType']);

it('stores the new archive clock as UTC across the repeated daylight-saving hour', function () {
    config(['app.timezone' => 'America/Chicago']);
    $this->travelTo(CarbonImmutable::parse('2026-11-01T07:30:00Z'));
    try {
        $service = app(NflCanonicalTrainingLineage::class);
        $plan = $service->inspect($this->artifact->id);
        $service->apply($this->artifact->id, $plan['plan_sha256']);
        $row = DatasetExportManifest::query()->sole();
        expect($row->getRawOriginal('exported_at_utc'))->toBe('2026-11-01 07:30:00.000000')
            ->and($row->exported_at_utc->format('Y-m-d\TH:i:s\Z'))->toBe('2026-11-01T07:30:00Z')
            ->and(data_get($row->metadata, 'archive_receipt.original_exported_at_utc'))->toBeNull();
        expect($service->apply($this->artifact->id, $plan['plan_sha256'])['status'])->toBe('retained');
    } finally {
        $this->travelBack();
    }
});

it('refuses immutable evidence changed by a transport callback before registry SQL', function () {
    $storage = new class($this->root.'/run/manifest.json') extends MlArtifactStorage
    {
        public function __construct(private string $manifest) {}

        public function storeDataset(ModelRun $trainingRun, string $artifactId, string $sourcePath, ?string $contentType = null, ?int $expectedBytes = null, ?string $expectedSha256 = null): MlStoredObject
        {
            $object = parent::storeDataset($trainingRun, $artifactId, $sourcePath, $contentType, $expectedBytes, $expectedSha256);
            file_put_contents($this->manifest, file_get_contents($this->manifest)."\n");

            return $object;
        }
    };
    app()->instance(MlArtifactStorage::class, $storage);
    $service = app(NflCanonicalTrainingLineage::class);
    $plan = $service->inspect($this->artifact->id);
    expect(fn () => $service->apply($this->artifact->id, $plan['plan_sha256']))
        ->toThrow(RuntimeException::class, 'immutable files changed');
    expect(FeatureSchema::query()->count())->toBe(0)->and(DatasetExportManifest::query()->count())->toBe(0);
});
