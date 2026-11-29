<?php

use App\Actions\WNBA\CalculateElo;
use App\Exceptions\EloAdmissionRefused;
use App\Models\SportEloApplication;
use App\Models\SportEloEntityHead;
use App\Models\SportEloWriterGate;
use App\Models\WNBA\EloRating;
use App\Models\WNBA\Game;
use App\Models\WNBA\Team;
use App\Services\Sports\Elo\EloBaselineAdmission;
use App\Services\Sports\Elo\EloInputAdmission;
use App\Services\Sports\Elo\EloSeasonRollover;
use App\Services\Sports\Elo\EloSportRegistry;
use App\Services\Sports\Elo\EloWriteTargetIdentity;
use App\Services\WNBA\HistoricalEloReplay;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\StandaloneEloTestCase;
use Tests\Support\EloClockFixture;

uses(StandaloneEloTestCase::class);

beforeEach(function (): void {
    $this->assertContains(DB::connection()->getDriverName(), ['sqlite', 'mysql']);
    EloClockFixture::prepare();
    Http::preventStrayRequests();
    $this->travelTo(now()->setDate(2026, 11, 29)->startOfDay());
});

afterEach(function (): void {
    $this->travelBack();
});

function wnbaManagedFixture(): array
{
    config(['elo_integrity.enabled' => true]);
    $home = Team::factory()->create(['elo_rating' => 1500]);
    $away = Team::factory()->create(['elo_rating' => 1500]);
    $definition = app(EloSportRegistry::class)->resolve('wnba', 'team');
    SportEloWriterGate::whereKey('wnba')->update([
        'mode' => 'admitting', 'calculation_version' => $definition['version'],
        'configuration_hash' => $definition['configuration_hash'],
        'drain_reference' => 'synthetic-wnba-managed', 'drain_verified_at' => now()->subMinute(),
    ]);
    $admission = app(EloBaselineAdmission::class);
    $plan = $admission->inspect('wnba', 2026, 'team', [$home->id, $away->id]);
    $admission->apply('wnba', 2026, 'team', [$home->id, $away->id], $plan['fingerprint'], 'synthetic-reviewed-baseline');
    config(['elo_integrity.write_target_fingerprints.wnba' => app(EloWriteTargetIdentity::class)->describe(DB::connection())['fingerprint']]);
    SportEloWriterGate::whereKey('wnba')->update(['mode' => 'active']);
    $game = Game::factory()->create([
        'home_team_id' => $home->id, 'away_team_id' => $away->id,
        'season' => 2026, 'season_type' => '2', 'week' => 1,
        'game_date' => '2026-09-05', 'game_time' => '12:00:00',
        'neutral_site' => false, 'status' => 'STATUS_FINAL', 'home_score' => 80, 'away_score' => 72,
    ]);

    return [$home, $away, $game];
}

