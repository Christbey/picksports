<?php

use App\Actions\NBA\CalculateElo as NbaElo;
use App\Actions\NFL\CalculateElo as NflElo;
use App\Actions\WNBA\CalculateElo as WnbaElo;
use App\Exceptions\EloAdmissionRefused;
use App\Models\NBA\Team;
use App\Models\NFL\Game;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);
uses()->group('sqlite-engine-only-contract');
beforeEach(fn () => expect(DB::connection()->getDriverName())->toBe('sqlite'));

function legacyAvailabilityGame(string $sport = 'NBA', string $date = '2026-06-15', ?string $clock = '12:00:00'): Model
{
    config(['elo_integrity.enabled' => false]);
    Http::preventStrayRequests();
    $teamClass = 'App\\Models\\'.$sport.'\\Team';
    $gameClass = 'App\\Models\\'.$sport.'\\Game';
    $teams = $teamClass::factory()->count(2)->create(['elo_rating' => 1500]);

    return $gameClass::factory()->create(['home_team_id' => $teams[0]->id, 'away_team_id' => $teams[1]->id,
        'season' => 2026, 'season_type' => 2, 'week' => 1, 'game_date' => $date, 'game_time' => $clock,
        'status' => 'STATUS_FINAL', 'home_score' => 0, 'away_score' => 3, 'neutral_site' => false]);
}

function legacyAvailabilityState(string $sport): array
{
    $out = [];
    foreach (['teams', 'elo_ratings'] as $suffix) {
        $table = strtolower($sport).'_'.$suffix;
        $out[$table] = DB::table($table)->orderBy('id')->limit(21)->get()->map(fn ($row) => (array) $row)->all();
        if (count($out[$table]) > 20) {
            throw new RuntimeException('Synthetic availability state exceeds its bound.');
        }
    }

    return $out;
}

