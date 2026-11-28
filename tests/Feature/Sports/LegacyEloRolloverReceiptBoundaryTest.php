<?php

use App\Exceptions\EloAdmissionRefused;
use App\Models\NFL\Team;
use App\Models\SportEloLegacyRollover;
use App\Services\Sports\Elo\EloAdmissionMode;
use App\Services\Sports\Elo\EloLegacySeasonRollover;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['elo_integrity.enabled' => false]);
    Http::preventStrayRequests();
});

it('refuses an unrepresentable rollover factor before any team write', function (): void {
    Team::factory()->create(['elo_rating' => 1800]);
    $before = DB::table('nfl_teams')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    $original = Model::getEventDispatcher();
    $owned = clone $original;
    Model::setEventDispatcher($owned);
    $hits = 0;
    $owned->listen('eloquent.updating: '.Team::class, function () use (&$hits): void {
        $hits++;
    });
    $refusal = null;
    try {
        app(EloLegacySeasonRollover::class)->execute('nfl', 2026, 1500, 0.333333333333);
    } catch (EloAdmissionRefused $exception) {
        $refusal = $exception->context();
    } finally {
        Model::setEventDispatcher($original);
    }
    expect($refusal)->not->toBeNull();
    expect($hits)->toBe(0);
    expect(DB::table('nfl_teams')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all())->toBe($before);
    expect(SportEloLegacyRollover::count())->toBe(0);
});

it('records a seven-place factor and reuses the same receipt without a second regression', function (): void {
    $team = Team::factory()->create(['elo_rating' => 1800]);
    $service = app(EloLegacySeasonRollover::class);
    $first = $service->execute('nfl', 2026, 1500, 0.3333333);
    $row = DB::table('sport_elo_legacy_rollovers')->sole();
    expect($first['changed'])->toBe(1);
    expect($team->fresh()->elo_rating)->toEqual(1700);
    expect((string) $row->regression_factor)->toBe('0.3333333');
    $before = ['team' => $team->fresh()->getRawOriginal(), 'receipt' => (array) $row,
        'history' => DB::table('nfl_elo_ratings')->orderBy('id')->get()->map(fn ($item) => (array) $item)->all()];
    $second = $service->execute('nfl', 2026, 1500, 0.3333333);
    expect($second['reused'])->toBe(1);
    expect(['team' => $team->fresh()->getRawOriginal(), 'receipt' => (array) DB::table('sport_elo_legacy_rollovers')->sole(),
        'history' => DB::table('nfl_elo_ratings')->orderBy('id')->get()->map(fn ($item) => (array) $item)->all()])->toBe($before);
});

it('reads declared UTC receipt microseconds independently of the application timezone', function (): void {
    Team::factory()->create(['elo_rating' => 1800]);
    app(EloLegacySeasonRollover::class)->execute('nfl', 2026, 1500, 0.3);
    $id = SportEloLegacyRollover::sole()->id;
    DB::table('sport_elo_legacy_rollovers')->where('id', $id)->update(['recorded_at' => '2026-11-01 06:30:00.123456']);
    $oldConfig = config('app.timezone');
    $oldPhp = date_default_timezone_get();
    try {
        config(['app.timezone' => 'America/Chicago']);
        date_default_timezone_set('America/Chicago');
        $receipt = SportEloLegacyRollover::findOrFail($id);
        expect($receipt->recorded_at->format('Y-m-d H:i:s.uP'))->toBe('2026-11-01 06:30:00.123456+00:00');
        expect($receipt->toArray()['recorded_at'])->toBe('2026-11-01T06:30:00.123456Z');
    } finally {
        config(['app.timezone' => $oldConfig]);
        date_default_timezone_set($oldPhp);
    }
});

it('enforces rollover identity uniqueness while leaving the original receipt unchanged', function (): void {
    Team::factory()->create(['elo_rating' => 1800]);
    app(EloLegacySeasonRollover::class)->execute('nfl', 2026, 1500, 0.3);
    $row = (array) DB::table('sport_elo_legacy_rollovers')->sole();
    $duplicate = $row;
    unset($duplicate['id']);
    expect(fn () => DB::transaction(fn () => DB::table('sport_elo_legacy_rollovers')->insert($duplicate)))->toThrow(QueryException::class);
    expect((array) DB::table('sport_elo_legacy_rollovers')->sole())->toBe($row);
});

it('does not confer managed admission through a legacy receipt', function (): void {
    Team::factory()->create(['elo_rating' => 1800]);
    app(EloLegacySeasonRollover::class)->execute('nfl', 2026, 1500, 0.3);
    expect(DB::transaction(fn () => app(EloAdmissionMode::class)->managed('nfl', DB::connection())))->toBeFalse();
    expect(DB::table('sport_elo_season_initializations')->count())->toBe(0);
    $receipt = SportEloLegacyRollover::sole();
    $before = $receipt->getRawOriginal();
    expect(fn () => $receipt->update(['rating_after' => 1]))->toThrow(LogicException::class);
    expect(fn () => $receipt->delete())->toThrow(LogicException::class);
    expect($receipt->fresh()->getRawOriginal())->toBe($before);
});

it('refuses migration down without deleting retained legacy receipts', function (): void {
    Team::factory()->create(['elo_rating' => 1800]);
    app(EloLegacySeasonRollover::class)->execute('nfl', 2026, 1500, 0.3);
    $before = (array) DB::table('sport_elo_legacy_rollovers')->sole();
    $migration = require database_path('migrations/2026_11_28_230000_create_sport_elo_legacy_rollovers.php');
    expect(fn () => $migration->down())->toThrow(RuntimeException::class);
    expect((array) DB::table('sport_elo_legacy_rollovers')->sole())->toBe($before);
});