function wnbaManagedRows(): array
{
    $rows = [];
    foreach (['wnba_teams', 'wnba_elo_ratings', 'sport_elo_season_initializations', 'sport_elo_applications', 'sport_elo_application_effects', 'sport_elo_entity_heads'] as $table) {
        $rows[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    return $rows;
}

it('publishes a real WNBA adapter with matching arithmetic and idempotent receipts', function (): void {
    [$home, $away, $game] = wnbaManagedFixture();
    $calculator = new CalculateElo;
    $expected = $calculator->previewChanges($game, 1500, 1500);
    $calculator->execute($game);
    expect($home->fresh()->elo_rating)->toBe($expected['home_new_elo'])
        ->and($away->fresh()->elo_rating)->toBe($expected['away_new_elo'])
        ->and(EloRating::count())->toBe(2)
        ->and(EloRating::where('week', 1)->count())->toBe(2)
        ->and(SportEloApplication::where('sport', 'wnba')->count())->toBe(1);
    $before = wnbaManagedRows();
    $calculator->execute($game);
    expect(wnbaManagedRows())->toBe($before);
});

it('publishes the next observed WNBA game from its validated predecessor', function (): void {
    [$home, $away, $game] = wnbaManagedFixture();
    $calculator = new CalculateElo;
    $calculator->execute($game);
    $next = Game::factory()->create([
        'home_team_id' => $home->id, 'away_team_id' => $away->id, 'season' => 2026,
        'season_type' => '2', 'week' => 2, 'game_date' => '2026-09-06', 'game_time' => '12:00:00',
        'neutral_site' => false, 'status' => 'STATUS_FINAL', 'home_score' => 75, 'away_score' => 70,
    ]);
    $expected = $calculator->previewChanges($next, $home->fresh()->elo_rating, $away->fresh()->elo_rating);
    $calculator->execute($next);
    expect($home->fresh()->elo_rating)->toBe($expected['home_new_elo'])
        ->and($away->fresh()->elo_rating)->toBe($expected['away_new_elo'])
        ->and(SportEloApplication::where('sport', 'wnba')->count())->toBe(2)
        ->and(EloRating::where('game_id', $next->id)->count())->toBe(2);
});

it('retains every managed row when the predecessor score changes', function (): void {
    [$home, $away, $game] = wnbaManagedFixture();
    (new CalculateElo)->execute($game);
    Game::whereKey($game->id)->update(['away_score' => 90]);
    $next = Game::factory()->create([
        'home_team_id' => $home->id, 'away_team_id' => $away->id, 'season' => 2026,
        'season_type' => '2', 'week' => 2, 'game_date' => '2026-09-06', 'game_time' => '12:00:00',
        'neutral_site' => false, 'status' => 'STATUS_FINAL', 'home_score' => 75, 'away_score' => 70,
    ]);
    $before = wnbaManagedRows();
    expect(fn () => (new CalculateElo)->execute($next))->toThrow(RuntimeException::class);
    expect(wnbaManagedRows())->toBe($before);
});

it('refuses legacy history replacement while managed authority is present', function (): void {
    [, , $game] = wnbaManagedFixture();
    (new CalculateElo)->execute($game);
    $before = wnbaManagedRows();
    expect(fn () => app(HistoricalEloReplay::class)->replay(2026, 2026))->toThrow(EloAdmissionRefused::class);
    config(['elo_integrity.enabled' => false]);
    expect(fn () => app(HistoricalEloReplay::class)->replay(2026, 2026))->toThrow(EloAdmissionRefused::class);
    expect(wnbaManagedRows())->toBe($before);
});

it('refuses flag-off fallback after reviewed WNBA admission', function (): void {
    [, , $game] = wnbaManagedFixture();
    $before = wnbaManagedRows();
    config(['elo_integrity.enabled' => false]);
    expect(fn () => (new CalculateElo)->execute($game))->toThrow(EloAdmissionRefused::class);
    expect(wnbaManagedRows())->toBe($before);
});

it('captures managed pregame inputs without changing Elo authority', function (): void {
    [$home, $away, $game] = wnbaManagedFixture();
    (new CalculateElo)->execute($game);
    $future = Game::factory()->create([
        'home_team_id' => $home->id, 'away_team_id' => $away->id, 'season' => 2026,
        'season_type' => '2', 'week' => 2, 'game_date' => '2026-12-05', 'game_time' => '12:00:00',
        'neutral_site' => false, 'status' => 'STATUS_SCHEDULED', 'home_score' => null, 'away_score' => null,
    ]);
    $before = wnbaManagedRows();
    $captured = app(EloInputAdmission::class)->teams('wnba', $future);
    expect($captured)->toBeArray()
        ->and((float) $captured['values'][$home->id])->toBe((float) $home->fresh()->elo_rating)
        ->and((float) $captured['values'][$away->id])->toBe((float) $away->fresh()->elo_rating)
        ->and(wnbaManagedRows())->toBe($before);
});

it('records a WNBA season transition exactly once', function (): void {
    [, , $game] = wnbaManagedFixture();
    (new CalculateElo)->execute($game);
    $rollover = app(EloSeasonRollover::class);
    $rollover->execute('wnba', 2027, ['team' => '0.3']);
    expect(SportEloEntityHead::where('sport', 'wnba')->where('season', 2027)->count())->toBe(2);
    $before = wnbaManagedRows();
    $rollover->execute('wnba', 2027, ['team' => '0.3']);
    expect(wnbaManagedRows())->toBe($before);
});
