<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();
        if (! in_array($driver, ['mysql', 'sqlite'], true)) {
            throw new RuntimeException('Training dataset lineage requires a qualified MySQL or SQLite schema.');
        }
        $columns = collect(Schema::getColumns('dataset_export_manifests'))->keyBy('name');
        foreach (['season' => 'smallint unsigned', 'source_max_id' => 'bigint unsigned'] as $name => $mysqlType) {
            $column = $columns->get($name);
            $expected = $driver === 'mysql' ? $mysqlType : 'integer';
            if (! is_array($column) || strtolower($column['type']) !== $expected
                || $column['default'] !== null || $column['auto_increment']
                || ! in_array($column['comment'] ?? null, [null, ''], true)
                || ($column['generation'] ?? null) !== null) {
                throw new RuntimeException('Dataset lineage expansion refuses unexpected existing column attributes.');
            }
        }
        $indexes = collect(Schema::getIndexes('dataset_export_manifests'))->keyBy('name');
        $legacy = $indexes->get('dataset_exports_partition_content_unique');
        if (! is_array($legacy) || ! $legacy['unique']
            || $legacy['columns'] !== ['dataset', 'sport', 'season', 'format', 'sha256']) {
            throw new RuntimeException('Dataset lineage expansion requires the unchanged legacy partition identity.');
        }
        $utc = $columns->get('exported_at_utc');
        if ($utc !== null && (strtolower($utc['type']) !== ($driver === 'mysql' ? 'datetime(6)' : 'datetime')
            || ! $utc['nullable'] || $utc['default'] !== null || $utc['auto_increment']
            || ! in_array($utc['comment'] ?? null, [null, ''], true) || ($utc['generation'] ?? null) !== null)) {
            throw new RuntimeException('Existing dataset lineage UTC clock differs.');
        }
        $identity = $columns->get('identity_hash');
        $index = $indexes->get('dataset_exports_identity_unique');
        if ($identity !== null && (strtolower($identity['type']) !== ($driver === 'mysql' ? 'char(64)' : 'varchar')
            || ! $identity['nullable'] || $identity['default'] !== null || $identity['auto_increment']
            || ! in_array($identity['comment'] ?? null, [null, ''], true)
            || ($identity['generation'] ?? null) !== null)) {
            throw new RuntimeException('Existing dataset lineage identity column differs.');
        }
        if ($index !== null && ($identity === null || ! $index['unique'] || $index['columns'] !== ['identity_hash'])) {
            throw new RuntimeException('Existing dataset lineage identity index differs.');
        }
        if ($identity !== null && DB::table('dataset_export_manifests')->select('identity_hash')->whereNotNull('identity_hash')
            ->groupBy('identity_hash')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Duplicate explicit dataset identities require an independent review.');
        }

        // @expand-nullability Multi-season exports and UUID-based source cutoffs remain honestly unknown.
        // Preserve unsigned integer capacities, existing rows, and the legacy single-season unique index.
        if (! $columns['season']['nullable']) {
            Schema::table('dataset_export_manifests', fn (Blueprint $table) => $table->unsignedSmallInteger('season')->nullable()->change());
        }
        if (! $columns['source_max_id']['nullable']) {
            Schema::table('dataset_export_manifests', fn (Blueprint $table) => $table->unsignedBigInteger('source_max_id')->nullable()->change());
        }
        if ($utc === null) {
            // Known new archive instants only; legacy export clocks are never backfilled.
            Schema::table('dataset_export_manifests', fn (Blueprint $table) => $table->dateTime('exported_at_utc', 6)->nullable());
        }
        if ($identity === null) {
            Schema::table('dataset_export_manifests', fn (Blueprint $table) => $table->char('identity_hash', 64)->nullable());
        }
        if ($index === null) {
            Schema::table('dataset_export_manifests', fn (Blueprint $table) => $table->unique('identity_hash', 'dataset_exports_identity_unique'));
        }
    }

    public function down(): void
    {
        throw new LogicException('Retain additive multi-season dataset lineage; use compatible code and a reviewed forward repair.');
    }
};
