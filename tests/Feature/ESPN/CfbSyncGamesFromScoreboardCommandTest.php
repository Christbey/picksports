<?php

use App\Actions\ESPN\CFB\SyncGames;
use App\Actions\ESPN\CFB\SyncGamesFromScoreboard;
use App\Console\Commands\ESPN\CFB\SyncGamesFromScoreboardCommand;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Services\ESPN\CFB\EspnService;

it('maps a named CFB season to August through the following January', function () {
    $command = app(SyncGamesFromScoreboardCommand::class);
    $method = new ReflectionMethod($command, 'seasonDateRange');
    $method->setAccessible(true);
    [$start, $end] = $method->invoke($command, 2025);

    expect($start->toDateString())->toBe('2025-08-01')
        ->and($end->toDateString())->toBe('2026-01-31');
});

it('loads the CFB game importer with the shared nullable-team contract', function () {
    expect(new SyncGames(new EspnService))
        ->toBeInstanceOf(SyncGames::class);
});

it('scans future scoreboards without repeating current live and scheduled recovery', function () {
    $service = Mockery::mock(EspnService::class);
    $service->shouldReceive('getScoreboard')->once()->with('20270101')->andReturn(['events' => []]);
    $service->shouldNotReceive('getGame');
    Game::factory()->create(['status' => 'STATUS_IN_PROGRESS',
        'home_team_id' => Team::factory(), 'away_team_id' => Team::factory()]);
    // Transport/scope fixture; standalone producer contracts cover release admission.
    $action = new class($service, new stdClass) extends SyncGamesFromScoreboard
    {
        protected function beforeProviderWork(): void {}
    };
    $discovery = $action->forScheduleDiscovery();
    expect($discovery->execute('20270101'))->toBe(0);
    foreach (['shouldSyncOrphanedInProgressGames', 'shouldSyncOrphanedScheduledGames'] as $method) {
        $read = new ReflectionMethod($action, $method);
        expect($read->invoke($action))->toBeTrue()->and($read->invoke($discovery))->toBeFalse();
    }
});

it('does not report provider failures as successful empty schedule discovery', function (?array $response) {
    $service = Mockery::mock(EspnService::class);
    $service->shouldReceive('getScoreboard')->once()->andReturn($response);
    $action = new class($service, new stdClass) extends SyncGamesFromScoreboard
    {
        protected function beforeProviderWork(): void {}
    };
    expect(fn () => $action->forScheduleDiscovery()->execute('20270101'))->toThrow(RuntimeException::class);
})->with(['missing response' => [null], 'incomplete response' => [['leagues' => []]], 'malformed event' => [['events' => [[]]]]]);

it('defers unresolved playoff slots without failing the date scan or inventing teams', function () {
    Team::factory()->create(['espn_id' => '101']);
    Team::factory()->create(['espn_id' => '102']);
    $pending = ['id' => '401777101', 'date' => '2027-01-20T00:30:00Z', 'season' => ['year' => 2026, 'type' => 3],
        'status' => ['type' => ['name' => 'STATUS_SCHEDULED']], 'week' => ['number' => 1],
        'competitions' => [['competitors' => [['homeAway' => 'home', 'team' => ['id' => '101']],
            ['homeAway' => 'away', 'team' => ['id' => '0', 'displayName' => 'TBD']]]]]];
    $service = Mockery::mock(EspnService::class);
    $service->shouldReceive('getScoreboard')->once()->andReturn(['events' => [$pending]]);
    $action = new class($service, new stdClass) extends SyncGamesFromScoreboard
    {
        protected function beforeProviderWork(): void {}
    };
    $discovery = $action->forScheduleDiscovery();
    expect($discovery->execute('20270120'))->toBe(0)->and(Game::count())->toBe(0)->and(Team::count())->toBe(2);
    $resolved = $pending;
    $resolved['id'] = '401777102';
    $resolved['competitions'][0]['competitors'][1]['team'] = ['id' => '102'];
    $read = new ReflectionMethod($discovery, 'getResponseEvents');
    expect(array_column($read->invoke($discovery, ['events' => [$pending, $resolved]]), 'id'))->toBe(['401777102']);
});
