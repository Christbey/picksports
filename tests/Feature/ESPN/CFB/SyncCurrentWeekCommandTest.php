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

    $expected = collect(range(0, 8))->map(fn (int $day) => now('America/Chicago')->addDays($day)->format('Ymd'))->all();
    expect(Queue::pushed(FetchGamesFromScoreboard::class)->pluck('date')->all())->toBe($expected)
        ->and(end($expected))->toBe($end);
    Queue::assertPushed(FetchGames::class, fn (FetchGames $job) => $job->season === $season);
    Queue::assertNotPushed(FetchTeams::class);
    $this->travelBack();
})->with([
    'conference championships' => ['2026-12-04 12:00:00', '20261212', 2026],
    'bowl and first round window' => ['2026-12-14 12:00:00', '20261222', 2026],
    'CFP across New Year' => ['2026-12-28 12:00:00', '20270105', 2026],
    'CFP title in January' => ['2027-01-14 12:00:00', '20270122', 2026],
]);

it('bounds date discovery to the prediction horizon even with an oversized configuration', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-04 12:00:00', 'America/Chicago'));
    config(['cfb.sync.schedule_discovery_days_forward' => 1000]);
    Queue::fake();

    $this->artisan('espn:sync-cfb-current --skip-teams')->assertSuccessful();
    Queue::assertPushed(FetchGamesFromScoreboard::class, 9);
    $this->travelBack();
});
