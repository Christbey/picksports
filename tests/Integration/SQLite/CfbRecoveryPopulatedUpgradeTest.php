<?php

use App\Models\CalculationRelease;
use App\Models\CanonicalPrediction;
use App\Models\CFB\EloRating;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Models\SportEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

it('rehearses the additive recovery migration on populated source history and forecasts without changing them', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-02T14:00:00Z'));
    Http::preventStrayRequests();
    Queue::fake();
    $name = '2026_11_30_010000_create_cfb_final_start_recovery_records';
    $path = 'database/migrations/'.$name.'.php';
    $table = 'cfb_final_start_recovery_records';
    $home = Team::factory()->create(['espn_id' => '100', 'elo_rating' => 1510]);
    $away = Team::factory()->create(['espn_id' => '200', 'elo_rating' => 1490]);
    $event = SportEvent::factory()->create(['sport' => 'cfb', 'season' => 2026, 'starts_at' => '2026-09-01 12:00:00', 'status' => 'final']);
    $game = Game::factory()->create(['sport_event_id' => $event->id, 'espn_event_id' => '9001', 'season' => 2026,
        'home_team_id' => $home->id, 'away_team_id' => $away->id, 'status' => 'STATUS_FINAL', 'home_score' => 7, 'away_score' => 3,
        'game_date' => '2026-09-01', 'game_time' => '12:00:00', 'kickoff_observation' => null]);
    EloRating::create(['team_id' => $home->id, 'game_id' => $game->id, 'season' => 2026, 'week' => 1,
        'season_type' => 'regular', 'date' => '2026-09-01', 'elo_rating' => 1510, 'elo_before' => 1500,
        'elo_change' => 10, 'model_version' => 'legacy-upgrade-sentinel', 'active_slot' => 1]);
    CanonicalPrediction::factory()->create(['sport_event_id' => $event->id, 'sport' => 'cfb', 'detail_sport' => 'cfb',
        'detail_id' => $game->id, 'publication_state' => 'published', 'published_at' => now()->subDay(), 'generated_at' => now()->subDay()]);
    CalculationRelease::factory()->create(['sport' => 'cfb', 'status' => 'draft']);
    expect(DB::table($table)->count())->toBe(0)->and(DB::table('migrations')->where('migration', $name)->count())->toBe(1);
    // Emulate this one migration's predecessor, retaining populated older schema and migration rows.
    Schema::drop($table);
    expect(DB::table('migrations')->where('migration', $name)->delete())->toBe(1);
    $tables = ['cfb_teams', 'cfb_games', 'sport_events', 'cfb_elo_ratings', (new CanonicalPrediction)->getTable(), 'calculation_releases'];
    $capture = function () use ($tables): array {
        $result = [];
        foreach ($tables as $existing) {
            $result[$existing] = ['rows' => DB::table($existing)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
                'columns' => Schema::getColumns($existing), 'indexes' => Schema::getIndexes($existing), 'foreign_keys' => Schema::getForeignKeys($existing)];
        }

        return $result;
    };
    $before = $capture();
    $ledgerBefore = DB::table('migrations')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    $this->artisan('migrate', ['--path' => $path, '--force' => true])->assertExitCode(0);
    expect(Schema::hasTable($table))->toBeTrue()->and(DB::table($table)->count())->toBe(0)
        ->and($capture())->toBe($before)
        ->and(DB::table('migrations')->where('migration', '!=', $name)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all())->toBe($ledgerBefore)
        ->and(DB::table('migrations')->where('migration', $name)->count())->toBe(1);
    $row = ['preview_hash' => str_repeat('b', 64), 'record_kind' => 'authorization', 'authorization_id' => null,
        'record_hash' => str_repeat('a', 64), 'payload' => '{}', 'created_at_utc' => '2026-09-02 14:00:00.123456'];
    $id = DB::table($table)->insertGetId($row);
    expect(fn () => DB::table($table)->insert($row))->toThrow(QueryException::class);
    DB::table($table)->insert([...$row, 'record_kind' => 'revocation', 'authorization_id' => $id]);
    expect(fn () => DB::table($table)->insert([...$row, 'preview_hash' => str_repeat('c', 64), 'record_kind' => 'applied', 'authorization_id' => $id + 1000000]))->toThrow(QueryException::class)
        ->and(fn () => DB::table($table)->where('id', $id)->delete())->toThrow(QueryException::class);
    $records = DB::table($table)->orderBy('id')->get()->map(fn ($stored) => (array) $stored)->all();
    expect(count($records))->toBe(2);
    $migration = require base_path($path);
    expect(fn () => $migration->up())->toThrow(RuntimeException::class)
        ->and(fn () => $migration->down())->toThrow(RuntimeException::class)
        ->and(DB::table($table)->orderBy('id')->get()->map(fn ($stored) => (array) $stored)->all())->toBe($records)
        ->and($capture())->toBe($before);
    if (DB::connection()->getDriverName() === 'mysql') {
        $columns = DB::table('information_schema.COLUMNS')->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())
            ->where('TABLE_NAME', $table)->get()->keyBy('COLUMN_NAME');
        foreach (['preview_hash', 'record_hash'] as $field) {
            expect($columns[$field]->DATA_TYPE)->toBe('char')->and((int) $columns[$field]->CHARACTER_MAXIMUM_LENGTH)->toBe(64)
                ->and($columns[$field]->CHARACTER_SET_NAME)->toBe('ascii')->and($columns[$field]->COLLATION_NAME)->toBe('ascii_bin');
        }
        expect($columns['payload']->DATA_TYPE)->toBe('json')
            ->and($columns['created_at_utc']->DATA_TYPE)->toBe('datetime')->and((int) $columns['created_at_utc']->DATETIME_PRECISION)->toBe(6);
    }
    expect(DB::transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
    $this->travelBack();
});
