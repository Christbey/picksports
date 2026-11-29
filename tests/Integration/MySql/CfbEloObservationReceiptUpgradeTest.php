<?php

use App\Models\CFB\Team;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

uses(TestCase::class);

it('adds nullable UTC receipts to populated legacy CFB history without inventing observation evidence', function (): void {
    expect(DB::connection()->getDriverName())->toBe('mysql');
    Http::preventStrayRequests();
    $name = '2026_11_29_020000_add_cfb_elo_observation_receipts';
    $file = database_path('migrations/'.$name.'.php');
    $prior = array_values(array_filter(glob(database_path('migrations/*.php')), fn ($path) => basename($path, '.php') < $name));
    sort($prior);
    expect($prior)->toHaveCount(386);
    $directory = sys_get_temp_dir().'/cfb-utc-386-upgrade-'.bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    try {
        foreach ($prior as $path) {
            if (! copy($path, $directory.'/'.basename($path))) {
                throw new RuntimeException('Synthetic migration copy failed.');
            }
        }
        $this->artisan('migrate:fresh', ['--path' => $directory, '--realpath' => true, '--force' => true])->assertSuccessful();
        expect(DB::table('migrations')->count())->toBe(386);
        $team = Team::factory()->create(['elo_rating' => 1512]);
        $init = DB::table('cfb_elo_season_initializations')->insertGetId([
            'team_id' => $team->id, 'season' => 2025, 'model_version' => 'cfb-elo-2.0.1',
            'prior_rating' => 1520, 'initial_rating' => 1510, 'regression_factor' => 0.5,
            'source_rating_id' => null, 'active_slot' => 1,
            'created_at' => '2025-11-02 01:30:00', 'updated_at' => '2025-11-02 01:30:00',
        ]);
        DB::table('cfb_elo_ratings')->insert([
            'team_id' => $team->id, 'game_id' => null, 'season' => 2025, 'week' => 10, 'season_type' => 'regular',
            'date' => '2025-11-01', 'elo_before' => 1510, 'elo_rating' => 1512, 'elo_change' => 2,
            'model_version' => 'cfb-elo-2.0.1', 'result_fingerprint' => str_repeat('a', 64),
            'season_initialization_id' => $init, 'active_slot' => 1,
            'created_at' => '2025-11-02 01:30:00', 'updated_at' => '2025-11-02 01:30:00',
            'rebuilt_at' => null,
        ]);
        $tables = ['cfb_teams', 'cfb_elo_ratings', 'cfb_elo_season_initializations'];
        $columns = [];
        $before = [];
        foreach ($tables as $table) {
            $columns[$table] = Schema::getColumnListing($table);
            expect(DB::table($table)->count())->toBeLessThanOrEqual(2);
            $before[$table] = DB::table($table)->orderBy('id')->get($columns[$table])->map(fn ($row) => (array) $row)->all();
        }
        $ledger = DB::table('migrations')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $this->artisan('migrate', ['--path' => $file, '--realpath' => true, '--force' => true])->assertSuccessful();
        expect(DB::table('migrations')->count())->toBe(387);
        foreach ($tables as $table) {
            expect(DB::table($table)->count())->toBe(count($before[$table]))
                ->and(DB::table($table)->orderBy('id')->get($columns[$table])->map(fn ($row) => (array) $row)->all())->toBe($before[$table]);
        }
        foreach (['cfb_elo_ratings', 'cfb_elo_season_initializations'] as $table) {
            expect(DB::table($table)->whereNotNull('recorded_at_utc')->count())->toBe(0)
                ->and(DB::table($table)->whereNotNull('receipt_hash')->count())->toBe(0);
            $metadata = DB::table('information_schema.COLUMNS')->whereRaw('TABLE_SCHEMA = DATABASE()')->where('TABLE_NAME', $table)
                ->whereIn('COLUMN_NAME', ['recorded_at_utc', 'receipt_hash'])->orderBy('COLUMN_NAME')
                ->get(['COLUMN_NAME', 'DATA_TYPE', 'DATETIME_PRECISION', 'IS_NULLABLE', 'COLUMN_DEFAULT', 'CHARACTER_MAXIMUM_LENGTH'])->keyBy('COLUMN_NAME');
            expect($metadata)->toHaveCount(2)
                ->and($metadata['recorded_at_utc']->DATA_TYPE)->toBe('datetime')
                ->and((int) $metadata['recorded_at_utc']->DATETIME_PRECISION)->toBe(6)
                ->and($metadata['recorded_at_utc']->IS_NULLABLE)->toBe('YES')
                ->and($metadata['recorded_at_utc']->COLUMN_DEFAULT)->toBeNull()
                ->and($metadata['receipt_hash']->DATA_TYPE)->toBe('char')
                ->and((int) $metadata['receipt_hash']->CHARACTER_MAXIMUM_LENGTH)->toBe(64)
                ->and($metadata['receipt_hash']->IS_NULLABLE)->toBe('YES')
                ->and($metadata['receipt_hash']->COLUMN_DEFAULT)->toBeNull();
        }
        $index = DB::table('information_schema.STATISTICS')->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'cfb_elo_ratings')->where('INDEX_NAME', 'cfb_elo_recorded_utc_lookup')
            ->orderBy('SEQ_IN_INDEX')->pluck('COLUMN_NAME')->all();
        expect($index)->toBe(['team_id', 'season', 'active_slot', 'recorded_at_utc']);
        expect(DB::table('migrations')->whereIn('id', array_column($ledger, 'id'))->orderBy('id')->get()->map(fn ($row) => (array) $row)->all())->toBe($ledger);
        $schema = array_map(fn ($table) => Schema::getColumnListing($table), $tables);
        $rows = array_map(fn ($table) => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(), $tables);
        $postLedger = DB::table('migrations')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $indexMetadata = fn () => DB::table('information_schema.STATISTICS')->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->whereIn('TABLE_NAME', $tables)->orderBy('TABLE_NAME')->orderBy('INDEX_NAME')->orderBy('SEQ_IN_INDEX')
            ->get(['TABLE_NAME', 'INDEX_NAME', 'NON_UNIQUE', 'SEQ_IN_INDEX', 'COLUMN_NAME', 'SUB_PART', 'INDEX_TYPE'])->map(fn ($row) => (array) $row)->all();
        $postIndexes = $indexMetadata();
        $migration = require $file;
        expect(fn () => $migration->down())->toThrow(RuntimeException::class);
        expect(array_map(fn ($table) => Schema::getColumnListing($table), $tables))->toBe($schema)
            ->and(array_map(fn ($table) => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(), $tables))->toBe($rows)
            ->and($indexMetadata())->toBe($postIndexes)
            ->and(DB::table('migrations')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all())->toBe($postLedger);
        $this->artisan('migrate', ['--path' => $file, '--realpath' => true, '--force' => true])->assertSuccessful();
        expect(array_map(fn ($table) => Schema::getColumnListing($table), $tables))->toBe($schema)
            ->and(array_map(fn ($table) => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(), $tables))->toBe($rows)
            ->and($indexMetadata())->toBe($postIndexes)
            ->and(DB::table('migrations')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all())->toBe($postLedger);
    } finally {
        File::deleteDirectory($directory);
    }
});

// Destructive synthetic per-job upgrade: later fixtures must reinstall rather than reuse cached schema state.
afterEach(function (): void {
    RefreshDatabaseState::$migrated = false;
    RefreshDatabaseState::$inMemoryConnections = [];
    DB::disconnect();
});
