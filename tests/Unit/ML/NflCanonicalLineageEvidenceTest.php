<?php

use App\Services\NFL\NflCanonicalLineageEvidence;

uses()->group('ml');

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/nfl-lineage-control-'.bin2hex(random_bytes(10));
    mkdir($this->root, 0700);
    mkdir($this->root.'/run', 0700);
    mkdir($this->root.'/dataset', 0700);
    $schema = file_get_contents(__DIR__.'/../../Fixtures/ML/NflCanonicalLineageSchema.json');
    $csv = "snapshot_run_id,game_id,season,feature_z,feature_a,target_home_win,target_home_margin,target_total_points\n"
        ."00000000-0000-4000-8000-000000000001,11,2024,1,2,1,3,41\n"
        ."00000000-0000-4000-8000-000000000002,12,2025,2,3,0,-3,41\n";
    file_put_contents($this->root.'/run/feature_schema.json', $schema);
    file_put_contents($this->root.'/dataset/training-data.csv', $csv);
    $this->manifest = [
        'artifact_id' => '00000000-0000-4000-8000-000000000003',
        'model_run_id' => '00000000-0000-4000-8000-000000000004',
        'execution_format' => 'picksports-nfl-tabular-numeric-v1', 'feature_schema_version' => 'nfl-pregame-ml-v3',
        // Independent reference values: Python json.dumps(sort_keys=True, separators=(",", ":")).
        'feature_schema_hash' => '21e0b746e2a0b06ef549fa2e7e3cad47f856dd3bbbe7a0bbaf3d57c4299475ca',
        'ordered_feature_hash' => '496e110fbbecf84b2627d0ca53eaff71605f3fe21ebe9085d8039219e0826473',
        'dataset_hash' => hash('sha256', $csv),
        'artifacts' => ['feature_schema.json' => ['bytes' => strlen($schema), 'sha256' => hash('sha256', $schema)]],
        'deployment_refit' => ['row_count' => 2, 'seasons' => [2024, 2025], 'rows_by_season' => (object) ['2024' => 1, '2025' => 1]],
    ];
    writeLineageEvidenceControlManifest($this->root, $this->manifest);
});

afterEach(function () {
    foreach (['run/manifest.json', 'run/feature_schema.json', 'dataset/training-data.csv', 'dataset/owned.csv'] as $file) {
        if (is_file($this->root.'/'.$file) || is_link($this->root.'/'.$file)) {
            unlink($this->root.'/'.$file);
        }
    }
    rmdir($this->root.'/run');
    rmdir($this->root.'/dataset');
    rmdir($this->root);
});

