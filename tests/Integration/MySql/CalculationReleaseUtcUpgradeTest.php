<?php

use App\Models\CalculationRelease;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

uses(TestCase::class);

it('upgrades the actual populated 387-migration release schema without assigning historical UTC facts', function (): void {
    expect(DB::connection()->getDriverName())->toBe('mysql');
    $name = '2026_11_29_030000_add_calculation_release_utc_instants';
    $file = database_path('migrations/'.$name.'.php');
    $prior = array_values(array_filter(glob(database_path('migrations/*.php')), fn ($path) => basename($path, '.php') < $name));
    sort($prior);
    expect($prior)->toHaveCount(387);
    $directory = sys_get_temp_dir().'/release-utc-387-upgrade-'.bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    try {
        foreach ($prior as $path) {
            if (! copy($path, $directory.'/'.basename($path))) {
                throw new RuntimeException('Synthetic release migration copy failed.');
            }
        }
        $this->artisan('migrate:fresh', ['--path' => $directory, '--realpath' => true, '--force' => true])->assertSuccessful();
        expect(DB::table('migrations')->count())->toBe(387);
        CalculationRelease::factory()->approved()->create([
            'sport' => 'nfl', 'effective_at' => '2026-11-01 01:30:00', 'approved_at' => '2026-11-01 00:30:00',
        ]);
        CalculationRelease::factory()->approved()->create([
            'sport' => 'nba', 'status' => 'invalidated', 'effective_at' => '2026-10-31 01:00:00',
            'approved_at' => '2026-10-31 00:30:00', 'retired_at' => '2026-11-01 01:30:00',
            'invalidated_at' => '2026-11-01 02:00:00', 'invalidation_reason' => 'Synthetic retained history.',
        ]);
        $columns = Schema::getColumnListing('calculation_releases');
        $rows = fn (array $selected) => DB::table('calculation_releases')->orderBy('id')->get($selected)->map(fn ($row) => (array) $row)->all();
        $before = $rows($columns);
        $ledger = DB::table('migrations')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $this->artisan('migrate', ['--path' => $file, '--realpath' => true, '--force' => true])->assertSuccessful();
        expect(DB::table('migrations')->count())->toBe(388)
            ->and($rows($columns))->toBe($before)
            ->and(DB::table('migrations')->whereIn('id', array_column($ledger, 'id'))->orderBy('id')->get()->map(fn ($row) => (array) $row)->all())->toBe($ledger);
        foreach (['effective_at_utc', 'approved_at_utc', 'retired_at_utc', 'invalidated_at_utc'] as $column) {
            expect(Schema::hasColumn('calculation_releases', $column))->toBeTrue()
                ->and(DB::table('calculation_releases')->whereNotNull($column)->count())->toBe(0);
        }
        $index = DB::table('information_schema.STATISTICS')->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'calculation_releases')->where('INDEX_NAME', 'calculation_releases_utc_selection_idx')
            ->orderBy('SEQ_IN_INDEX')->pluck('COLUMN_NAME')->all();
        expect($index)->toBe(['sport', 'phase', 'status', 'effective_at_utc']);
        $postColumns = Schema::getColumnListing('calculation_releases');
        $postRows = $rows($postColumns);
        $postLedger = DB::table('migrations')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $migration = require $file;
        expect(fn () => $migration->down())->toThrow(LogicException::class, 'retained evidence');
        $this->artisan('migrate', ['--path' => $file, '--realpath' => true, '--force' => true])->assertSuccessful();
        expect(Schema::getColumnListing('calculation_releases'))->toBe($postColumns)
            ->and($rows($postColumns))->toBe($postRows)
            ->and(DB::table('migrations')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all())->toBe($postLedger);
    } finally {
        File::deleteDirectory($directory);
    }
});

afterEach(function (): void {
    RefreshDatabaseState::$migrated = false;
    RefreshDatabaseState::$inMemoryConnections = [];
    DB::disconnect();
});
