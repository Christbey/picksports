<?php

use App\Models\CommandHeartbeat;
use App\Models\Healthcheck;
use App\Services\Validation\HeartbeatHealthService;
use Illuminate\Support\Carbon;

use function Pest\Laravel\artisan;

beforeEach(function () {
    Healthcheck::query()->delete();
    CommandHeartbeat::query()->delete();
});

it('records failing heartbeat checks when no command heartbeats exist', function () {
    artisan('healthcheck:run --sport=nba')->assertFailed();

    $syncCheck = Healthcheck::query()
        ->where('sport', 'nba')
        ->where('check_type', 'heartbeat_sync')
        ->latest('id')
        ->first();

    expect($syncCheck)->not->toBeNull()
        ->status->toBe('failing')
        ->message->toContain('No successful sync pipeline heartbeat');
});

it('records passing heartbeat checks when pipelines are fresh', function () {
    Carbon::setTestNow(Carbon::create(2026, 2, 15, 20, 0, 0));

    Healthcheck::query()->create([
        'sport' => 'nba',
        'check_type' => 'heartbeat_sync',
        'status' => 'failing',
        'message' => 'Failure from an earlier healthcheck invocation.',
        'metadata' => [],
        'checked_at' => now(),
    ]);

    CommandHeartbeat::query()->create([
        'sport' => 'nba',
        'command' => 'espn:sync-nba-games-scoreboard --sync --from-date=2026-02-15 --to-date=2026-02-22',
        'status' => 'success',
        'source' => 'worker',
        'ran_at' => now()->subMinutes(20),
    ]);

    CommandHeartbeat::query()->create([
        'sport' => 'nba',
        'command' => 'espn:sync-nba-games-scoreboard 20260215',
        'status' => 'success',
        'source' => 'worker',
        'ran_at' => now()->subMinutes(5),
    ]);

    CommandHeartbeat::query()->create([
        'sport' => 'nba',
        'command' => 'nba:generate-predictions --season=2026',
        'status' => 'success',
        'source' => 'schedule',
        'ran_at' => now()->subHours(2),
    ]);

    CommandHeartbeat::query()->create([
        'sport' => 'nba',
        'command' => 'nba:calculate-elo --season=2026',
        'status' => 'success',
        'source' => 'schedule',
        'ran_at' => now()->subHours(3),
    ]);

    CommandHeartbeat::query()->create([
        'sport' => 'nba',
        'command' => 'nba:sync-odds',
        'status' => 'success',
        'source' => 'schedule',
        'ran_at' => now()->subHours(1),
    ]);

    CommandHeartbeat::query()->create([
        'sport' => 'nba',
        'command' => 'nba:sync-player-props',
        'status' => 'success',
        'source' => 'schedule',
        'ran_at' => now()->subHours(1),
    ]);

    CommandHeartbeat::create(['sport' => 'nba', 'command' => 'sports:ensure-basketball-predictions nba --days-forward=7 --refresh-existing',
        'status' => 'success', 'source' => 'worker', 'ran_at' => now()->subMinutes(30)]);

    artisan('healthcheck:run --sport=nba')->assertSuccessful();

    $types = [
        'heartbeat_sync',
        'heartbeat_live_scoreboard',
        'heartbeat_prediction_pipeline',
        'heartbeat_model_pipeline',
        'heartbeat_odds',
        'heartbeat_player_props',
    ];

    foreach ($types as $type) {
        $check = Healthcheck::query()
            ->where('sport', 'nba')
            ->where('check_type', $type)
            ->latest('id')
            ->first();

        expect($check)->not->toBeNull();
        expect($check->status)->toBe('passing');
    }

    Carbon::setTestNow();
});

it('treats july nfl heartbeats as in-season and reports positive stale ages', function () {
    Carbon::setTestNow(Carbon::create(2026, 7, 29, 18, 0, 0));

    CommandHeartbeat::query()->create([
        'sport' => 'nfl',
        'command' => 'espn:sync-nfl-current',
        'status' => 'success',
        'source' => 'schedule',
        'ran_at' => now()->subMinutes(400),
    ]);

    artisan('healthcheck:run --sport=nfl')->assertFailed();

    $syncCheck = Healthcheck::query()
        ->where('sport', 'nfl')
        ->where('check_type', 'heartbeat_sync')
        ->latest('id')
        ->first();

    expect($syncCheck)->not->toBeNull()
        ->status->toBe('failing')
        ->and(data_get($syncCheck->metadata, 'age_minutes'))->toBe(400);

    Carbon::setTestNow();
});

it('records unhealthy heartbeat findings successfully only in explicit reporting mode', function () {
    artisan('healthcheck:run', ['--sport' => 'nba', '--report-only' => true])->assertSuccessful();
    expect(Healthcheck::where('status', 'failing')->count())->toBeGreaterThan(0);
});

it('does not reuse prior invocation findings or accept future-dated successes', function () {
    $this->travelTo('2026-11-17 18:00:00');
    CommandHeartbeat::create(['sport' => 'nba', 'command' => 'espn:sync-nba-current',
        'status' => 'success', 'source' => 'schedule', 'ran_at' => now()->addHour()]);
    artisan('healthcheck:run', ['--sport' => 'nba', '--report-only' => true])->assertSuccessful();
    expect(Healthcheck::where('check_type', 'heartbeat_sync')->latest('id')->first()->status)->toBe('failing');
    artisan('healthcheck:run', ['--sport' => 'nfl', '--report-only' => true])->assertSuccessful();
    expect(Healthcheck::where('sport', 'nba')->count())->toBe(6)->and(Healthcheck::where('sport', 'nfl')->count())->toBe(6);
    $this->travelBack();
});