function writeLineageEvidenceControlManifest(string $root, array $manifest): void
{
    file_put_contents($root.'/run/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
}

it('binds the independent schema hash and feature order without inventing historical source cutoffs', function () {
    $evidence = (new NflCanonicalLineageEvidence)->inspect($this->root.'/run');
    expect($evidence['row_count'])->toBe(2)
        ->and($evidence['schema_hash'])->toBe($this->manifest['feature_schema_hash'])
        ->and($evidence['ordered_features'])->toBe(['feature_z', 'feature_a'])
        ->and($evidence['seasons'])->toBe([2024, 2025])
        ->and($evidence['rows_by_season'])->toBe([2024 => 1, 2025 => 1])
        ->and($evidence['source_max_id'])->toBeNull()
        ->and($evidence['historical_availability_attested'])->toBeFalse();
});

it('refuses changed schema semantics even when the file descriptor is updated', function () {
    $path = $this->root.'/run/feature_schema.json';
    $schema = json_decode(file_get_contents($path), false, flags: JSON_THROW_ON_ERROR);
    $schema->features->feature_a->nullable = false;
    $bytes = json_encode($schema, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    file_put_contents($path, $bytes);
    $this->manifest['artifacts']['feature_schema.json'] = ['bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
    writeLineageEvidenceControlManifest($this->root, $this->manifest);
    expect(fn () => (new NflCanonicalLineageEvidence)->inspect($this->root.'/run'))->toThrow(RuntimeException::class, 'semantic hash or feature order');
});

it('refuses changed feature order even when semantic map hash and file integrity agree', function () {
    $path = $this->root.'/run/feature_schema.json';
    $schema = json_decode(file_get_contents($path), false, flags: JSON_THROW_ON_ERROR);
    $schema->features = (object) array_reverse(get_object_vars($schema->features), true);
    $bytes = json_encode($schema, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    file_put_contents($path, $bytes);
    $this->manifest['artifacts']['feature_schema.json'] = ['bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
    writeLineageEvidenceControlManifest($this->root, $this->manifest);
    expect(fn () => (new NflCanonicalLineageEvidence)->inspect($this->root.'/run'))->toThrow(RuntimeException::class, 'semantic hash or feature order');
});

it('refuses changed exact CSV bytes', function () {
    file_put_contents($this->root.'/dataset/training-data.csv', "\n", FILE_APPEND);
    expect(fn () => (new NflCanonicalLineageEvidence)->inspect($this->root.'/run'))->toThrow(RuntimeException::class, 'exact CSV bytes');
});

it('refuses duplicate source identities even under an internally consistent new CSV hash', function (string $kind) {
    $path = $this->root.'/dataset/training-data.csv';
    $bytes = file_get_contents($path);
    $bytes = $kind === 'snapshot_uuid'
        ? str_replace('00000000-0000-4000-8000-000000000002', '00000000-0000-4000-8000-000000000001', $bytes)
        : str_replace(',12,2025,', ',11,2025,', $bytes);
    file_put_contents($path, $bytes);
    $this->manifest['dataset_hash'] = hash('sha256', $bytes);
    writeLineageEvidenceControlManifest($this->root, $this->manifest);
    expect(fn () => (new NflCanonicalLineageEvidence)->inspect($this->root.'/run'))->toThrow(RuntimeException::class, 'source identity is invalid or duplicated');
})->with(['snapshot_uuid', 'game']);

it('refuses inconsistent deployment partition counts', function () {
    $this->manifest['deployment_refit']['rows_by_season'] = (object) ['2024' => 2];
    writeLineageEvidenceControlManifest($this->root, $this->manifest);
    expect(fn () => (new NflCanonicalLineageEvidence)->inspect($this->root.'/run'))->toThrow(RuntimeException::class, 'partition counts differ');
});

it('refuses duplicate or missing provenance header names', function () {
    $path = $this->root.'/dataset/training-data.csv';
    $bytes = str_replace('snapshot_run_id,game_id,season,', 'snapshot_run_id,season,season,', file_get_contents($path));
    file_put_contents($path, $bytes);
    $this->manifest['dataset_hash'] = hash('sha256', $bytes);
    writeLineageEvidenceControlManifest($this->root, $this->manifest);
    expect(fn () => (new NflCanonicalLineageEvidence)->inspect($this->root.'/run'))->toThrow(RuntimeException::class, 'header is incomplete or ambiguous');
});

it('refuses linked CSV files rather than following them', function () {
    $path = $this->root.'/dataset/training-data.csv';
    rename($path, $this->root.'/dataset/owned.csv');
    symlink('owned.csv', $path);
    expect(fn () => (new NflCanonicalLineageEvidence)->inspect($this->root.'/run'))->toThrow(RuntimeException::class, 'exact CSV bytes');
});

it('bounds physical CSV records before parsing their columns', function () {
    $path = $this->root.'/dataset/training-data.csv';
    $bytes = file_get_contents($path).str_repeat('x', 65537)."\n";
    file_put_contents($path, $bytes);
    $this->manifest['dataset_hash'] = hash('sha256', $bytes);
    writeLineageEvidenceControlManifest($this->root, $this->manifest);
    expect(fn () => (new NflCanonicalLineageEvidence)->inspect($this->root.'/run'))->toThrow(RuntimeException::class, 'physical-line budget');
});
