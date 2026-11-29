<?php

use App\Exceptions\EloAdmissionRefused;
use App\Services\Sports\Elo\EloAdmissionMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

function legacyEmptyHistoryRows(): array
{
    $connection = DB::connection();
    $names = array_column($connection->getSchemaBuilder()->getTables(), 'name');
    $names = array_values(array_filter($names, static fn (string $name): bool => str_starts_with($name, 'sport_elo_')
        || preg_match('/\A(?:nba|wnba)_(?:teams|games|elo_.*)\z/', $name) === 1));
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

function legacyEmptyHistoryTrace(array $state): void
{
    $path = getenv('REVIEW_LEGACY_EMPTY_HISTORY_TRACE');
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

it('admits only the earliest eligible participant final when legacy rating history is initially empty', function (string $sport, bool $targetLater): void {
    expect(DB::connection()->getDriverName())->toBe('sqlite')->and(DB::connection()->getDatabaseName())->toBe(':memory:');
    config(['elo_integrity.enabled' => false]);
    Http::preventStrayRequests();
    Mail::fake();
    Notification::fake();
    Queue::fake();
    $this->travelTo(now()->setDate(2026, 11, 29)->startOfDay());
    $teamClass = 'App\\Models\\'.strtoupper($sport).'\\Team';
    $gameClass = 'App\\Models\\'.strtoupper($sport).'\\Game';
    $historyClass = 'App\\Models\\'.strtoupper($sport).'\\EloRating';
    $actionClass = 'App\\Actions\\'.strtoupper($sport).'\\CalculateElo';
    $gate = DB::table('sport_elo_writer_gates')->where('sport', $sport)->first();
    expect($gate)->not->toBeNull()->and($gate->mode)->toBe('disabled')->and((int) $gate->generation)->toBe(0)
        ->and($gate->calculation_version)->toBeNull()->and($gate->configuration_hash)->toBeNull()
        ->and(DB::table('sport_elo_season_initializations')->where('sport', $sport)->count())->toBe(0)
        ->and(app(EloAdmissionMode::class)->managed($sport, DB::connection()))->toBeFalse();
    $participant = $teamClass::factory()->create(['elo_rating' => 1500]);
    $earlierOpponent = $teamClass::factory()->create(['elo_rating' => 1500]);
    $laterOpponent = $teamClass::factory()->create(['elo_rating' => 1500]);
    $game = static fn ($opponent, string $date, int $week) => $gameClass::factory()->create([
        'home_team_id' => $participant->id, 'away_team_id' => $opponent->id,
        'season' => 2026, 'season_type' => '2', 'week' => $week, 'game_date' => $date,
        'game_time' => '12:00:00', 'neutral_site' => false, 'status' => 'STATUS_FINAL', 'home_score' => 0, 'away_score' => 3,
    ]);
    $earlier = $game($earlierOpponent, '2026-09-05', 1);
    $later = $game($laterOpponent, '2026-09-06', 2);
    expect($historyClass::count())->toBe(0)->and($earlier->home_score)->toBe(0)->and($later->home_score)->toBe(0);
    $before = legacyEmptyHistoryRows();
    $caught = null;
    $result = null;
    try {
        try {
            $result = (new $actionClass)->execute($targetLater ? $later : $earlier);
        } catch (EloAdmissionRefused $exception) {
            $caught = $exception;
        } finally {
            $after = legacyEmptyHistoryRows();
            legacyEmptyHistoryTrace(['sport' => $sport, 'target_later' => $targetLater,
                'earlier_game_id' => $earlier->id, 'later_game_id' => $later->id,
                'before' => $before, 'after' => $after, 'result' => $result,
                'refusal' => $caught === null ? null : ['class' => $caught::class, 'message' => $caught->getMessage()]]);
        }
        if ($targetLater) {
            expect($caught)->toBeInstanceOf(EloAdmissionRefused::class)->and($after)->toBe($before);
        } else {
            expect($caught)->toBeNull()->and($result['skipped'])->toBeFalse()
                ->and($result['home_change'])->toBeLessThan(0)->and($historyClass::where('game_id', $earlier->id)->count())->toBe(2)
                ->and($historyClass::where('game_id', $later->id)->count())->toBe(0)
                ->and((float) $participant->fresh()->elo_rating)->toBeLessThan(1500)
                ->and((float) $earlierOpponent->fresh()->elo_rating)->toBeGreaterThan(1500)
                ->and((float) $laterOpponent->fresh()->elo_rating)->toBe(1500.0);
        }
    } finally {
        $this->travelBack();
    }
})->with([
    'NBA later unrecorded predecessor' => ['nba', true],
    'WNBA later unrecorded predecessor' => ['wnba', true],
    'NBA earliest still admitted' => ['nba', false],
    'WNBA earliest still admitted' => ['wnba', false],
])->group('sqlite-engine-only-contract');