it('checks canonical heartbeat commands only after both lifecycle switches retire the legacy writer', function (bool $pipeline, bool $reads) {
    config(['prediction_lifecycle.canonical_pipeline.nfl' => $pipeline, 'prediction_lifecycle.canonical_reads.nfl' => $reads]);
    $check = collect(app(HeartbeatHealthService::class)->evaluate(['nfl']))
        ->firstWhere('check_type', 'heartbeat_prediction_pipeline');
    expect($check['metadata']['command_patterns'])->toBe($pipeline && $reads
        ? ['nfl:generate-canonical-predictions%', 'nfl:evaluate-canonical-predictions%', 'nfl:run-pregame-pipeline%']
        : ['nfl:generate-predictions%', 'nfl:grade-predictions%']);
})->with([[true, true], [true, false], [false, true], [false, false]]);

it('keeps a newer model failure unhealthy until a successful recovery', function () {
    $this->travelTo('2026-12-06 12:00:00');
    $values = ['sport' => 'nfl', 'command' => 'nfl:calculate-elo --season=2026', 'source' => 'worker'];
    CommandHeartbeat::create([...$values, 'status' => 'success', 'ran_at' => now()->subMinutes(20)]);
    CommandHeartbeat::create([...$values, 'status' => 'failure', 'ran_at' => now()->subMinutes(5)]);
    $checks = fn () => collect(app(HeartbeatHealthService::class)->evaluate(['nfl']))->firstWhere('check_type', 'heartbeat_model_pipeline');
    expect($checks()['status'])->toBe('failing');
    CommandHeartbeat::create([...$values, 'status' => 'success', 'ran_at' => now()->subMinute()]);
    expect($checks()['status'])->toBe('passing');
    $this->travelBack();
});

it('requires both Elo and metrics rather than letting a fresh metric hide a failed dependency', function () {
    $this->travelTo('2026-12-06 12:00:00');
    $base = ['sport' => 'cbb', 'source' => 'worker'];
    CommandHeartbeat::create([...$base, 'command' => 'cbb:calculate-team-metrics --season=2027', 'status' => 'success', 'ran_at' => now()->subMinute()]);
    $check = fn () => collect(app(HeartbeatHealthService::class)->evaluate(['cbb']))->firstWhere('check_type', 'heartbeat_model_pipeline');
    expect($check()['status'])->toBe('failing');
    CommandHeartbeat::create([...$base, 'command' => 'cbb:calculate-elo --season=2027', 'status' => 'success', 'ran_at' => now()->subMinutes(2)]);
    expect($check()['status'])->toBe('passing');
    CommandHeartbeat::create([...$base, 'command' => 'cbb:calculate-elo --season=2027', 'status' => 'failure', 'ran_at' => now()]);
    expect($check()['status'])->toBe('failing');
    $this->travelBack();
});

it('reports season-gated offseason work as not required without certifying stale data', function () {
    $this->travelTo('2026-12-06 12:00:00');
    $checks = app(HeartbeatHealthService::class)->evaluate(['wnba']);
    foreach ($checks as $check) {
        expect($check['status'])->toBe('passing')->and($check['metadata']['applicable'])->toBeFalse();
    }
    $this->travelBack();
});

it('checks completed canonical CFB worker execution instead of retired legacy model jobs', function () {
    $this->travelTo('2026-12-06 12:00:00');
    config(['prediction_lifecycle.canonical_pipeline.cfb' => true]);
    $base = ['sport' => 'cfb', 'command' => 'cfb:run-pregame-pipeline --season=2026', 'status' => 'success'];
    CommandHeartbeat::create([...$base, 'source' => 'schedule', 'ran_at' => now()->subMinute(), 'metadata' => ['state' => 'queued']]);
    $check = fn () => collect(app(HeartbeatHealthService::class)->evaluate(['cfb']))->firstWhere('check_type', 'heartbeat_model_pipeline');
    expect($check()['status'])->toBe('failing');
    CommandHeartbeat::create([...$base, 'source' => 'worker', 'ran_at' => now(), 'metadata' => ['state' => 'complete']]);
    expect($check()['status'])->toBe('passing');
    $this->travelBack();
});

it('requires a fresh successful hourly NBA recovery rather than unrelated recent calculations', function () {
    $this->travelTo('2026-12-06 12:00:00');
    $base = ['sport' => 'nba', 'source' => 'worker'];
    foreach (['nba:calculate-elo', 'nba:calculate-team-metrics'] as $command) {
        CommandHeartbeat::create([...$base, 'command' => $command.' --season=2027', 'status' => 'success', 'ran_at' => now()->subMinutes(5)]);
    }
    $command = 'sports:ensure-basketball-predictions nba --days-forward=7 --refresh-existing';
    CommandHeartbeat::create([...$base, 'command' => $command, 'status' => 'failure', 'ran_at' => now()->subMinute()]);
    $check = fn () => collect(app(HeartbeatHealthService::class)->evaluate(['nba']))->firstWhere('check_type', 'heartbeat_model_pipeline');
    expect($check()['status'])->toBe('failing');
    CommandHeartbeat::create([...$base, 'command' => $command, 'status' => 'success', 'ran_at' => now()]);
    expect($check()['status'])->toBe('passing');
    $this->travel(1)->minutes();
    CommandHeartbeat::create([...$base, 'command' => 'nba:calculate-elo --season=2027', 'status' => 'failure', 'ran_at' => now()]);
    expect($check()['status'])->toBe('failing');
    $this->travel(1)->minutes();
    CommandHeartbeat::create([...$base, 'command' => $command, 'status' => 'success', 'ran_at' => now()]);
    expect($check()['status'])->toBe('passing');
    $this->travel(76)->minutes();
    expect($check()['status'])->not->toBe('passing');
    $this->travelBack();
});
