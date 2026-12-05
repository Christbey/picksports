<?php

use App\Jobs\ESPN\CFB\FetchGames;
use App\Jobs\ESPN\CFB\FetchGamesFromScoreboard;
use App\Jobs\ESPN\CFB\FetchTeams;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;

it('discovers upcoming championship bowl and playoff dates without existing local games', function (string $date, string $end, int $season): void {
    $this->travelTo(CarbonImmutable::parse($date, 'America/Chicago'));
    Queue::fake();

    $this->artisan('espn:sync-cfb-current --skip-teams')->assertSuccessful();

    $expected = [];
    for ($day = now('America/Chicago')->startOfDay(); $day->format('Ymd') <= $end; $day = $day->addDay()) {
        $expected[] = $day->format('Ymd');
    }
    expect(Queue::pushed(FetchGamesFromScoreboard::class)->pluck('date')->all())->toBe($expected)
        ->and(end($expected))->toBe($end);
    Queue::assertPushed(FetchGames::class, fn (FetchGames $job) => $job->season === $season);
    Queue::assertNotPushed(FetchTeams::class);
    $this->travelBack();
})->with([
    'conference championships' => ['2026-12-04 12:00:00', '20270131', 2026],
    'bowl and first round window' => ['2026-12-14 12:00:00', '20270131', 2026],
    'CFP across New Year' => ['2026-12-28 12:00:00', '20270131', 2026],
    'CFP title in January' => ['2027-01-14 12:00:00', '20270131', 2026],
]);

it('keeps the regular-season rolling horizon bounded with an oversized configuration', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-04 12:00:00', 'America/Chicago'));
    config(['cfb.sync.schedule_discovery_days_forward' => 1000]);
    Queue::fake();

    $this->artisan('espn:sync-cfb-current --skip-teams')->assertSuccessful();
    Queue::assertPushed(FetchGamesFromScoreboard::class, 9);
    $this->travelBack();
});

it('bounds the full postseason scan and marks only future dates as discovery work', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-01 12:00:00', 'America/Chicago'));
    Queue::fake();
    $this->artisan('espn:sync-cfb-current --skip-teams')->assertSuccessful();
    $jobs = Queue::pushed(FetchGamesFromScoreboard::class);
    expect($jobs)->toHaveCount(92)
        ->and($jobs->first()->date)->toBe('20261101')
        ->and($jobs->first()->scheduleDiscovery)->toBeFalse()
        ->and($jobs->last()->date)->toBe('20270131')
        ->and($jobs->skip(1)->every(fn ($job) => $job->scheduleDiscovery))->toBeTrue();
    $this->travelBack();
});

it('does not discover beyond the January postseason boundary', function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-01-31 12:00:00', 'America/Chicago'));
    Queue::fake();
    $this->artisan('espn:sync-cfb-current --skip-teams')->assertSuccessful();
    Queue::assertPushed(FetchGamesFromScoreboard::class, 1);
    Queue::assertPushed(FetchGames::class, fn ($job) => $job->season === 2026);
    $this->travelBack();
});

it('preserves old queued scoreboard payloads and serializes the new discovery mode', function (): void {
    $legacy = new FetchGamesFromScoreboard('20270101');
    unset($legacy->scheduleDiscovery);
    expect(unserialize(serialize($legacy))->scheduleDiscovery)->toBeFalse();
    $new = new FetchGamesFromScoreboard('20270101', scheduleDiscovery: true);
    expect(unserialize(serialize($new))->scheduleDiscovery)->toBeTrue()
        ->and($new->uniqueId())->toBe('20270101');
});
