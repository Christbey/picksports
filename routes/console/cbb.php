<?php

use Illuminate\Support\Facades\Schedule;

// CBB
$scheduleWeeklySeasonJob(
    'espn:sync-cbb-teams',
    0,
    '01:15',
    $cbbInSeason,
    'CBB: Sync Teams'
);
$cbbTeamSchedulesEvent = Schedule::command('espn:sync-cbb-all-team-schedules')
    ->weeklyOn(0, '01:30')
    ->when($cbbInSeason)
    ->name('CBB: Sync All Team Schedules')
    ->onOneServer()
    ->withoutOverlapping()
    ->runInBackground();
$attachCommandHeartbeat($cbbTeamSchedulesEvent, 'espn:sync-cbb-all-team-schedules', 'CBB: Sync All Team Schedules');

$scheduleDailySeasonJob(
    "cbb:sync-tournament-structure --season={$basketballSeasonYear}",
    '01:00',
    $cbbInSeason,
    'CBB: Sync Tournament Structure'
);
$scheduleDailySeasonJob(
    "espn:sync-cbb-players --season={$basketballSeasonYear} --include-prior --sync",
    '02:15',
    $cbbInSeason,
    'CBB: Sync Players'
);
$scheduleDailySeasonJob(
    'espn:backfill-cbb-stale-games --sync --limit=100',
    '03:00',
    $cbbInSeason,
    'CBB: Backfill Stale Games'
);

$scheduleSportPipeline(
    'espn:sync-cbb-games-scoreboard --sync --from-date='.now('America/Chicago')->toDateString().' --to-date='.now('America/Chicago')->addDays(7)->toDateString(),
    '02:00',
    'CBB: Sync Current Week',
    'espn:sync-cbb-games-scoreboard',
    '12:00',
    '01:00',
    'CBB: Live Scoreboard Sync',
    'espn:sync-cbb-game-details --lookback-days=7 --days-forward=1 --limit=50 --latest',
    '14:00',
    '02:00',
    'CBB: Sync Game Details',
    'cbb',
    'CBB',
    $basketballSeasonYear,
    $cbbInSeason,
    [],
    'cbb:sync-odds',
    'CBB: Sync Odds',
    'cbb:sync-player-props',
    12,
    17,
    'CBB: Sync Player Props'
);
$scheduleDailySeasonJob(
    "cbb:run-pregame-pipeline --season={$basketballSeasonYear}",
    '06:30',
    $cbbInSeason,
    'CBB: Run Pregame Pipeline'
);
$scheduleDailySeasonJob(
    "cbb:season-readiness --season={$basketballSeasonYear} --json",
    '07:00',
    $cbbInSeason,
    'CBB: Season Readiness'
);
$cbbCanonicalPipelineEnabled = fn (): bool => $cbbInSeason()
    && (bool) config('prediction_lifecycle.canonical_pipeline.cbb', false);
$scheduleDailySeasonJob(
    "cbb:evaluate-canonical-predictions --season={$basketballSeasonYear}",
    '05:05',
    $cbbCanonicalPipelineEnabled,
    'CBB: Evaluate Canonical Predictions'
);
$scheduleDailySeasonJob(
    "cbb:generate-tournament-forecast --season={$basketballSeasonYear}",
    '10:15',
    $cbbInSeason,
    'CBB: Generate Tournament Forecast'
);
$scheduleDailySeasonJob(
    "cbb:recalculate-tournament-outlook {$basketballSeasonYear} --source=scheduled",
    '10:25',
    $cbbInSeason,
    'CBB: Recalculate Tournament Outlook'
);
$scheduleOddsSyncWindow(
    "sports:sync-futures-odds --sport=cbb --season={$basketballSeasonYear}",
    $cbbInSeason,
    'CBB: Sync Futures Odds'
);
$scheduleHalfHourlyWindowJob(
    'espn:sync-cbb-injuries',
    '08:00',
    '23:00',
    $cbbInSeason,
    'CBB: Sync Injuries',
    'injuries',
);
$scheduleEpaLifecycle('cbb', 'CBB', fn () => $basketballSeasonYear, $cbbInSeason);
$scheduleIncrementalPlayEpa('cbb', 'CBB', $basketballSeasonYear, $cbbInSeason, 12);
