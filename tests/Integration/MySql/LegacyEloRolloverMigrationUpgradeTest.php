<?php

use App\Models\NFL\EloRating;
use App\Models\NFL\Team;
use App\Models\SportEloLegacyRollover;
use App\Services\Sports\Elo\EloAdmissionMode;
use App\Services\Sports\Elo\EloLegacySeasonRollover;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

it('adds legacy rollover receipts to a populated 384-migration native schema without rewriting existing state', function (): void {
    expect(DB::connection()->getDriverName())->toBe('mysql');
    Http::preventStrayRequests();
    config(['elo_integrity.enabled' => false]);
    $newName = '2026_11_28_230000_create_sport_elo_legacy_rollovers';
    $newFile = database_path('migrations/'.$newName.'.php');
    $priorFiles = array_values(array_filter(glob(database_path('migrations/*.php')), fn ($path) => basename($path, '.php') < $newName));
    sort($priorFiles);
    expect($priorFiles)->toHaveCount(384);
    $directory = sys_get_temp_dir().'/legacy-elo-384-upgrade-'.bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    try {
        foreach ($priorFiles as $file) {
            if (! copy($file, $directory.'/'.basename($file))) {
                throw new RuntimeException('Synthetic prior migration copy failed.');
            }
        }
        $this->artisan('migrate:fresh', ['--path' => $directory, '--realpath' => true, '--force' => true])->assertSuccessful();
        expect(DB::table('migrations')->count())->toBe(384);
        $teams = Team::factory()->count(2)->create(['elo_rating' => 1800]);
        foreach ($teams as $team) {
            EloRating::create(['team_id' => $team->id, 'game_id' => null, 'season' => 2025, 'week' => 18,
                'date' => '2025-12-01', 'elo_rating' => 1800, 'elo_change' => 0]);
        }
        $tables = DB::table('information_schema.TABLES')->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_TYPE', 'BASE TABLE')->orderBy('TABLE_NAME')->pluck('TABLE_NAME')->all();
        expect($tables)->toHaveCount(271);
        $descriptor = function () use ($tables): array {
            $result = [];
            foreach ([
                'TABLES' => [['TABLE_NAME', 'ENGINE', 'ROW_FORMAT', 'TABLE_COLLATION', 'CREATE_OPTIONS'], ['TABLE_NAME']],
                'COLUMNS' => [['TABLE_NAME', 'COLUMN_NAME', 'ORDINAL_POSITION', 'COLUMN_TYPE', 'IS_NULLABLE', 'COLUMN_DEFAULT', 'EXTRA', 'CHARACTER_SET_NAME', 'COLLATION_NAME', 'GENERATION_EXPRESSION'], ['TABLE_NAME', 'ORDINAL_POSITION']],
                'STATISTICS' => [['TABLE_NAME', 'INDEX_NAME', 'NON_UNIQUE', 'SEQ_IN_INDEX', 'COLUMN_NAME', 'COLLATION', 'SUB_PART', 'INDEX_TYPE', 'IS_VISIBLE', 'EXPRESSION'], ['TABLE_NAME', 'INDEX_NAME', 'SEQ_IN_INDEX']],
                'KEY_COLUMN_USAGE' => [['TABLE_NAME', 'CONSTRAINT_NAME', 'COLUMN_NAME', 'ORDINAL_POSITION', 'POSITION_IN_UNIQUE_CONSTRAINT', 'REFERENCED_TABLE_SCHEMA', 'REFERENCED_TABLE_NAME', 'REFERENCED_COLUMN_NAME'], ['TABLE_NAME', 'CONSTRAINT_NAME', 'ORDINAL_POSITION']],
                'REFERENTIAL_CONSTRAINTS' => [['TABLE_NAME', 'CONSTRAINT_NAME', 'UNIQUE_CONSTRAINT_NAME', 'MATCH_OPTION', 'UPDATE_RULE', 'DELETE_RULE', 'REFERENCED_TABLE_NAME'], ['TABLE_NAME', 'CONSTRAINT_NAME']],
            ] as $view => [$fields, $order]) {
                $schema = $view === 'REFERENTIAL_CONSTRAINTS' ? 'CONSTRAINT_SCHEMA' : 'TABLE_SCHEMA';
                $query = DB::table('information_schema.'.$view)->whereRaw($schema.' = DATABASE()')->whereIn('TABLE_NAME', $tables);
                foreach ($order as $field) {
                    $query->orderBy($field);
                }
                $result[$view] = $query->get($fields)->map(fn ($row) => (array) $row)->all();
            }

            return $result;
        };
        $rows = function () use ($tables): array {
            $result = [];
            $total = 0;
            foreach (array_diff($tables, ['migrations']) as $table) {
                $items = DB::table($table)->limit(1025)->get()->map(fn ($row) => (array) $row)->all();
                if (count($items) > 1024 || ($total += count($items)) > 2048) {
                    throw new RuntimeException('Synthetic old-row inventory exceeds explicit bounds.');
                }
                usort($items, fn ($left, $right) => strcmp(json_encode($left, JSON_THROW_ON_ERROR), json_encode($right, JSON_THROW_ON_ERROR)));
                $result[$table] = $items;
            }

            return $result;
        };
        $beforeSchema = $descriptor();
        $beforeRows = $rows();
        $beforeLedger = DB::table('migrations')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $this->artisan('migrate', ['--path' => $newFile, '--realpath' => true, '--force' => true])->assertSuccessful();
        expect(DB::table('migrations')->count())->toBe(385)
            ->and(DB::table('information_schema.TABLES')->whereRaw('TABLE_SCHEMA = DATABASE()')->where('TABLE_TYPE', 'BASE TABLE')->count())->toBe(272)
            ->and($descriptor())->toBe($beforeSchema)->and($rows())->toBe($beforeRows)
            ->and(DB::table('migrations')->whereIn('id', array_column($beforeLedger, 'id'))->orderBy('id')->get()->map(fn ($row) => (array) $row)->all())->toBe($beforeLedger);
        expect(DB::table('sport_elo_legacy_rollovers')->count())->toBe(0);
        $service = app(EloLegacySeasonRollover::class);
        expect($service->execute('nfl', 2026, 1500, 0.3333333)['changed'])->toBe(2);
        expect(Team::where('elo_rating', 1700)->count())->toBe(2)
            ->and(SportEloLegacyRollover::count())->toBe(2);
        $receipt = (array) DB::table('sport_elo_legacy_rollovers')->orderBy('id')->first();
        expect($receipt['regression_factor'])->toBe('0.3333333')
            ->and($receipt['recorded_timezone'])->toBe('UTC');
        $duplicate = $receipt;
        unset($duplicate['id']);
        $error = null;
        try {
            DB::transaction(fn () => DB::table('sport_elo_legacy_rollovers')->insert($duplicate));
        } catch (QueryException $exception) {
            $error = $exception->errorInfo;
        }
        expect($error[0] ?? null)->toBe('23000')->and((int) ($error[1] ?? 0))->toBe(1062)
            ->and((array) DB::table('sport_elo_legacy_rollovers')->where('id', $receipt['id'])->first())->toBe($receipt);
        $receipts = DB::table('sport_elo_legacy_rollovers')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        expect($service->execute('nfl', 2026, 1500, 0.3333333)['reused'])->toBe(2)
            ->and(DB::table('sport_elo_legacy_rollovers')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all())->toBe($receipts)
            ->and(DB::transaction(fn () => app(EloAdmissionMode::class)->managed('nfl', DB::connection())))->toBeFalse()
            ->and(DB::table('sport_elo_season_initializations')->count())->toBe(0);
        $migration = require $newFile;
        expect(fn () => $migration->down())->toThrow(RuntimeException::class)
            ->and(DB::table('migrations')->count())->toBe(385)
            ->and(DB::table('sport_elo_legacy_rollovers')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all())->toBe($receipts);
        expect(fn () => SportEloLegacyRollover::findOrFail($receipt['id'])->update(['rating_after' => 1]))->toThrow(LogicException::class);
    } finally {
        File::deleteDirectory($directory);
    }
});

// This fixture deliberately replaces its guarded per-job schema; later transactional fixtures must reconnect/reinstall.
afterEach(function (): void {
    RefreshDatabaseState::$migrated = false;
    RefreshDatabaseState::$inMemoryConnections = [];
    DB::disconnect();
});
