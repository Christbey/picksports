<?php

use App\Jobs\NBA\RefreshOvernightSources;
use Illuminate\Support\Facades\Schedule;

// Replays only transactionally admitted publication intents. This does not
// enable research/review or create work for earlier disabled publications.
$publicationEffectsCommand = 'sports:reconcile-publication-effects --limit=100';
$publicationEffectsName = 'Sports: Reconcile Publication Effects';
$publicationEffectsEvent = Schedule::command($publicationEffectsCommand)->everyMinute()
    ->onOneServer()->withoutOverlapping(5)->runInBackground()->name($publicationEffectsName);
$attachCommandHeartbeat($publicationEffectsEvent, $publicationEffectsCommand, $publicationEffectsName);

// Shared analysis is additive and opt-in. Existing NFL schedules keep ownership
// until the corresponding capability is explicitly activated.
foreach ([
    ['sports:reconcile-game-analysis', '*/15 * * * *', 'Sports: Reconcile Game Analysis'],
    ['sports:reconcile-prediction-reviews', '2,17,32,47 * * * *', 'Sports: Reconcile Prediction Reviews'],
    ['sports:run-prediction-reviews', '* * * * *', 'Sports: Dispatch Prediction Reviews'],
] as [$command, $cadence, $name]) {
    $event = Schedule::command($command)->cron($cadence)->timezone('America/Chicago')
        ->when(fn () => (bool) config('game_analysis.schedule_enabled', false))
        ->onOneServer()->withoutOverlapping(15)->runInBackground()->name($name);
    $attachCommandHeartbeat($event, $command, $name);
}

// A separate source queue preserves existing NFL worker capacity. Disabled by default.
Schedule::job(new RefreshOvernightSources)->cron('12,42 * * * *')->timezone('America/Chicago')
    ->between('23:00', '07:59')->when($nbaInSeason)
    ->when(fn (): bool => (bool) config('nba.source_bridge.enabled', false))
    ->onOneServer()->withoutOverlapping(12)->name('NBA: Overnight Source Acquisition');
