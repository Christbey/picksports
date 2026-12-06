<?php

use Illuminate\Support\Facades\Schedule;

// WCBB
$wcbbTeamSchedulesEvent = Schedule::command("espn:sync-wcbb-schedules --season={$basketballSeasonYear}")
    ->weeklyOn(0, '01:45')
    ->when($wcbbInSeason)
    ->name('WCBB: Sync All Team Schedules')
    ->onOneServer()
    ->withoutOverlapping()
    ->runInBackground();
$attachCommandHeartbeat($wcbbTeamSchedulesEvent, "espn:sync-wcbb-schedules --season={$basketballSeasonYear}", 'WCBB: Sync All Team Schedules');

$scheduleDailySeasonJob('espn:sync-wcbb-teams', '02:45', $wcbbInSeason, 'WCBB: Sync Teams (Daily)');
$scheduleDailySeasonJob('espn:sync-wcbb-game-details --lookback-days=7 --days-forward=1 --limit=100 --latest', '03:15', $wcbbInSeason, 'WCBB: Sync Game Details (Daily)');

$scheduleSportPipeline(
    'espn:sync-wcbb-games-scoreboard --sync --from-date='.now('America/Chicago')->toDateString().' --to-date='.now('America/Chicago')->addDays(7)->toDateString(),
    '03:00',
    'WCBB: Sync Current Week',
    'espn:sync-wcbb-games-scoreboard',
    '12:00',
    '01:00',
    'WCBB: Live Scoreboard Sync',
    'espn:sync-wcbb-game-details --lookback-days=7 --days-forward=1 --limit=50 --latest',
    '14:00',
    '02:00',
    'WCBB: Sync Game Details',
    'wcbb',
    'WCBB',
    $basketballSeasonYear,
    $wcbbInSeason,
    [
        'grade-predictions' => '03:30',
        'calculate-elo' => '04:00',
        'calculate-team-metrics' => '04:30',
        'generate-predictions' => '05:00',
    ],
    'wcbb:sync-odds',
    'WCBB: Sync Odds'
);
$wcbbCanonicalPipelineEnabled = fn (): bool => $wcbbInSeason()
    && (bool) config('prediction_lifecycle.canonical_pipeline.wcbb', false);
$scheduleDailySeasonJob(
    "wcbb:evaluate-canonical-predictions --season={$basketballSeasonYear}",
    '03:35',
    $wcbbCanonicalPipelineEnabled,
    'WCBB: Evaluate Canonical Predictions'
);
$scheduleDailySeasonJob(
    "wcbb:generate-canonical-predictions --season={$basketballSeasonYear}",
    '05:05',
    $wcbbCanonicalPipelineEnabled,
    'WCBB: Generate Canonical Predictions'
);
$scheduleDailySeasonJob(
    "wcbb:generate-tournament-forecast --season={$basketballSeasonYear}",
    '06:35',
    $wcbbInSeason,
    'WCBB: Generate Tournament Forecast'
);
$scheduleHalfHourlyWindowJob(
    'espn:sync-wcbb-injuries',
    '08:00',
    '23:00',
    $wcbbInSeason,
    'WCBB: Sync Injuries',
    'injuries',
);
$scheduleEpaLifecycle('wcbb', 'WCBB', fn () => $basketballSeasonYear, $wcbbInSeason);
$scheduleIncrementalPlayEpa('wcbb', 'WCBB', $basketballSeasonYear, $wcbbInSeason, 17);
