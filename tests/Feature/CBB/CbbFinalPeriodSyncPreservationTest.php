<?php

// Temporary non-behavioral probe of routine CBB CI selection.

use App\Actions\CBB\UpdateLivePrediction;
use App\Actions\ESPN\CBB\SyncGameDetails;
use App\Actions\ESPN\CBB\SyncGamesFromScoreboard;
use App\Actions\ESPN\CBB\SyncPlayerStats;
use App\Actions\ESPN\CBB\SyncPlays;
use App\Actions\ESPN\CBB\SyncTeamStats;
use App\Models\CBB\Game;
use App\Models\CBB\Prediction;
use App\Models\CBB\Team;
use App\Services\ESPN\CBB\EspnService;
use App\Services\Predictions\LivePredictionStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../../Fixtures/cbb-period-fixture.php';

beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    config(['prediction_lifecycle.canonical_reads.cbb' => false]);
});

function finalPeriodPayload(int|string|null $period, string $status = 'STATUS_FINAL', string $id = '409995001'): array
{
    $state = ['type' => ['name' => $status], 'displayClock' => $status === 'STATUS_FINAL' ? '0:00' : '19:00'];
    if ($period !== 'omitted') {
        $state['period'] = $period;
    }
    $competitors = [['homeAway' => 'home', 'team' => ['id' => '99101'], 'score' => '61'], ['homeAway' => 'away', 'team' => ['id' => '99102'], 'score' => '84']];
    $competition = ['id' => $id, 'date' => '2026-12-01T01:00Z', 'neutralSite' => false, 'competitors' => $competitors, 'status' => $state];

    return ['id' => $id, 'date' => '2026-12-01T01:00Z', 'season' => ['year' => 2027, 'type' => 2], 'status' => $state, 'competitions' => [$competition]];
}

function finalPeriodGame(?int $period = 2, string $status = 'STATUS_FINAL'): Game
{
    $home = Team::factory()->create(['espn_id' => '99101']);
    $away = Team::factory()->create(['espn_id' => '99102']);

    return Game::factory()->create(['espn_event_id' => '409995001', 'home_team_id' => $home->id, 'away_team_id' => $away->id,
        'season' => 2027, 'season_type' => 2, 'game_date' => '2026-12-01', 'game_time' => '01:00:00', 'period' => $period, 'status' => $status,
        'home_score' => 61, 'away_score' => 84, 'game_clock' => '19:00']);
}

function finalPeriodDetails(Game $game, array $payload, ?Closure $onFetch = null): SyncGameDetails
{
    $provider = Mockery::mock(EspnService::class);
    $provider->shouldReceive('getGame')->once()->with($game->espn_event_id)->andReturnUsing(function () use ($payload, $onFetch) {
        $onFetch?->__invoke();

        return ['header' => $payload];
    });
    $players = Mockery::mock(SyncPlayerStats::class);
    $players->shouldReceive('execute')->atMost()->once()->andReturn(0);
    $plays = Mockery::mock(SyncPlays::class);
    $plays->shouldReceive('execute')->atMost()->once()->andReturn(0);
    $teams = Mockery::mock(SyncTeamStats::class);
    $teams->shouldReceive('execute')->atMost()->once()->andReturn(0);
    $teams->shouldReceive('admission')->atMost()->once()->andReturn(['outcome' => 'refused']);

    return new SyncGameDetails($provider, $players, $teams, $plays);
}

function finalPeriodScoreboard(array $payload): int
{
    $provider = Mockery::mock(EspnService::class);
    $provider->shouldReceive('getScoreboard')->once()->with('20261201')->andReturn(['events' => [$payload]]);
    $provider->shouldNotReceive('getGame');

    return (new SyncGamesFromScoreboard($provider))->execute('20261201');
}

it('preserves a known final period through real details omission or NULL while retaining detail-stage refusal', function (int|string|null $incoming) {
    $game = finalPeriodGame();
    expect(fn () => finalPeriodDetails($game, finalPeriodPayload($incoming))->execute($game->espn_event_id))->toThrow(RuntimeException::class, 'detail stage refused');
    expect($game->fresh()->period)->toBe(2)->and($game->fresh()->details_status)->toBe('failed')->and($game->fresh()->details_completed_at)->toBeNull();
    Http::assertNothingSent();
})->with(['absent' => ['omitted'], 'NULL' => [null]]);

it('keeps the existing main-scoreboard final guard for partial DTOs and explicit observations', function (int|string|null $incoming) {
    $game = finalPeriodGame();
    expect(finalPeriodScoreboard(finalPeriodPayload($incoming)))->toBe(1)->and($game->fresh()->period)->toBe(2);
})->with(['absent' => ['omitted'], 'NULL' => [null], 'explicit0' => [0], 'explicit2' => [2], 'explicitOT3' => [3]]);

