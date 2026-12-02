<?php

use App\Actions\ESPN\CFB\SyncGameMetadata;
use App\Actions\ESPN\CFB\SyncGames;
use App\Actions\ESPN\CFB\SyncGamesFromSchedule;
use App\Actions\ESPN\CFB\SyncGamesFromScoreboard;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\Game;
use App\Services\CFB\Predictions\CfbCalculationReleaseRegistrar;
use App\Services\ESPN\CFB\EspnService;
use App\Services\Predictions\CalculationReleaseManager;
use App\Services\Sports\SportEventIdentitySynchronizer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\StandaloneEloTestCase;

require_once __DIR__.'/../../Fixtures/cfb_prospective_producer.php';
uses(StandaloneEloTestCase::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-02T12:00:00Z'));
    config(['app.code_version' => str_repeat('a', 40)]);
    Http::preventStrayRequests();
    Queue::fake();
});
afterEach(fn () => $this->travelBack());

function cfbProducerEvent(array $summary): array
{
    $competition = $summary['header']['competitions'][0];

    return ['id' => $summary['header']['id'], 'season' => ['year' => 2026, 'type' => 2], 'week' => ['number' => 1],
        'date' => $competition['date'], 'status' => $competition['status'], 'competitions' => [$competition]];
}

function cfbCoordinatedProducerCall(string $producer, Game $game, array $summary, ?Closure $duringFetch = null, ?int &$fetches = null): Closure
{
    $service = Mockery::mock(EspnService::class);
    [$method, $arguments, $response] = match ($producer) {
        'core' => ['getGames', [2026, 2, 1], ['items' => [cfbProducerEvent($summary)]]],
        'schedule' => ['getSchedule', ['101', 2026], ['events' => [cfbProducerEvent($summary)]]],
        'scoreboard' => ['getScoreboard', ['20260901'], ['events' => [cfbProducerEvent($summary)]]],
        'metadata' => ['getGame', [(string) $game->espn_event_id], $summary],
    };
    $service->shouldReceive($method)->with(...$arguments)->andReturnUsing(function () use ($response, $duringFetch, &$fetches): array {
        $fetches++;
        expect(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
        $duringFetch?->__invoke();

        return $response;
    });

    return match ($producer) {
        'core' => fn () => (new SyncGames($service))->execute(2026, 2, 1),
        'schedule' => fn () => (new SyncGamesFromSchedule($service))->execute('101', 2026),
        'scoreboard' => fn () => (new SyncGamesFromScoreboard($service, new class
        {
            public function execute($game): void {}
        }))->execute('20260901'),
        'metadata' => fn () => (new SyncGameMetadata($service))->execute($game),
    };
}

it('preserves the recovered receipt when an ordinary endpoint repeats the same final facts', function (string $producer): void {
    [$game, , $summary] = detailsReceiptFixture();
    $raw = $game->getRawOriginal('kickoff_observation');
    $fetches = 0;
    $call = cfbCoordinatedProducerCall($producer, $game, $summary, fetches: $fetches);
    expect($call())->toBe(1)->and($fetches)->toBe(1)
        ->and($game->fresh()->getRawOriginal('kickoff_observation'))->toBe($raw)
        ->and(DB::connection()->transactionLevel())->toBe(0);
})->with(['core', 'schedule', 'scoreboard']);

it('refuses revoked prospective authority before every producer fetch', function (string $producer): void {
    [$game, $event, $summary, , $release] = detailsReceiptFixture();
    app(CalculationReleaseManager::class)->invalidate($release, 'Synthetic authority revoked before producer fetch.');
    $before = $game->getAttributes();
    $eventBefore = $event->fresh()->getAttributes();
    $fetches = 0;
    $call = cfbCoordinatedProducerCall($producer, $game, $summary, fetches: $fetches);
    expect($call)->toThrow(EloAdmissionRefused::class);
    expect($fetches)->toBe(0)->and($game->fresh()->getAttributes())->toBe($before)
        ->and($event->fresh()->getAttributes())->toBe($eventBefore);
})->with(['core', 'schedule', 'scoreboard', 'metadata']);

it('rechecks producer authority after the actual provider response before changing either row', function (string $producer): void {
    [$game, $event, $summary, , $release] = detailsReceiptFixture();
    $before = $game->getAttributes();
    $eventBefore = $event->fresh()->getAttributes();
    $fetches = 0;
    $call = cfbCoordinatedProducerCall($producer, $game, $summary,
        fn () => app(CalculationReleaseManager::class)->invalidate($release, 'Synthetic authority revoked during producer fetch.'), $fetches);
    expect($call)->toThrow(EloAdmissionRefused::class);
    expect($fetches)->toBe(1)->and($game->fresh()->getAttributes())->toBe($before)
        ->and($event->fresh()->getAttributes())->toBe($eventBefore);
})->with(['core', 'schedule', 'scoreboard']);

it('keeps new provider game creation under current authority without manufacturing a recovered receipt', function (string $producer): void {
    [$game, , $summary] = detailsReceiptFixture();
    $summary['header']['id'] = '902';
    expect(cfbCoordinatedProducerCall($producer, $game, $summary)())->toBe(1);
    $created = Game::where('espn_event_id', '902')->sole();
    expect($created->kickoff_observation['version'])->toBe(1)->and($created->kickoff_observation['status'])->toBe('known')
        ->and($created->home_team_id)->toBe($game->home_team_id)->and($created->away_team_id)->toBe($game->away_team_id)
        ->and($created->sportEvent->sport)->toBe('cfb')->and(DB::connection()->transactionLevel())->toBe(0);
})->with(['core', 'schedule', 'scoreboard']);

it('refuses changed final results from non-summary producers without replacing recovered history', function (string $producer): void {
    [$game, $event, $summary] = detailsReceiptFixture();
    $before = $game->getAttributes();
    $eventBefore = $event->fresh()->getAttributes();
    $summary['header']['competitions'][0]['competitors'][0]['score'] = '30';
    expect(cfbCoordinatedProducerCall($producer, $game, $summary))->toThrow(EloAdmissionRefused::class);
    expect($game->fresh()->getAttributes())->toBe($before)->and($event->fresh()->getAttributes())->toBe($eventBefore);
})->with(['core', 'scoreboard']);

it('keeps a changed final schedule payload as an ignored no-op under genuine prospective authority', function (): void {
    [$game, $event, $summary] = detailsReceiptFixture();
    app(SportEventIdentitySynchronizer::class)->sync('cfb', $game);
    $before = $game->fresh()->getAttributes();
    $eventBefore = $event->fresh()->getAttributes();
    $summary['header']['competitions'][0]['competitors'][0]['score'] = '30';
    $summary['header']['competitions'][0]['date'] = '2026-09-01T19:00:00Z';
    expect(cfbCoordinatedProducerCall('schedule', $game, $summary)())->toBe(1);
    expect($game->fresh()->getAttributes())->toBe($before)
        ->and($event->fresh()->getAttributes())->toBe($eventBefore)
        ->and(DB::connection()->transactionLevel())->toBe(0);
});

it('supports the genuine orphan summary path while keeping an ordinary v1 game ordinary', function (): void {
    [$game, , $summary] = detailsReceiptFixture(false);
    app(CfbCalculationReleaseRegistrar::class)->register('1.11.2', true, 'synthetic-orphan-owner',
        'Reviewed synthetic orphan producer.', publicId: strtolower((string) Str::ulid()));
    $game->update(['status' => 'STATUS_SCHEDULED']);
    $service = Mockery::mock(EspnService::class);
    $service->shouldReceive('getScoreboard')->once()->with('20260901')->andReturn(['events' => []]);
    $service->shouldReceive('getGame')->once()->with('901')->andReturnUsing(function () use ($summary): array {
        expect(DB::connection()->transactionLevel())->toBe(0);

        return $summary;
    });
    $action = new SyncGamesFromScoreboard($service, new class
    {
        public function execute($game): void {}
    });
    expect($action->execute('20260901'))->toBe(1)->and($game->fresh()->status)->toBe('STATUS_FINAL')
        ->and($game->fresh()->kickoff_observation['version'])->toBe(1)->and(DB::connection()->transactionLevel())->toBe(0);
});
