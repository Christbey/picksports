<?php

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class)->group('ml', 'schema-migration');

beforeEach(function () {
    $this->originalConnection = DB::getDefaultConnection();
    $configuration = config('database.connections.'.$this->originalConnection);
    $configuration['prefix'] = $configuration['driver'] === 'mysql' ? 'lineage_'.bin2hex(random_bytes(5)).'_' : '';
    $configuration['database'] = $configuration['driver'] === 'sqlite' ? ':memory:' : $configuration['database'];
    config(['database.connections.lineage_migration_proof' => $configuration]);
    DB::purge('lineage_migration_proof');
    DB::setDefaultConnection('lineage_migration_proof');
    Schema::clearResolvedInstance('db.schema');
    $legacy = require database_path('migrations/2026_08_12_210000_create_dataset_export_manifests_table.php');
    $legacy->up();
    $this->manifestFixture = [
        'public_id' => (string) Str::ulid(), 'dataset' => 'synthetic_legacy', 'sport' => 'nfl', 'season' => 2025,
        'format' => 'csv', 'content_type' => 'text/csv', 'disk' => 'local', 'object_key' => 'synthetic.csv',
        'manifest_key' => 'synthetic.json', 'uri' => 'fixture:synthetic.csv', 'sha256' => hash('sha256', 'synthetic bytes'),
        'manifest_sha256' => hash('sha256', 'synthetic manifest'), 'schema_hash' => hash('sha256', 'synthetic schema'),
        'row_count' => 1, 'size_bytes' => 15, 'source_table' => 'synthetic_source', 'source_max_id' => 42,
        'exported_at' => '2026-01-01 00:00:00', 'metadata' => '{"synthetic":true}',
        'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00',
    ];
    DB::table('dataset_export_manifests')->insert($this->manifestFixture);
    $this->expansion = require database_path('migrations/2026_12_03_000500_expand_dataset_manifest_training_lineage.php');
});

afterEach(function () {
    try {
        Schema::connection('lineage_migration_proof')->dropIfExists('dataset_export_manifests');
    } finally {
        DB::setDefaultConnection($this->originalConnection);
        DB::purge('lineage_migration_proof');
        Schema::clearResolvedInstance('db.schema');
    }
});

it('preserves every legacy manifest value and unsigned capacity during expansion and replay', function () {
    $before = (array) DB::table('dataset_export_manifests')->first();
    $columns = collect(Schema::getColumns('dataset_export_manifests'))->keyBy('name');
    $this->expansion->up();
    $this->expansion->up();
    $after = (array) DB::table('dataset_export_manifests')->first();
    expect($after['identity_hash'])->toBeNull();
    unset($after['identity_hash'], $after['exported_at_utc']);
    expect($after)->toBe($before);
    $expanded = collect(Schema::getColumns('dataset_export_manifests'))->keyBy('name');
    foreach (['season', 'source_max_id'] as $name) {
        expect($expanded[$name]['type'])->toBe($columns[$name]['type'])
            ->and($expanded[$name]['nullable'])->toBeTrue()
            ->and($expanded[$name]['default'])->toBeNull();
    }
    expect(collect(Schema::getIndexes('dataset_export_manifests'))->firstWhere('name', 'dataset_exports_partition_content_unique')['columns'])
        ->toBe(['dataset', 'sport', 'season', 'format', 'sha256']);
});

it('stores a multi-season UUID-sourced manifest without inventing a season or numeric cutoff', function () {
    $this->expansion->up();
    $identity = hash('sha256', 'synthetic multiseason identity');
    $values = [...$this->manifestFixture, 'public_id' => (string) Str::ulid(), 'season' => null,
        'source_max_id' => null, 'identity_hash' => $identity,
        'metadata' => '{"seasons":[2024,2025],"source_identity_kind":"snapshot_run_uuid"}'];
    DB::table('dataset_export_manifests')->insert($values);
    $stored = DB::table('dataset_export_manifests')->where('identity_hash', $identity)->first();
    expect($stored->season)->toBeNull()->and($stored->source_max_id)->toBeNull();
    try {
        DB::table('dataset_export_manifests')->insert([...$values, 'public_id' => (string) Str::ulid()]);
        test()->fail('Duplicate explicit dataset identity was accepted.');
    } catch (QueryException $error) {
        expect($error->getMessage())->toContain(DB::getDriverName() === 'mysql' ? 'dataset_exports_identity_unique' : 'identity_hash');
    }
    expect(DB::table('dataset_export_manifests')->count())->toBe(2);
});