it('does not reconstruct a missing final period through details or a fresh scoreboard create', function (string $path) {
    if ($path === 'details') {
        $game = finalPeriodGame(null);
        expect(fn () => finalPeriodDetails($game, finalPeriodPayload('omitted'))->execute($game->espn_event_id))->toThrow(RuntimeException::class);
    } elseif ($path === 'existing_scoreboard') {
        $game = finalPeriodGame(null);
        expect(finalPeriodScoreboard(finalPeriodPayload('omitted')))->toBe(1);
    } else {
        Team::factory()->create(['espn_id' => '99101']);
        Team::factory()->create(['espn_id' => '99102']);
        expect(finalPeriodScoreboard(finalPeriodPayload('omitted')))->toBe(1);
        $game = Game::where('espn_event_id', '409995001')->sole();
    }
    expect($game->fresh()->period)->toBeNull();
})->with(['details', 'existing_scoreboard', 'create']);

it('retains the explicit details observation contract including zero and overtime without inferring values', function (int $incoming) {
    $game = finalPeriodGame();
    expect(fn () => finalPeriodDetails($game, finalPeriodPayload($incoming))->execute($game->espn_event_id))->toThrow(RuntimeException::class, 'detail stage refused');
    expect($game->fresh()->period)->toBe($incoming);
})->with([0, 2, 3]);

it('uses the fresh locked final period after provider IO rather than the earlier loaded row', function () {
    $game = finalPeriodGame(2);
    $action = finalPeriodDetails($game, finalPeriodPayload('omitted'), function () use ($game) {
        DB::table('cbb_games')->where('id', $game->id)->update(['period' => 3]);
    });
    expect(fn () => $action->execute($game->espn_event_id))->toThrow(RuntimeException::class, 'detail stage refused')
        ->and($game->fresh()->period)->toBe(3);
});

it('keeps a live missing period unavailable and clears a real previously valid projection', function () {
    $game = finalPeriodGame(1, 'STATUS_IN_PROGRESS');
    Prediction::factory()->create(['game_id' => $game->id, 'predicted_spread' => 4.0, 'predicted_total' => 140.0, 'win_probability' => 0.62]);
    expect(app(UpdateLivePrediction::class)->execute($game))->toBeArray();
    expect(finalPeriodScoreboard(finalPeriodPayload('omitted', 'STATUS_IN_PROGRESS')))->toBe(1);
    $fields = app(LivePredictionStore::class)->fields($game->fresh());
    expect($game->fresh()->period)->toBeNull()->and($fields['live_predicted_spread'])->toBeNull()->and($fields['live_win_probability'])->toBeNull();
});

it('does not preserve a live details period and does not weaken an active official correction missing-source refusal', function () {
    $live = finalPeriodGame(1, 'STATUS_IN_PROGRESS');
    finalPeriodDetails($live, finalPeriodPayload(null, 'STATUS_IN_PROGRESS'))->execute($live->espn_event_id);
    expect($live->fresh()->period)->toBeNull();
    cbbPeriodSeedFixture($this);
    ($this->applyPeriod)();
    $payload = finalPeriodPayload('omitted', 'STATUS_FINAL', '401928625');
    $payload['competitions'][0]['competitors'] = [
        ['homeAway' => 'home', 'team' => ['id' => '2623'], 'score' => '61', 'linescores' => [['displayValue' => '30'], ['displayValue' => '31']]],
        ['homeAway' => 'away', 'team' => ['id' => '2815'], 'score' => '84', 'linescores' => [['displayValue' => '33'], ['displayValue' => '51']]],
    ];
    expect(fn () => finalPeriodDetails($this->game, $payload)->execute('401928625'))->toThrow(RuntimeException::class, 'no-overtime')
        ->and($this->game->fresh()->period)->toBe(2)->and($this->game->fresh()->away_linescores)->toBe([['displayValue' => '35'], ['displayValue' => '49']]);
});

it('preserves the main scoreboard observed final period across a later partial details dataset', function () {
    Team::factory()->create(['espn_id' => '99101']);
    Team::factory()->create(['espn_id' => '99102']);
    expect(finalPeriodScoreboard(finalPeriodPayload(2)))->toBe(1);
    $game = Game::where('espn_event_id', '409995001')->sole();
    expect($game->period)->toBe(2);
    expect(fn () => finalPeriodDetails($game, finalPeriodPayload('omitted'))->execute($game->espn_event_id))->toThrow(RuntimeException::class, 'detail stage refused');
    expect($game->fresh()->period)->toBe(2)->and($game->fresh()->details_status)->toBe('failed');
});