it('preserves an earliest first write on a genuine schema without managed authority tables', function (): void {
    $game = legacyAvailabilityGame();
    foreach (['sport_elo_application_effects', 'sport_elo_entity_heads', 'sport_elo_applications',
        'sport_elo_season_initializations', 'sport_elo_writer_gates'] as $table) {
        Schema::drop($table);
    }
    expect(Schema::hasTable('sport_elo_writer_gates'))->toBeFalse();
    $result = (new NbaElo)->execute($game);
    expect($result['skipped'])->toBeFalse()->and(DB::table('nba_elo_ratings')->count())->toBe(2)
        ->and((float) Team::findOrFail($game->home_team_id)->elo_rating)->toBeLessThan(1500)
        ->and(Schema::hasTable('sport_elo_writer_gates'))->toBeFalse()
        ->and(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
});

it('refuses a missing installed gate row rather than silently using the untouched-schema anchor', function (): void {
    $game = legacyAvailabilityGame();
    expect(DB::table('sport_elo_writer_gates')->where('sport', 'nba')->delete())->toBe(1);
    $before = legacyAvailabilityState('NBA');
    expect(fn () => (new NbaElo)->execute($game))->toThrow(EloAdmissionRefused::class, 'legacy_source_gate_missing');
    expect(legacyAvailabilityState('NBA'))->toBe($before)->and(DB::table('sport_elo_writer_gates')->where('sport', 'nba')->exists())->toBeFalse()
        ->and(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
});

it('retains durable-mode refusal with the local flag off before legacy source or entity writes', function (): void {
    $game = legacyAvailabilityGame();
    DB::table('sport_elo_writer_gates')->where('sport', 'nba')->update(['mode' => 'admitting']);
    $before = legacyAvailabilityState('NBA');
    expect(fn () => (new NbaElo)->execute($game))->toThrow(EloAdmissionRefused::class, 'durable_elo_admission_disabled');
    expect(legacyAvailabilityState('NBA'))->toBe($before)->and(DB::connection()->transactionLevel())->toBe(0)
        ->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
});

it('refuses an external Game-first transaction without consuming its caller-owned depth', function (string $sport): void {
    $game = legacyAvailabilityGame($sport);
    $before = legacyAvailabilityState($sport);
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $connection->beginTransaction();
    try {
        $game->newQuery()->whereKey($game->id)->lockForUpdate()->firstOrFail();
        $action = $sport === 'NBA' ? new NbaElo : new WnbaElo;
        expect(fn () => $action->execute($game))->toThrow(EloAdmissionRefused::class,
            $sport === 'NBA' ? 'elo_foreign_transaction_requires_standalone_entry' : 'wnba_foreign_transaction_requires_standalone_entry');
        expect(legacyAvailabilityState($sport))->toBe($before)->and($connection->transactionLevel())->toBe(1)
            ->and($pdo->inTransaction())->toBeTrue()->and($connection->getRawPdo())->toBe($pdo);
    } finally {
        $connection->rollBack();
    }
})->with(['NBA', 'WNBA']);

it('refuses genuinely nullable same-day NFL ambiguity without manufacturing a clock or history', function (): void {
    $target = legacyAvailabilityGame('NFL', clock: null);
    Game::factory()->create(['home_team_id' => $target->home_team_id, 'away_team_id' => $target->away_team_id,
        'season' => 2026, 'season_type' => 2, 'game_date' => '2026-06-15', 'game_time' => '12:00:00',
        'status' => 'STATUS_FINAL', 'home_score' => 1, 'away_score' => 0]);
    $before = legacyAvailabilityState('NFL');
    expect(fn () => (new NflElo)->execute($target))->toThrow(EloAdmissionRefused::class, 'legacy_source_clock_requires_review');
    expect(legacyAvailabilityState('NFL'))->toBe($before)->and($target->fresh()->getRawOriginal('game_time'))->toBeNull()
        ->and(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
});

final class LegacyAvailabilityFetchStatement extends PDOStatement
{
    public static int $largest = 0;

    public static int $calls = 0;

    protected function __construct() {}

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        self::$calls++;
        $rows = parent::fetchAll($mode, ...$args);
        foreach ($rows as $row) {
            foreach ((array) $row as $value) {
                if (is_string($value)) {
                    self::$largest = max(self::$largest, strlen($value));
                }
            }
        }

        return $rows;
    }
}

it('refuses an oversized source scalar inside SQL before that body crosses PDO', function (): void {
    $game = legacyAvailabilityGame();
    DB::table('nba_games')->where('id', $game->id)->update(['status' => str_repeat('x', 262144)]);
    $before = legacyAvailabilityState('NBA');
    $pdo = DB::connection()->getPdo();
    $original = $pdo->getAttribute(PDO::ATTR_STATEMENT_CLASS);
    LegacyAvailabilityFetchStatement::$largest = 0;
    LegacyAvailabilityFetchStatement::$calls = 0;
    $caught = null;
    try {
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [LegacyAvailabilityFetchStatement::class, []]);
        try {
            (new NbaElo)->execute($game);
        } catch (EloAdmissionRefused $error) {
            $caught = $error;
        }
        $largest = LegacyAvailabilityFetchStatement::$largest;
    } finally {
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, $original);
    }
    expect($caught)->toBeInstanceOf(EloAdmissionRefused::class)->and($caught->reason)->toBe('legacy_source_scalar_budget_exceeded')
        ->and(LegacyAvailabilityFetchStatement::$calls)->toBeGreaterThan(0)->and($largest)->toBeLessThanOrEqual(256)->and(legacyAvailabilityState('NBA'))->toBe($before)
        ->and(DB::connection()->transactionLevel())->toBe(0)->and($pdo->inTransaction())->toBeFalse();
});

it('refuses an over-cap participant Game inventory before publication without truncating it', function (): void {
    $game = legacyAvailabilityGame();
    for ($offset = 0; $offset < 10000; $offset += 128) {
        $rows = [];
        for ($i = $offset; $i < min(10000, $offset + 128); $i++) {
            $rows[] = ['espn_event_id' => 'legacy-cap-'.$i, 'home_team_id' => $game->home_team_id,
                'away_team_id' => $game->away_team_id, 'season' => 2026, 'season_type' => 2, 'week' => 1,
                'game_date' => '2026-06-16', 'game_time' => '12:00:00', 'status' => 'STATUS_SCHEDULED'];
        }
        DB::table('nba_games')->insert($rows);
    }
    $before = legacyAvailabilityState('NBA');
    expect(fn () => (new NbaElo)->execute($game))->toThrow(EloAdmissionRefused::class, 'legacy_source_game_capacity_requires_review');
    expect(DB::table('nba_games')->count())->toBe(10001)->and(legacyAvailabilityState('NBA'))->toBe($before)
        ->and(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
})->group('sqlite-engine-only-contract');
