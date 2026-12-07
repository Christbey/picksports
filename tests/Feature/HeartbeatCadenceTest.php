<?php

use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Models\CommandHeartbeat;
use App\Services\Validation\HeartbeatHealthService;
use App\Services\Validation\NbaScoreboardCadence;
use App\Support\CFB\CfbGameStart;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

function cadenceReceipt(string $command, string $at, string $status = 'success', string $source = 'worker', string $sport = 'nba'): void
{
    CommandHeartbeat::create(['sport' => $sport, 'command' => $command, 'status' => $status, 'source' => $source, 'ran_at' => CarbonImmutable::parse($at, 'America/Chicago')]);
}

function cadenceCheck(string $sport, string $type): array
{
    return collect(app(HeartbeatHealthService::class)->evaluate([$sport]))->firstWhere('check_type', $type);
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-07 14:48:47', 'America/Chicago'));
});

it('requires the daily inline worker and retains normal offwindow live completion without certifying data freshness', function () {
    cadenceReceipt('espn:sync-nba-games-scoreboard --sync --from-date=2026-12-07 --to-date=2026-12-14', '2026-12-07 01:00:43');
    cadenceReceipt('espn:sync-nba-games-scoreboard 20261207', '2026-12-07 02:55:09');
    $daily = cadenceCheck('nba', 'heartbeat_sync');
    $live = cadenceCheck('nba', 'heartbeat_live_scoreboard');
    expect($daily['status'])->toBe('passing')->and($live['status'])->toBe('passing')
        ->and($live['metadata']['age_minutes'])->toBeGreaterThan(600)
        ->and($live['metadata']['scheduled_age_minutes'])->toBe(4)
        ->and($live['metadata']['completion_scope'])->toBe('scoreboard_child_dispatch_only')
        ->and($daily['metadata']['data_freshness_assessed'])->toBeFalse();
});

it('does not substitute manual unregistered current or dispatch receipts for daily inline work', function (string $command, string $source) {
    cadenceReceipt($command, '2026-12-07 14:45:00', source: $source);
    expect(cadenceCheck('nba', 'heartbeat_sync')['status'])->toBe('failing');
})->with([
    ['espn:sync-nba-current', 'worker'],
    ['espn:sync-nba-games-scoreboard 20261207', 'worker'],
    ['espn:sync-nba-games-scoreboard --sync --from-date=2026-12-07 --to-date=2026-12-14', 'manual'],
]);

it('keeps missing prior daily work overdue while allowing only the normal current daily grace', function (string $at, string $day, string $expected) {
    $this->travelTo(CarbonImmutable::parse($at, 'America/Chicago'));
    $to = CarbonImmutable::parse($day)->addDays(7)->toDateString();
    cadenceReceipt("espn:sync-nba-games-scoreboard --sync --from-date={$day} --to-date={$to}", $day.' 01:00:43');
    expect(cadenceCheck('nba', 'heartbeat_sync')['status'])->toBe($expected);
})->with([
    ['2026-12-07 00:30:00', '2026-12-06', 'passing'],
    ['2026-12-07 02:30:00', '2026-12-06', 'passing'],
    ['2026-12-07 08:00:00', '2026-12-06', 'failing'],
    ['2026-12-07 02:30:00', '2026-12-05', 'failing'],
]);

it('assesses the prior live window and the new window grace across three and eighteen Central', function (string $at, string $success, string $expected) {
    $this->travelTo(CarbonImmutable::parse($at, 'America/Chicago'));
    cadenceReceipt('espn:sync-nba-games-scoreboard 20261207', $success);
    expect(cadenceCheck('nba', 'heartbeat_live_scoreboard')['status'])->toBe($expected);
})->with([
    ['2026-12-07 03:00:00', '2026-12-07 02:55:00', 'passing'],
    ['2026-12-07 14:00:00', '2026-12-06 02:55:00', 'failing'],
    ['2026-12-07 18:10:00', '2026-12-07 02:55:00', 'passing'],
    ['2026-12-07 18:31:00', '2026-12-07 02:55:00', 'failing'],
]);

it('preserves newer scoreboard failures even during the legitimate offwindow', function () {
    cadenceReceipt('espn:sync-nba-games-scoreboard 20261207', '2026-12-07 02:55:00');
    cadenceReceipt('espn:sync-nba-games-scoreboard 20261207', '2026-12-07 03:00:00', 'failure', 'schedule');
    expect(cadenceCheck('nba', 'heartbeat_live_scoreboard')['status'])->toBe('failing');
});

it('marks no eligible CFB work inapplicable without inventing a completion or hiding newer failure', function () {
    cadenceReceipt('cfb:sync-player-props --game=1', '2026-12-05 18:16:05', sport: 'cfb');
    $check = cadenceCheck('cfb', 'heartbeat_player_props');
    expect($check['status'])->toBe('passing')->and($check['metadata']['applicable'])->toBeFalse()
        ->and($check['metadata']['data_freshness_assessed'])->toBeFalse();
    cadenceReceipt('cfb:sync-player-props --game=1', '2026-12-07 13:00:00', 'failure', sport: 'cfb');
    expect(cadenceCheck('cfb', 'heartbeat_player_props')['status'])->toBe('failing');
});