it('retains the existing single-season content uniqueness constraint', function () {
    $this->expansion->up();
    expect(fn () => DB::table('dataset_export_manifests')->insert([
        ...$this->manifestFixture, 'public_id' => (string) Str::ulid(),
    ]))->toThrow(QueryException::class);
    expect(DB::table('dataset_export_manifests')->count())->toBe(1);
});

it('refuses unexpected source column defaults before changing any schema or rows', function () {
    Schema::table('dataset_export_manifests', fn (Blueprint $table) => $table->unsignedBigInteger('source_max_id')->default(0)->change());
    $columns = Schema::getColumns('dataset_export_manifests');
    $row = (array) DB::table('dataset_export_manifests')->first();
    expect(fn () => $this->expansion->up())->toThrow(RuntimeException::class, 'unexpected existing column attributes');
    expect(Schema::getColumns('dataset_export_manifests'))->toBe($columns)
        ->and((array) DB::table('dataset_export_manifests')->first())->toBe($row)
        ->and(Schema::hasColumn('dataset_export_manifests', 'identity_hash'))->toBeFalse();
});

it('refuses missing legacy uniqueness before expanding the schema', function () {
    Schema::table('dataset_export_manifests', fn (Blueprint $table) => $table->dropUnique('dataset_exports_partition_content_unique'));
    $columns = Schema::getColumns('dataset_export_manifests');
    expect(fn () => $this->expansion->up())->toThrow(RuntimeException::class, 'unchanged legacy partition identity');
    expect(Schema::getColumns('dataset_export_manifests'))->toBe($columns);
});

it('retains additive lineage state when a binary rollback is requested', function () {
    $this->expansion->up();
    $row = (array) DB::table('dataset_export_manifests')->first();
    expect(fn () => $this->expansion->down())->toThrow(LogicException::class, 'Retain additive');
    expect((array) DB::table('dataset_export_manifests')->first())->toBe($row)
        ->and(Schema::hasColumn('dataset_export_manifests', 'identity_hash'))->toBeTrue();
});

it('safely completes an interrupted additive expansion without renewing legacy values', function () {
    Schema::table('dataset_export_manifests', fn (Blueprint $table) => $table->unsignedSmallInteger('season')->nullable()->change());
    $row = (array) DB::table('dataset_export_manifests')->first();
    $this->expansion->up();
    $after = (array) DB::table('dataset_export_manifests')->first();
    unset($after['identity_hash'], $after['exported_at_utc']);
    expect($after)->toBe($row)
        ->and(collect(Schema::getColumns('dataset_export_manifests'))->firstWhere('name', 'source_max_id')['nullable'])->toBeTrue();
});

it('refuses conflicting explicit identities before any remaining schema changes', function () {
    Schema::table('dataset_export_manifests', function (Blueprint $table) {
        $table->unsignedSmallInteger('season')->nullable()->change();
        $table->char('identity_hash', 64)->nullable();
    });
    foreach ([1, 2] as $ignored) {
        DB::table('dataset_export_manifests')->insert([
            ...$this->manifestFixture, 'public_id' => (string) Str::ulid(),
            'season' => null, 'identity_hash' => hash('sha256', 'synthetic conflict'),
        ]);
    }
    $columns = Schema::getColumns('dataset_export_manifests');
    expect(fn () => $this->expansion->up())->toThrow(RuntimeException::class, 'Duplicate explicit dataset identities');
    expect(Schema::getColumns('dataset_export_manifests'))->toBe($columns)
        ->and(DB::table('dataset_export_manifests')->count())->toBe(3);
});

it('refuses an unexpected existing identity column before expanding legacy columns', function () {
    Schema::table('dataset_export_manifests', fn (Blueprint $table) => $table->char('identity_hash', 64)->nullable()->default('unexpected'));
    $columns = Schema::getColumns('dataset_export_manifests');
    expect(fn () => $this->expansion->up())->toThrow(RuntimeException::class, 'identity column differs');
    expect(Schema::getColumns('dataset_export_manifests'))->toBe($columns);
});
