<?php

use App\Services\Sports\Elo\EloAdmissionMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

function nflNullableClockRows(): array
{
    $connection = DB::connection();
    $names = array_column($connection->getSchemaBuilder()->getTables(), 'name');
    $names = array_values(array_filter($names, static fn (string $name): bool => str_starts_with($name, 'sport_elo_')
        || preg_match('/\Anfl_(?:teams|games|elo_.*)\z/', $name) === 1));
    sort($names);
    if (count($names) > 100) {
        throw new RuntimeException('Legacy predecessor fixture table budget exceeded.');
    }
    $state = [];
    foreach ($names as $name) {
        $rows = $connection->table($name)->useWritePdo()->limit(2001)->get()->map(static fn ($row): array => (array) $row)->all();
        if (count($rows) > 2000) {
            throw new RuntimeException('Legacy predecessor fixture row budget exceeded.');
        }
        usort($rows, static fn (array $a, array $b): int => strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));
        $state[$name] = $rows;
    }

    return $state;
}

function nflNullableClockTrace(array $state): void
{
    $path = getenv('REVIEW_NFL_NULLABLE_CLOCK_TRACE');
    if ($path === false || $path === '') {
        return;
    }
    $line = json_encode($state, JSON_THROW_ON_ERROR)."\n";
    if (! str_starts_with($path, '/private/tmp/') || is_link($path)
        || strlen($line) + (is_file($path) ? filesize($path) : 0) > 4194304
        || file_put_contents($path, $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
        throw new RuntimeException('Legacy predecessor trace refused.');
    }
}

it('preserves an unknown-time first legacy final when no source can precede its calendar day', function (string $sport, bool $withKnownLater): void {
    expect(DB::connection()->getDriverName())->toBe('sqlite')->and(DB::connection()->getDatabaseName())->toBe(':memory:');
    config(['elo_integrity.enabled' => false]);
    Http::preventStrayRequests();
    Mail::fake();
    Notification::fake();
    Queue::fake();
    $teamClass = 'App\\Models\\'.strtoupper($sport).'\\Team';
    $gameClass = 'App\\Models\\'.strtoupper($sport).'\\Game';
    $historyClass = 'App\\Models\\'.strtoupper($sport).'\\EloRating';
    $actionClass = 'App\\Actions\\'.strtoupper($sport).'\\CalculateElo';
    $gate = DB::table('sport_elo_writer_gates')->where('sport', $sport)->first();
    expect($gate)->not->toBeNull()->and($gate->mode)->toBe('disabled')->and((int) $gate->generation)->toBe(0)
        ->and($gate->calculation_version)->toBeNull()->and($gate->configuration_hash)->toBeNull()
        ->and(DB::table('sport_elo_season_initializations')->where('sport', $sport)->count())->toBe(0)
        ->and(app(EloAdmissionMode::class)->managed($sport, DB::connection()))->toBeFalse();
    $home = $teamClass::factory()->create(['elo_rating' => 1500]);
    $away = $teamClass::factory()->create(['elo_rating' => 1500]);
    $target = $gameClass::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
        'season' => 2026, 'season_type' => '2', 'week' => 1, 'game_date' => '2026-09-05',
        'game_time' => null, 'neutral_site' => false, 'status' => 'STATUS_FINAL', 'home_score' => 0, 'away_score' => 3]);
    $later = $laterOpponent = null;
    if ($withKnownLater) {
        $laterOpponent = $teamClass::factory()->create(['elo_rating' => 1500]);
        $later = $gameClass::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $laterOpponent->id,
            'season' => 2026, 'season_type' => '2', 'week' => 2, 'game_date' => '2026-09-06',
            'game_time' => '12:00:00', 'neutral_site' => false, 'status' => 'STATUS_FINAL', 'home_score' => 0, 'away_score' => 3]);
    }
    expect($target->getRawOriginal('game_time'))->toBeNull()->and($historyClass::count())->toBe(0);
    $before = nflNullableClockRows();
    $result = null;
    try {
        $result = (new $actionClass)->execute($target);
    } finally {
        $after = nflNullableClockRows();
        nflNullableClockTrace(['sport' => $sport, 'with_known_later' => $withKnownLater,
            'target_game_id' => $target->id, 'target_raw_time' => $target->fresh()->getRawOriginal('game_time'),
            'later_game_id' => $later?->id, 'before' => $before, 'after' => $after, 'result' => $result]);
    }
    expect($result['skipped'])->toBeFalse()->and($result['home_change'])->toBeLessThan(0)
        ->and($historyClass::where('game_id', $target->id)->count())->toBe(2)
        ->and((float) $home->fresh()->elo_rating)->toBeLessThan(1500)
        ->and((float) $away->fresh()->elo_rating)->toBeGreaterThan(1500)
        ->and($target->fresh()->getRawOriginal('game_time'))->toBeNull();
    if ($later !== null) {
        expect($historyClass::where('game_id', $later->id)->count())->toBe(0)
            ->and((float) $laterOpponent->fresh()->elo_rating)->toBe(1500.0);
    }
})->with([
    'NFL lone first final nullable time' => ['nfl', false],
    'NFL nullable target with known later calendar only' => ['nfl', true],
])->group('sqlite-engine-only-contract');