it('keeps eligible or unconfirmed CFB work failing with stale or missing completion', function (string $mode) {
    $event = '401874050';
    $attributes = CfbGameStart::attributes('2026-12-07T22:00:00Z', [], 'espn_schedule', $event);
    $home = Team::factory()->create();
    $away = Team::factory()->create();
    $game = Game::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id, ...$attributes, 'espn_event_id' => $event, 'status' => 'STATUS_SCHEDULED', 'odds_api_event_id' => 'synthetic']);
    if ($mode !== 'known') {
        DB::table('cfb_games')->where('id', $game->id)->update(['kickoff_observation' => $mode === 'oversize' ? json_encode(['padding' => str_repeat('x', 1025)], JSON_THROW_ON_ERROR) : null]);
    }
    $check = cadenceCheck('cfb', 'heartbeat_player_props');
    expect($check['status'])->toBe('failing')->and($check['metadata']['applicable'])->toBeTrue();
    if ($mode !== 'known') {
        expect($check['metadata']['unknown_kickoff_games'])->toBe(1);
    }
})->with(['known', 'unknown', 'oversize']);

it('keeps unrelated sport cadence unchanged', function () {
    cadenceReceipt('espn:sync-nfl-current', '2026-12-07 02:55:00', sport: 'nfl');
    expect(cadenceCheck('nfl', 'heartbeat_sync')['status'])->toBe('failing');
});

it('does not treat refused workload inventory or future-day inline scope as healthy', function () {
    $home = Team::factory()->create();
    $away = Team::factory()->create();
    Game::factory()->count(201)->create(['home_team_id' => $home->id, 'away_team_id' => $away->id, 'status' => 'STATUS_SCHEDULED', 'game_date' => '2026-12-07', 'odds_api_event_id' => 'synthetic']);
    expect(cadenceCheck('cfb', 'heartbeat_player_props')['status'])->toBe('failing');
    cadenceReceipt('espn:sync-nba-games-scoreboard --sync --from-date=2026-12-08 --to-date=2026-12-15', '2026-12-07 14:45:00');
    expect(cadenceCheck('nba', 'heartbeat_sync')['status'])->toBe('failing');
});

it('keeps equal-clock newer failures dominant for daily and no-work prop checks', function () {
    $command = 'espn:sync-nba-games-scoreboard --sync --from-date=2026-12-07 --to-date=2026-12-14';
    cadenceReceipt($command, '2026-12-07 01:00:43');
    cadenceReceipt($command, '2026-12-07 01:00:43', 'failure');
    cadenceReceipt('cfb:sync-player-props --game=1', '2026-12-07 10:00:00', sport: 'cfb');
    cadenceReceipt('cfb:sync-player-props --game=1', '2026-12-07 10:00:00', 'failure', sport: 'cfb');
    expect(cadenceCheck('nba', 'heartbeat_sync')['status'])->toBe('failing')
        ->and(cadenceCheck('cfb', 'heartbeat_player_props')['status'])->toBe('failing');
});

it('requires work for a known future Central-day game stored on the next UTC date', function () {
    $event = '401874051';
    $home = Team::factory()->create();
    $away = Team::factory()->create();
    Game::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
        ...CfbGameStart::attributes('2026-12-08T04:00:00Z', [], 'espn_schedule', $event),
        'espn_event_id' => $event, 'status' => 'STATUS_SCHEDULED', 'odds_api_event_id' => 'synthetic']);
    $check = cadenceCheck('cfb', 'heartbeat_player_props');
    expect($check['status'])->toBe('failing')->and($check['metadata']['eligible_games'])->toBe(1);
    cadenceReceipt('cfb:sync-player-props --game=1', '2026-12-07 14:40:00', sport: 'cfb');
    expect(cadenceCheck('cfb', 'heartbeat_player_props')['status'])->toBe('passing');
});

it('uses actual elapsed minutes across spring and repeated fall clocks', function (string $clock, string $success, int $age) {
    $result = app(NbaScoreboardCadence::class)->age(CarbonImmutable::parse($clock), CarbonImmutable::parse($success), false);
    expect($result['scheduled_age_minutes'])->toBe($age);
})->with([
    ['2026-03-08T03:05:00-05:00', '2026-03-08T01:55:00-06:00', 5],
    ['2026-11-01T01:15:00-06:00', '2026-11-01T01:10:00-05:00', 65],
]);

it('retains a newer failure observed during the no-work inspection instead of the earlier passing freshness', function () {
    cadenceReceipt('cfb:sync-player-props --game=1', '2026-12-07 14:40:00', sport: 'cfb');
    $original = DB::connection()->getEventDispatcher();
    $dispatcher = clone $original;
    $interposed = false;
    $dispatcher->listen(QueryExecuted::class, function ($event) use (&$interposed) {
        if (! $interposed && str_contains($event->sql, 'cfb_games')) {
            $interposed = true;
            cadenceReceipt('cfb:sync-player-props --game=1', '2026-12-07 14:40:00', 'failure', sport: 'cfb');
        }
    });
    DB::connection()->setEventDispatcher($dispatcher);
    try {
        expect(cadenceCheck('cfb', 'heartbeat_player_props')['status'])->toBe('failing')->and($interposed)->toBeTrue();
    } finally {
        DB::connection()->setEventDispatcher($original);
    }
});

it('does not let unrelated historical scoreboard variants certify the scheduled live dispatcher', function (string $command) {
    cadenceReceipt($command, '2026-12-07 02:55:00');
    expect(cadenceCheck('nba', 'heartbeat_live_scoreboard')['status'])->toBe('failing');
})->with([
    'espn:sync-nba-games-scoreboard --season=2000',
    'espn:sync-nba-games-scoreboard --from-date=2000-01-01 --to-date=2000-01-08',
    'espn:sync-nba-games-scoreboard 20000101',
]);
