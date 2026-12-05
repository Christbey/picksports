<?php

use App\Jobs\NBA\RefreshOvernightSources;
use App\Models\ApiIdempotencyKey;
use App\Models\CommandHeartbeat;
use App\Models\NFL\Game;
use App\Services\CFB\Predictions\CfbCalculationReleaseDefinition;
use App\Services\CommandHeartbeatService;
use App\Services\NFL\NflMonitorReportCache;
use App\Services\NFL\Predictions\NflPregameHorizon;
use App\Services\Predictions\PredictionDeliverySource;
use App\Support\BasketballSeason;
use App\Support\CFB\CfbWeek;
use App\Support\MlbSeasonActivity;
use Illuminate\Console\Application;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Season Guards
|--------------------------------------------------------------------------
|
| Each sport only runs during its season (with a 1-month buffer on each
| end for preseason/postseason sync). This prevents hundreds of wasted
| job executions per day for off-season sports.
|
*/

$inSeasonMonths = fn (array $months) => fn () => in_array(now()->month, $months, true);
$nbaInSeason = $inSeasonMonths((array) config('healthchecks.season_months.nba')); // Oct-Jun
$cbbInSeason = $inSeasonMonths((array) config('healthchecks.season_months.cbb')); // Oct-Apr
$wcbbInSeason = $inSeasonMonths((array) config('healthchecks.season_months.wcbb')); // Oct-Apr
$mlbInSeason = fn (): bool => MlbSeasonActivity::isActive();
$wnbaInSeason = $inSeasonMonths((array) config('healthchecks.season_months.wnba')); // Apr-Oct
$nflInSeason = $inSeasonMonths((array) config('healthchecks.season_months.nfl')); // Jul-Feb
$nflDepthChartSeason = $inSeasonMonths([5, 6, 7, 8, 9, 10, 11, 12, 1, 2]); // May-Feb
$cfbInSeason = $inSeasonMonths((array) config('healthchecks.season_months.cfb')); // Aug-Jan

// Season year helpers
$currentYear = (int) now()->year;
$fallSeasonYear = now()->month <= 2 ? $currentYear - 1 : $currentYear;
$basketballSeasonYear = BasketballSeason::forDate();
$cfbCurrentRegularSeasonWeek = CfbWeek::productWeekForDate($fallSeasonYear, now());

// Spread provider-heavy jobs across each cadence. The active leagues otherwise
// all start at :00/:30 and compete for the same small application instance.
$scheduleMinuteOffsets = [
    'live' => ['nba' => 0, 'cbb' => 1, 'wcbb' => 2, 'mlb' => 0, 'wnba' => 1, 'nfl' => 3, 'cfb' => 4],
    'game_details' => ['nba' => 0, 'cbb' => 4, 'wcbb' => 8, 'mlb' => 12, 'wnba' => 16, 'nfl' => 19, 'cfb' => 24],
    'injuries' => ['nba' => 2, 'cbb' => 6, 'wcbb' => 10, 'mlb' => 14, 'wnba' => 18, 'nfl' => 23, 'cfb' => 26],
    'probable_pitchers' => ['mlb' => 17],
    'odds' => ['mlb' => 0, 'wnba' => 5, 'nfl' => 10, 'cfb' => 15, 'nba' => 20, 'cbb' => 25, 'wcbb' => 30],
    'player_props' => ['mlb' => 0, 'wnba' => 5, 'nfl' => 10, 'nba' => 15, 'cbb' => 20, 'wcbb' => 25],
];
$resolveScheduleMinute = function (string $command, string $cadence) use ($scheduleMinuteOffsets): int {
    $sport = app(CommandHeartbeatService::class)->inferSportFromCommand($command);

    return (int) data_get($scheduleMinuteOffsets, "{$cadence}.{$sport}", 0);
};

/*
|--------------------------------------------------------------------------
| External Heartbeat Ping URLs
|--------------------------------------------------------------------------
|
| If a Forge heartbeat URL exists for the scheduled name, ping it on
| success so Forge can alert when jobs stop running.
|
| Name-to-env mapping:
|   Scheduled name "NBA: Live Scoreboard Sync"
|   -> FORGE_HEARTBEAT_NBA_LIVE_SCOREBOARD_SYNC_URL
|
| Legacy fallback:
|   HEARTBEAT_LIVE_SCOREBOARD_URL still applies to "*Live Scoreboard*"
|   jobs when no Forge-specific URL is configured.
|
*/

$legacyLiveScoreboardHeartbeatUrl = config('services.heartbeat.live_scoreboard_url');
$resolveExternalHeartbeatUrl = function (string $sourceName) use ($legacyLiveScoreboardHeartbeatUrl): ?string {
    $slug = (string) Str::of($sourceName)
        ->lower()
        ->replaceMatches('/[^a-z0-9]+/', '_')
        ->trim('_');

    $forgeUrl = config("services.forge.heartbeats.{$slug}");
    if (is_string($forgeUrl) && $forgeUrl !== '') {
        return $forgeUrl;
    }

    if (
        str_contains($sourceName, 'Live Scoreboard')
        && is_string($legacyLiveScoreboardHeartbeatUrl)
        && $legacyLiveScoreboardHeartbeatUrl !== ''
    ) {
        return $legacyLiveScoreboardHeartbeatUrl;
    }

    return null;
};

$attachCommandHeartbeat = function ($event, string $command, string $sourceName) use ($resolveExternalHeartbeatUrl): void {
    $event->command = Application::formatCommandString('ops:dispatch-scheduled')
        .' '.escapeshellarg($command).' --name='.escapeshellarg($sourceName);
    if ($url = $resolveExternalHeartbeatUrl($sourceName)) {
        $event->command .= ' --heartbeat-url='.escapeshellarg($url);
    }
    $event->runInBackground = false;
    $event->onFailure(function () use ($command, $sourceName): void {
        $service = app(CommandHeartbeatService::class);
        $service->recordFailure($command, $service->inferSportFromCommand($command), 'schedule',
            'Scheduled worker dispatch failed', ['scheduled_name' => $sourceName]);
    });
};

$scheduleLiveScoreboardSync = function (
    string $command,
    string $betweenStart,
    string $betweenEnd,
    callable $inSeason,
    string $name
) use ($attachCommandHeartbeat, $resolveScheduleMinute) {
    $resolvedCommand = "{$command} ".date('Ymd');
    $minute = $resolveScheduleMinute($command, 'live');

    $event = Schedule::command($resolvedCommand)
        ->cron("{$minute}-59/5 * * * *")
        ->between($betweenStart, $betweenEnd)
        ->when($inSeason)
        ->name($name)
        ->onOneServer()
        ->withoutOverlapping(10)
        ->runInBackground();

    $attachCommandHeartbeat($event, $resolvedCommand, $name);
};

$scheduleDailySeasonJob = function (
    string $command,
    string $time,
    callable $inSeason,
    string $name,
    bool $runInBackground = true,
) use ($attachCommandHeartbeat) {
    $event = Schedule::command($command)
        ->dailyAt($time)
        ->when($inSeason)
        ->name($name)
        ->onOneServer()
        ->withoutOverlapping(120);

    if ($runInBackground) {
        $event->runInBackground();
    }

    $attachCommandHeartbeat($event, $command, $name);

    return $event;
};

$scheduleHalfHourlyWindowJob = function (
    string $command,
    string $betweenStart,
    string $betweenEnd,
    callable $inSeason,
    string $name,
    string $offsetGroup = 'game_details',
) use ($attachCommandHeartbeat, $resolveScheduleMinute) {
    $minute = $resolveScheduleMinute($command, $offsetGroup);

    $event = Schedule::command($command)
        ->cron("{$minute},".($minute + 30).' * * * *')
        ->between($betweenStart, $betweenEnd)
        ->when($inSeason)
        ->name($name)
        ->onOneServer()
        ->withoutOverlapping(25)
        ->runInBackground();

    $attachCommandHeartbeat($event, $command, $name);
};

$scheduleOddsSyncWindow = function (
    string $command,
    callable $inSeason,
    string $name
) use ($attachCommandHeartbeat, $resolveScheduleMinute) {
    $minute = $resolveScheduleMinute($command, 'odds');

    $event = Schedule::command($command)
        ->cron("{$minute} 8,12,16,20 * * *")
        ->when($inSeason)
        ->name($name)
        ->onOneServer()
        // Laravel Cloud may terminate a detached scheduler child before
        // `schedule:finish` releases its mutex. Keep these short API syncs in
        // the scheduler process and bound crash recovery to one hour instead
        // of Laravel's 24-hour default lock.
        ->withoutOverlapping(60);

    $attachCommandHeartbeat($event, $command, $name);
};

$schedulePlayerPropsWindow = function (
    string $command,
    int $firstHour,
    int $secondHour,
    callable $inSeason,
    string $name
) use ($attachCommandHeartbeat, $resolveScheduleMinute) {
    $minute = $resolveScheduleMinute($command, 'player_props');

    $event = Schedule::command($command)
        ->cron("{$minute} {$firstHour},{$secondHour} * * *")
        ->when($inSeason)
        ->name($name)
        ->onOneServer()
        ->withoutOverlapping(120)
        ->runInBackground();

    $attachCommandHeartbeat($event, $command, $name);
};

$scheduleEveryMinuteJob = function (
    string $command,
    string $name,
    ?callable $when = null,
) use ($attachCommandHeartbeat) {
    $event = Schedule::command($command)
        ->everyMinute()
        ->name($name)
        ->onOneServer()
        ->withoutOverlapping(5)
        ->runInBackground();

    if ($when) {
        $event->when($when);
    }

    $attachCommandHeartbeat($event, $command, $name);
};

$schedulePreModelJobs = function (
    callable $inSeason,
    array $preMetricJobs = [],
) use ($scheduleDailySeasonJob) {
    foreach ($preMetricJobs as $job) {
        $scheduleDailySeasonJob(
            $job['command'],
            $job['time'],
            $inSeason,
            $job['name']
        );
    }
};

$scheduleWeeklySeasonJob = function (
    string $command,
    int $dayOfWeek,
    string $time,
    callable $inSeason,
    string $name
) use ($attachCommandHeartbeat) {
    $event = Schedule::command($command)
        ->weeklyOn($dayOfWeek, $time)
        ->when($inSeason)
        ->name($name)
        ->onOneServer()
        ->withoutOverlapping(360)
        ->runInBackground();

    $attachCommandHeartbeat($event, $command, $name);
};

$scheduleEpaLifecycle = function (
    string $sport,
    string $label,
    callable $seasonResolver,
    callable $inSeason
) use ($scheduleWeeklySeasonJob) {
    $season = (int) $seasonResolver();
    $fromSeason = $season - 1;
    $baselineTimes = ['nba' => '00:20', 'cbb' => '00:40', 'wcbb' => '01:00', 'nfl' => '01:20'];
    $calibrationTimes = ['nba' => '01:50', 'cbb' => '02:10', 'wcbb' => '02:30', 'nfl' => '02:50'];

    // The source season is immutable once the target season begins. Rebuilding
    // it daily only repeats hundreds of game/play queries with identical output.
    $scheduleWeeklySeasonJob(
        "sports:build-epa-state-baseline {$sport} --season={$season} --from-season={$fromSeason}",
        1,
        $baselineTimes[$sport] ?? '01:20',
        $inSeason,
        "{$label}: Build EPA State Baseline"
    );

    $scheduleWeeklySeasonJob(
        "sports:report-epa-blend-calibration {$sport} --season={$season}",
        1,
        $calibrationTimes[$sport] ?? '02:50',
        $inSeason,
        "{$label}: Report EPA Blend Calibration"
    );
};

$scheduleIncrementalPlayEpa = function (
    string $sport,
    string $label,
    int $season,
    callable $inSeason,
    int $minute
) use ($attachCommandHeartbeat): void {
    $command = "{$sport}:calculate-play-epa --season={$season} --limit=4";
    $event = Schedule::command($command)
        ->cron("{$minute},".($minute + 30).' * * * *')
        ->when($inSeason)
        ->name("{$label}: Calculate Incremental Play EPA")
        ->onOneServer()
        ->withoutOverlapping(20);

    $attachCommandHeartbeat($event, $command, "{$label}: Calculate Incremental Play EPA");
};

$scheduleSportPipeline = function (
    string $preSyncCommand,
    string $preSyncTime,
    string $preSyncName,
    string $liveCommand,
    string $liveBetweenStart,
    string $liveBetweenEnd,
    string $liveName,
    ?string $detailsCommand,
    ?string $detailsBetweenStart,
    ?string $detailsBetweenEnd,
    ?string $detailsName,
    string $sportCommandPrefix,
    string $sportLabel,
    int $season,
    callable $inSeason,
    array $predictionTimes,
    string $oddsCommand,
    string $oddsName,
    ?string $playerPropsCommand = null,
    ?int $playerPropsFirstHour = null,
    ?int $playerPropsSecondHour = null,
    ?string $playerPropsName = null,
    array $preMetricJobs = [],
    bool $scheduleStandaloneOdds = true,
) use (
    $scheduleDailySeasonJob,
    $scheduleLiveScoreboardSync,
    $scheduleHalfHourlyWindowJob,
    $schedulePreModelJobs,
    $scheduleOddsSyncWindow,
    $schedulePlayerPropsWindow
) {
    $scheduleDailySeasonJob($preSyncCommand, $preSyncTime, $inSeason, $preSyncName);
    $scheduleLiveScoreboardSync($liveCommand, $liveBetweenStart, $liveBetweenEnd, $inSeason, $liveName);

    if ($detailsCommand && $detailsBetweenStart && $detailsBetweenEnd && $detailsName) {
        $scheduleHalfHourlyWindowJob(
            $detailsCommand,
            $detailsBetweenStart,
            $detailsBetweenEnd,
            $inSeason,
            $detailsName
        );
    }

    foreach ($predictionTimes as $stage => $time) {
        $scheduleDailySeasonJob(
            "{$sportCommandPrefix}:{$stage} --season={$season}",
            $time,
            fn (): bool => $inSeason()
                && ! ($stage === 'generate-predictions' && app(PredictionDeliverySource::class)->legacyWriterRetired($sportCommandPrefix))
                && ! ($sportCommandPrefix === 'cfb'
                && config('prediction_lifecycle.canonical_pipeline.cfb', false)
                && in_array($stage, ['calculate-elo', 'calculate-team-metrics', 'generate-predictions'], true)),
            "{$sportLabel}: ".Str::headline($stage)
        );
    }

    $schedulePreModelJobs($inSeason, $preMetricJobs);

    if ($scheduleStandaloneOdds) {
        $scheduleOddsSyncWindow($oddsCommand, $inSeason, $oddsName);
    }

    if ($playerPropsCommand && $playerPropsFirstHour !== null && $playerPropsSecondHour !== null && $playerPropsName) {
        $schedulePlayerPropsWindow(
            $playerPropsCommand,
            $playerPropsFirstHour,
            $playerPropsSecondHour,
            $inSeason,
            $playerPropsName
        );
    }
};

/*
|--------------------------------------------------------------------------
| Sport Pipelines
|--------------------------------------------------------------------------
*/

foreach (['nba' => $nbaInSeason, 'cbb' => $cbbInSeason, 'wcbb' => $wcbbInSeason] as $sport => $inSeason) {
    $command = "sports:ensure-basketball-predictions {$sport} --days-forward=8";
    $name = strtoupper($sport).': Ensure Pregame Prediction Coverage';
    $event = Schedule::command($command)
        ->everyFiveMinutes()
        ->when($inSeason)
        ->name($name)
        ->onOneServer()
        ->withoutOverlapping(10)
        ->runInBackground();
    $attachCommandHeartbeat($event, $command, $name);
}

// NBA
$nbaRecoveryCommand = 'sports:ensure-basketball-predictions nba --days-forward=7 --refresh-existing';
$nbaRecoveryName = 'NBA: Recover Metrics and Upcoming Predictions';
$nbaRecovery = Schedule::command($nbaRecoveryCommand)
    ->hourlyAt(17)
    ->when($nbaInSeason)
    ->name($nbaRecoveryName)
    ->onOneServer()
    ->withoutOverlapping(10);
$attachCommandHeartbeat($nbaRecovery, $nbaRecoveryCommand, $nbaRecoveryName);

$scheduleSportPipeline(
    'espn:sync-nba-games-scoreboard --sync --from-date='.now('America/Chicago')->toDateString().' --to-date='.now('America/Chicago')->addDays(7)->toDateString(),
    '01:00',
    'NBA: Sync Scoreboard (Today + 7 Days)',
    'espn:sync-nba-games-scoreboard',
    '18:00',
    '03:00',
    'NBA: Live Scoreboard Sync',
    'espn:sync-nba-game-details --lookback-days=7 --days-forward=1 --limit=50 --latest',
    '18:00',
    '03:00',
    'NBA: Sync Game Details',
    'nba',
    'NBA',
    $basketballSeasonYear,
    $nbaInSeason,
    [
        'grade-predictions' => '03:30',
        'calculate-elo' => '04:00',
        'calculate-team-metrics' => '04:30',
        'generate-predictions' => '05:00',
    ],
    'nba:sync-odds',
    'NBA: Sync Odds',
    'nba:sync-player-props',
    10,
    14,
    'NBA: Sync Player Props'
);
$scheduleDailySeasonJob(
    "nba:generate-playoff-forecast --season={$basketballSeasonYear}",
    '07:35',
    $nbaInSeason,
    'NBA: Generate Playoff Forecast'
);
$scheduleDailySeasonJob(
    'espn:sync-nba-players',
    '00:45',
    $nbaInSeason,
    'NBA: Sync Players'
);
$scheduleDailySeasonJob(
    'espn:sync-nba-game-details --refresh-existing --lookback-days=3',
    '03:15',
    $nbaInSeason,
    'NBA: Refresh Recent Game Details'
);
$scheduleOddsSyncWindow(
    "sports:sync-futures-odds --sport=nba --season={$basketballSeasonYear}",
    $nbaInSeason,
    'NBA: Sync Futures Odds'
);
$scheduleHalfHourlyWindowJob(
    'espn:sync-nba-injuries',
    '08:00',
    '23:00',
    $nbaInSeason,
    'NBA: Sync Injuries',
    'injuries',
);
$scheduleEpaLifecycle('nba', 'NBA', fn () => $basketballSeasonYear, $nbaInSeason);
$scheduleIncrementalPlayEpa('nba', 'NBA', $basketballSeasonYear, $nbaInSeason, 7);
$scheduleDailySeasonJob(
    'sports:settle-bet-decisions --sport=nba',
    '03:45',
    $nbaInSeason,
    'NBA: Settle Model Decisions'
);
$scheduleDailySeasonJob(
    'sports:record-shadow-bet-decisions --sport=nba',
    '05:15',
    $nbaInSeason,
    'NBA: Record Shadow Bet Decisions'
);
$nbaCanonicalPipelineEnabled = fn (): bool => $nbaInSeason()
    && (bool) config('prediction_lifecycle.canonical_pipeline.nba', false);
$scheduleDailySeasonJob(
    "nba:evaluate-canonical-predictions --season={$basketballSeasonYear}",
    '03:35',
    $nbaCanonicalPipelineEnabled,
    'NBA: Evaluate Canonical Predictions'
);
$scheduleDailySeasonJob(
    "nba:generate-canonical-predictions --season={$basketballSeasonYear}",
    '05:05',
    $nbaCanonicalPipelineEnabled,
    'NBA: Generate Canonical Predictions'
);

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

// MLB
$scheduleSportPipeline(
    'espn:sync-mlb-schedules --season='.$currentYear,
    '01:30',
    'MLB: Sync Schedules',
    'espn:sync-mlb-games-scoreboard',
    '13:00',
    '04:00',
    'MLB: Live Scoreboard Sync',
    'espn:sync-mlb-game-details --lookback-days=7 --days-forward=1 --limit=50 --latest',
    '16:00',
    '04:00',
    'MLB: Sync Game Details',
    'mlb',
    'MLB',
    $currentYear,
    $mlbInSeason,
    [
        'grade-predictions' => '04:30',
        'calculate-elo' => '05:00',
        'calculate-team-metrics' => '05:30',
    ],
    'mlb:sync-odds',
    'MLB: Sync Odds',
    'mlb:sync-player-props',
    11,
    16,
    'MLB: Sync Player Props',
    [
        [
            'command' => 'mlb:calculate-bullpen-ratings --season='.$currentYear.' --season-type='.config('mlb.season.types.regular').' --date='.date('Y-m-d'),
            'time' => '05:45',
            'name' => 'MLB: Calculate Bullpen Ratings',
        ],
        [
            'command' => 'mlb:sync-game-weather --season='.$currentYear.' --days-back=0 --days-forward=7 --force',
            'time' => '05:50',
            'name' => 'MLB: Sync Game Weather',
        ],
    ]
);
$scheduleDailySeasonJob(
    "mlb:generate-predictions --season={$currentYear} --days-forward=2",
    '06:00',
    fn (): bool => $mlbInSeason() && ! app(PredictionDeliverySource::class)->legacyWriterRetired('mlb'),
    'MLB: Generate Predictions',
);
$mlbCanonicalPipelineEnabled = fn (): bool => $mlbInSeason()
    && (bool) config('prediction_lifecycle.canonical_pipeline.mlb', false);
$scheduleDailySeasonJob("mlb:evaluate-canonical-predictions --season={$currentYear}", '04:55', $mlbCanonicalPipelineEnabled, 'MLB: Evaluate Canonical Predictions');
$scheduleDailySeasonJob("mlb:generate-canonical-predictions --season={$currentYear}", '06:05', $mlbCanonicalPipelineEnabled, 'MLB: Generate Canonical Predictions');
$scheduleDailySeasonJob(
    "mlb:generate-playoff-forecast --season={$currentYear}",
    '08:35',
    $mlbInSeason,
    'MLB: Generate Playoff Forecast'
);
$scheduleDailySeasonJob(
    "mlb:snapshot-bet-filter --season={$currentYear}",
    '08:40',
    $mlbInSeason,
    'MLB: Snapshot Bet Filter'
);
$mlbPreviousScoreboardDate = now(config('sports.business_timezone', config('app.timezone')))
    ->subDay()
    ->format('Ymd');
$scheduleDailySeasonJob(
    "espn:sync-mlb-games-scoreboard {$mlbPreviousScoreboardDate} --sync",
    '04:05',
    $mlbInSeason,
    'MLB: Reconcile Previous Day Scoreboard'
);
$scheduleDailySeasonJob(
    "mlb:backfill-linescores --season={$currentYear} --lookback-days=7",
    '04:10',
    $mlbInSeason,
    'MLB: Repair Missing Line Scores'
);
$mlbFinalScoreReconciliationCommand = "mlb:reconcile-final-scores --season={$currentYear} --missing-only";
$mlbFinalScoreReconciliation = Schedule::command($mlbFinalScoreReconciliationCommand)
    ->dailyAt('04:20')
    ->timezone(config('app.timezone'))
    ->when($mlbInSeason)
    ->name('MLB: Reconcile Missing Final Scores')
    ->withoutOverlapping(60)
    ->onOneServer()
    ->runInBackground();
$attachCommandHeartbeat(
    $mlbFinalScoreReconciliation,
    $mlbFinalScoreReconciliationCommand,
    'MLB: Reconcile Missing Final Scores',
);
$scheduleDailySeasonJob(
    "mlb:backtest-pick-candidates --season={$currentYear}",
    '04:40',
    $mlbInSeason,
    'MLB: Grade Pick Candidates'
);
$scheduleDailySeasonJob(
    "mlb:grade-starting-pitcher-forecasts --season={$currentYear}",
    '04:35',
    $mlbInSeason,
    'MLB: Grade Starting Pitcher Forecasts'
);
$scheduleDailySeasonJob(
    'sports:settle-bet-decisions --sport=mlb',
    '04:50',
    $mlbInSeason,
    'MLB: Settle Model Decisions'
);
$scheduleDailySeasonJob(
    'mlb:run-tabular-shadow --skip-decisions',
    '06:10',
    $mlbInSeason,
    'MLB: Run Tabular Shadow'
);
$mlbPeriodShadowGameLimit = max(1, (int) config('mlb_ml.period_models.shadow_game_limit', 30));
$scheduleDailySeasonJob(
    "mlb:run-period-shadow --skip-decisions --limit={$mlbPeriodShadowGameLimit}",
    '06:12',
    $mlbInSeason,
    'MLB: Run F3/F5 Shadow'
);
$scheduleDailySeasonJob(
    'sports:record-shadow-bet-decisions --sport=mlb',
    '06:15',
    $mlbInSeason,
    'MLB: Record Shadow Bet Decisions'
);
$mlbWeeklyTrainingCommand = 'sports:train-weekly-model-challenger mlb';
$mlbWeeklyTraining = Schedule::command($mlbWeeklyTrainingCommand)
    ->weeklyOn(1, '06:40')
    ->timezone(config('app.timezone'))
    ->when($mlbInSeason)
    ->name('MLB: Weekly Model Challenger Training')
    ->withoutOverlapping(360)
    ->onOneServer()
    ->runInBackground();
$attachCommandHeartbeat(
    $mlbWeeklyTraining,
    $mlbWeeklyTrainingCommand,
    'MLB: Weekly Model Challenger Training',
);
// New period registration has no reviewed source-proof/selection protocol.
// Retained period inference remains scheduled above; manual research is separate.

$mlbPostOddsRefreshHours = '8,12,16,20';
$mlbPostOddsRefreshJobs = [
    [
        'command' => 'mlb:sync-inning-odds --days='.config('mlb.picks.inning_odds.days_ahead', 1),
        'minute' => 10,
        'name' => 'MLB: Sync Inning Odds',
    ],
    [
        'command' => "mlb:generate-predictions --season={$currentYear} --days-forward=2",
        'minute' => 30,
        'name' => 'MLB: Refresh Predictions After Odds Sync',
    ],
    [
        'command' => "mlb:generate-daily-picks --today --season={$currentYear}",
        'minute' => 35,
        'name' => 'MLB: Refresh Daily Picks After Odds Sync',
    ],
    [
        'command' => 'mlb:run-tabular-shadow --skip-decisions',
        'minute' => 50,
        'name' => 'MLB: Refresh Tabular Shadow After Odds Sync',
    ],
    [
        'command' => "mlb:run-period-shadow --skip-decisions --limit={$mlbPeriodShadowGameLimit}",
        'minute' => 55,
        'name' => 'MLB: Refresh F3/F5 Shadow After Odds Sync',
    ],
    [
        'command' => 'sports:record-shadow-bet-decisions --sport=mlb',
        'minute' => 58,
        'name' => 'MLB: Record Refreshed Shadow Decisions',
    ],
];

foreach ($mlbPostOddsRefreshJobs as $job) {
    $event = Schedule::command($job['command'])
        ->cron("{$job['minute']} {$mlbPostOddsRefreshHours} * * *")
        ->when($mlbInSeason)
        ->name($job['name'])
        ->onOneServer()
        ->withoutOverlapping()
        ->runInBackground();

    $attachCommandHeartbeat($event, $job['command'], $job['name']);
}

$mlbDailyPicksCommand = "mlb:generate-daily-picks --today --season={$currentYear}";
$mlbDailyPicksEvent = Schedule::command($mlbDailyPicksCommand)
    ->hourlyAt(20)
    ->between('08:00', '23:30')
    ->when($mlbInSeason)
    ->name('MLB: Generate Daily Picks')
    ->onOneServer()
    ->withoutOverlapping()
    ->runInBackground();
$attachCommandHeartbeat($mlbDailyPicksEvent, $mlbDailyPicksCommand, 'MLB: Generate Daily Picks');

$operationsSentinelSchedules = [
    ['sport' => 'wnba', 'label' => 'WNBA', 'season' => $currentYear, 'time' => '02:25', 'in_season' => $wnbaInSeason],
    ['sport' => 'cfb', 'label' => 'CFB', 'season' => $fallSeasonYear, 'time' => '04:50', 'in_season' => $cfbInSeason],
    ['sport' => 'wcbb', 'label' => 'WCBB', 'season' => $basketballSeasonYear, 'time' => '05:45', 'in_season' => $wcbbInSeason],
    ['sport' => 'nba', 'label' => 'NBA', 'season' => $basketballSeasonYear, 'time' => '06:45', 'in_season' => $nbaInSeason],
    ['sport' => 'mlb', 'label' => 'MLB', 'season' => $currentYear, 'time' => '07:45', 'in_season' => $mlbInSeason],
    ['sport' => 'cbb', 'label' => 'CBB', 'season' => $basketballSeasonYear, 'time' => '09:15', 'in_season' => $cbbInSeason],
    ['sport' => 'nfl', 'label' => 'NFL', 'season' => $fallSeasonYear, 'time' => '10:25', 'in_season' => $nflInSeason],
];

foreach ($operationsSentinelSchedules as $sentinelSchedule) {
    $scheduleDailySeasonJob(
        "sports:operations-sentinel --sport={$sentinelSchedule['sport']} --season={$sentinelSchedule['season']} --validate-only --skip-ai-review",
        $sentinelSchedule['time'],
        $sentinelSchedule['in_season'],
        "{$sentinelSchedule['label']}: Operations Sentinel"
    );
}
// Recover an interrupted daily audit and keep the CFB dashboard current during the day.
$cfbHealthRecoveryCommand = 'healthcheck:validate-data --sport=cfb --if-stale=120 --skip-ai-summary --skip-alerts --report-only';
$cfbHealthRecoveryEvent = Schedule::command($cfbHealthRecoveryCommand)
    ->hourlyAt(55)->timezone('America/Chicago')->when($cfbInSeason)
    ->withoutOverlapping(30)->onOneServer()->runInBackground()
    ->name('CFB: Recover Stale Health Checks');
$attachCommandHeartbeat($cfbHealthRecoveryEvent, $cfbHealthRecoveryCommand, 'CFB: Recover Stale Health Checks');
$scheduleDailySeasonJob(
    "sports:ai-daily-predictions --sport=mlb --season={$currentYear}",
    '09:05',
    $mlbInSeason,
    'MLB: AI Daily Prediction Analysis'
);
$scheduleOddsSyncWindow(
    "sports:sync-futures-odds --sport=mlb --season={$currentYear}",
    $mlbInSeason,
    'MLB: Sync Futures Odds'
);
$scheduleHalfHourlyWindowJob(
    'espn:sync-mlb-injuries',
    '08:00',
    '23:00',
    $mlbInSeason,
    'MLB: Sync Injuries',
    'injuries',
);
$scheduleHalfHourlyWindowJob(
    'mlb:refresh-probable-pitchers --days-ahead=2',
    '06:00',
    '23:00',
    $mlbInSeason,
    'MLB: Refresh Probable Pitchers',
    'probable_pitchers',
);

// WNBA
$scheduleSportPipeline(
    'espn:sync-wnba-games-scoreboard --from-date='.date('Y-m-d').' --to-date='.date('Y-m-d', strtotime('+7 days')),
    '01:00',
    'WNBA: Sync Scoreboard (Today + 7 Days)',
    'espn:sync-wnba-games-scoreboard',
    '19:00',
    '23:00',
    'WNBA: Live Scoreboard Sync',
    'espn:sync-wnba-game-details --lookback-days=7 --days-forward=1 --limit=50 --latest',
    '19:00',
    '23:00',
    'WNBA: Sync Game Details',
    'wnba',
    'WNBA',
    $currentYear,
    $wnbaInSeason,
    [
        'grade-predictions' => '00:00',
        'calculate-elo' => '00:30',
        'calculate-team-metrics' => '01:30',
        'generate-predictions' => '02:00',
    ],
    'wnba:sync-odds',
    'WNBA: Sync Odds',
    'wnba:sync-player-props',
    10,
    15,
    'WNBA: Sync Player Props'
);
$scheduleDailySeasonJob(
    "sports:ai-daily-predictions --sport=wnba --season={$currentYear}",
    '03:25',
    $wnbaInSeason,
    'WNBA: AI Daily Prediction Analysis'
);
$scheduleHalfHourlyWindowJob(
    'espn:sync-wnba-injuries',
    '08:00',
    '23:00',
    $wnbaInSeason,
    'WNBA: Sync Injuries',
    'injuries',
);
$wnbaCanonicalPipelineEnabled = fn (): bool => $wnbaInSeason()
    && (bool) config('prediction_lifecycle.canonical_pipeline.wnba', false);
$scheduleDailySeasonJob(
    "wnba:evaluate-canonical-predictions --season={$currentYear}",
    '00:05',
    $wnbaCanonicalPipelineEnabled,
    'WNBA: Evaluate Canonical Predictions'
);
$scheduleDailySeasonJob(
    "wnba:generate-canonical-predictions --season={$currentYear}",
    '02:05',
    $wnbaCanonicalPipelineEnabled,
    'WNBA: Generate Canonical Predictions'
);

// NFL
$scheduleSportPipeline(
    'espn:sync-nfl-current --skip-teams',
    '08:00',
    'NFL: Sync Current Week',
    'espn:sync-nfl-games-scoreboard',
    '06:00',
    '02:00',
    'NFL: Live Scoreboard Sync',
    'espn:sync-nfl-game-details --lookback-days=14 --days-forward=1 --limit=50 --latest',
    '06:00',
    '02:00',
    'NFL: Sync Game Details',
    'nfl',
    'NFL',
    $fallSeasonYear,
    $nflInSeason,
    [
        'grade-predictions' => '08:30',
        'calculate-elo' => '09:00',
        'calculate-team-metrics' => '09:30',
    ],
    'nfl:sync-odds',
    'NFL: Sync Odds',
    scheduleStandaloneOdds: false,
);
// Daily provider fetch; NFL prop freshness is evaluated against a 24-hour window.
$scheduleDailySeasonJob("nfl:sync-matchup-rosters --season={$fallSeasonYear}", '08:00', $nflInSeason, 'NFL: Sync Matchup Roster Identities');
$scheduleDailySeasonJob("nfl:sync-nflverse-pbp --season={$fallSeasonYear}", '08:05', $nflInSeason, 'NFL: Sync Matchup Play-by-Play');
$scheduleDailySeasonJob("nfl:sync-matchup-tracking --season={$fallSeasonYear}", '08:13', $nflInSeason, 'NFL: Sync Matchup Tracking');
$scheduleDailySeasonJob("nfl:sync-matchup-win-rates --season={$fallSeasonYear}", '08:14', $nflInSeason, 'NFL: Sync Matchup Win Rates');
$scheduleDailySeasonJob("nfl:sync-matchup-pressure --season={$fallSeasonYear}", '08:11', $nflInSeason, 'NFL: Sync Matchup Pressure');
$scheduleDailySeasonJob("nfl:sync-matchup-charting --season={$fallSeasonYear}", '08:10', $nflInSeason, 'NFL: Sync Matchup Charting');
$scheduleDailySeasonJob("nfl:sync-matchup-schedule --season={$fallSeasonYear}", '08:12', $nflInSeason, 'NFL: Sync Matchup Schedule Evidence');
$scheduleDailySeasonJob("nfl:sync-game-quarterbacks --season={$fallSeasonYear} --apply", '08:15', $nflInSeason, 'NFL: Sync Confirmed Game Quarterbacks');
$nflPlayerPropsCommand = 'nfl:sync-player-props';
$nflPlayerPropsEvent = Schedule::command($nflPlayerPropsCommand)
    ->dailyAt('10:10')
    ->when($nflInSeason)
    ->name('NFL: Sync Player Props')
    ->onOneServer()
    ->withoutOverlapping(120)
    ->runInBackground();
$attachCommandHeartbeat($nflPlayerPropsEvent, $nflPlayerPropsCommand, 'NFL: Sync Player Props');
$nflPregamePipelineCommand = "nfl:run-pregame-pipeline --season={$fallSeasonYear} --days-forward=8";
// One owner for NFL prices: five checks daily, independent of model generation.
// The provider cache coalesces other callers; stored lines expire after 36 hours.
$nflResearchOddsCommand = 'nfl:sync-odds --days=8';
$nflResearchOddsEvent = Schedule::command($nflResearchOddsCommand)
    ->cron('10 6,10,14,18,22 * * *')
    ->when($nflInSeason)
    ->name('NFL: Research Market Refresh')
    ->onOneServer()
    ->withoutOverlapping(10);
$attachCommandHeartbeat($nflResearchOddsEvent, $nflResearchOddsCommand, 'NFL: Research Market Refresh');
$nflPregamePipelineEvent = Schedule::command($nflPregamePipelineCommand)
    ->cron('20 6-23 * * *')
    ->when($nflInSeason)
    ->when(fn (): bool => in_array(now()->hour, [10, 12, 16, 20], true)
        || Game::query()
            ->where('season', $fallSeasonYear)
            ->whereIn('season_type', NflPregameHorizon::seasonTypes())
            ->whereIn('status', ['STATUS_SCHEDULED', 'STATUS_DELAYED'])
            ->whereHas('sportEvent', fn ($query) => $query->whereBetween('starts_at', [now(), now()->addDay()]))
            ->exists())
    ->name('NFL: Pregame Pipeline')
    ->onOneServer()
    ->withoutOverlapping(120);
$attachCommandHeartbeat(
    $nflPregamePipelineEvent,
    $nflPregamePipelineCommand,
    'NFL: Pregame Pipeline',
);
$nflPropProbabilityEnabled = fn (): bool => $nflInSeason() && (bool) config('nfl.props.probability_experiment_enabled', true);
$nflProbabilityCapture = "nfl:prop-probability-experiment capture --season={$fallSeasonYear}";
$nflProbabilityEvent = Schedule::command($nflProbabilityCapture)
    ->cron('25,55 8-23 * * *')->when($nflPropProbabilityEnabled)
    ->name('NFL: Capture Prop Probabilities')->onOneServer()->withoutOverlapping(30);
$attachCommandHeartbeat($nflProbabilityEvent, $nflProbabilityCapture, 'NFL: Capture Prop Probabilities');
$scheduleDailySeasonJob("nfl:prop-probability-experiment grade --season={$fallSeasonYear}", '09:05', $nflPropProbabilityEnabled, 'NFL: Grade Prop Probabilities');
$scheduleDailySeasonJob("nfl:prop-probability-experiment report --season={$fallSeasonYear}", '09:15', $nflPropProbabilityEnabled, 'NFL: Report Prop Probabilities')
    ->appendOutputTo(storage_path('logs/nfl-prop-probabilities.log'));
$nflPropShadowEnabled = fn (): bool => $nflInSeason() && (bool) config('nfl.props.shadow.enabled', false);
$nflPropShadowCommand = "nfl:snapshot-prop-shadow --season={$fallSeasonYear}";
$nflPropShadowEvent = Schedule::command($nflPropShadowCommand)
    ->cron('15,45 8-23 * * *')->when($nflPropShadowEnabled)
    ->name('NFL: Snapshot Prop Shadow')->onOneServer()->withoutOverlapping(30);
$attachCommandHeartbeat($nflPropShadowEvent, $nflPropShadowCommand, 'NFL: Snapshot Prop Shadow');
$scheduleDailySeasonJob("nfl:grade-prop-shadow --season={$fallSeasonYear}", '08:45', $nflPropShadowEnabled, 'NFL: Grade Prop Shadow');
$scheduleDailySeasonJob("nfl:report-prop-shadow --season={$fallSeasonYear}", '08:55', $nflPropShadowEnabled, 'NFL: Report Prop Shadow')
    ->mondays()->appendOutputTo(storage_path('logs/nfl-prop-shadow.log'));
$nflCanonicalPipelineEnabled = fn (): bool => $nflInSeason()
    && (bool) config('prediction_lifecycle.canonical_pipeline.nfl', false);
$scheduleDailySeasonJob("nfl:grade-player-props --season={$fallSeasonYear}", '08:40', $nflInSeason, 'NFL: Grade Player Props');
$scheduleDailySeasonJob("nfl:evaluate-canonical-predictions --season={$fallSeasonYear}", '08:35', $nflCanonicalPipelineEnabled, 'NFL: Evaluate Canonical Predictions');
$scheduleDailySeasonJob("nfl:validate-spread-models --from-season=2021 --to-season={$fallSeasonYear} --json", '08:50', $nflInSeason, 'NFL: Validate Frozen Spread History')
    ->appendOutputTo(storage_path('logs/nfl-spread-validation.log'));
$nflCanonicalLifecycleMutex = 'nfl-canonical-generation-readiness';
$nflPregamePipelineEvent->createMutexNameUsing($nflCanonicalLifecycleMutex);
$nflCanonicalReadinessEvent = $scheduleDailySeasonJob(
    "nfl:report-canonical-cutover-readiness --season={$fallSeasonYear} --days-forward=8 --fail-on-not-ready",
    '10:50',
    $nflInSeason,
    'NFL: Canonical Cutover Readiness Sentinel',
    false,
);
$nflCanonicalReadinessEvent->createMutexNameUsing($nflCanonicalLifecycleMutex);
$scheduleWeeklySeasonJob(
    'espn:sync-nfl-teams',
    3,
    '00:40',
    $nflInSeason,
    'NFL: Refresh Teams Weekly',
);
$scheduleDailySeasonJob(
    "espn:sync-nfl-depth-charts --season={$fallSeasonYear} --sync",
    '07:45',
    $nflDepthChartSeason,
    'NFL: Sync Depth Charts'
);
$nflPregameMetadataCommand = "espn:sync-nfl-pregame-metadata --season={$fallSeasonYear} --days-forward=8 --limit=32";
$nflPregameMetadataEvent = Schedule::command($nflPregameMetadataCommand)
    ->cron('55 5,9,13,17,21 * * *')
    ->when($nflInSeason)
    ->name('NFL: Sync Pregame Metadata')
    ->onOneServer()
    ->withoutOverlapping(30)
    ->runInBackground();
$attachCommandHeartbeat($nflPregameMetadataEvent, $nflPregameMetadataCommand, 'NFL: Sync Pregame Metadata');

$nflWeatherCommand = "nfl:sync-game-weather --season={$fallSeasonYear} --days-back=0 --days-forward=8 --force";
$nflWeatherEvent = Schedule::command($nflWeatherCommand)
    ->cron('5 6,10,14,18,22 * * *')
    ->when($nflInSeason)
    ->name('NFL: Sync Game Weather')
    ->onOneServer()
    ->withoutOverlapping(60);
$attachCommandHeartbeat($nflWeatherEvent, $nflWeatherCommand, 'NFL: Sync Game Weather');
$scheduleHalfHourlyWindowJob(
    'espn:sync-nfl-injuries',
    '08:00',
    '23:00',
    $nflInSeason,
    'NFL: Sync Injuries',
    'injuries',
);
$nflGameContextResearchCommand = "nfl:research-game-context --season={$fallSeasonYear} --days-forward=7 --limit=4 --retry-rate-limit=2 --retry-rate-limit-delay=30";
$nflGameContextResearchEvent = Schedule::command($nflGameContextResearchCommand)
    ->cron('35 8,11,14,17,20 * * *')
    ->when(fn () => $nflInSeason() && ! config('nfl_research.enabled'))
    ->name('NFL: Research Sourced Game Context')
    ->onOneServer()
    ->withoutOverlapping(60)
    ->runInBackground();
$attachCommandHeartbeat(
    $nflGameContextResearchEvent,
    $nflGameContextResearchCommand,
    'NFL: Research Sourced Game Context',
);
$nflContextAwareAnalysisCommand = "sports:ai-daily-predictions --sport=nfl --season={$fallSeasonYear} --days-forward=7 --limit=4 --retry-rate-limit=2 --retry-rate-limit-delay=30";
$nflContextAwareAnalysisEvent = Schedule::command($nflContextAwareAnalysisCommand)
    ->cron('50 8,11,14,17,20 * * *')
    ->when($nflInSeason)
    ->name('NFL: Context-Aware AI Prediction Analysis')
    ->onOneServer()
    ->withoutOverlapping(60)
    ->runInBackground();
$attachCommandHeartbeat(
    $nflContextAwareAnalysisEvent,
    $nflContextAwareAnalysisCommand,
    'NFL: Context-Aware AI Prediction Analysis',
);
$scheduleOddsSyncWindow(
    "sports:sync-futures-odds --sport=nfl --season={$fallSeasonYear}",
    $nflInSeason,
    'NFL: Sync Futures Odds'
);
if (! config('nfl.predictions.true_epa.custom_epa_quarantined', true)) {
    $scheduleEpaLifecycle('nfl', 'NFL', fn () => $fallSeasonYear, $nflInSeason);
    $scheduleIncrementalPlayEpa('nfl', 'NFL', $fallSeasonYear, $nflInSeason, 28);
}
$scheduleDailySeasonJob(
    'sports:settle-bet-decisions --sport=nfl',
    '08:45',
    $nflInSeason,
    'NFL: Settle Model Decisions'
);
// Cache scheduler mutexes are advisory; persistent SQL capacity owns actual private execution.
$nflPrivateShadowCommand = 'nfl:collect-private-shadow --limit=3';
$nflPrivateShadowEvent = Schedule::command($nflPrivateShadowCommand)->everyFiveMinutes()
    ->when(fn (): bool => (bool) config('nfl_ml.private_shadow.enabled', false))
    ->name('NFL: Collect Private Canonical Shadow')->onOneServer()->withoutOverlapping(10);
$attachCommandHeartbeat($nflPrivateShadowEvent, $nflPrivateShadowCommand, 'NFL: Collect Private Canonical Shadow');

$nflEvidenceCaptureCommand = "nfl:materialize-signal-observations --capture-evidence --season={$fallSeasonYear} --limit=16";
$nflEvidenceCaptureEvent = Schedule::command($nflEvidenceCaptureCommand)
    ->cron('35 6-23 * * *')->when($nflInSeason)
    ->name('NFL: Freeze Matchup Evidence')->onOneServer()->withoutOverlapping(15);
$attachCommandHeartbeat($nflEvidenceCaptureEvent, $nflEvidenceCaptureCommand, 'NFL: Freeze Matchup Evidence');

$nflSignalGradingCommand = "nfl:grade-signal-observations --season={$fallSeasonYear} --limit=1000 --batch-size=250";
$nflSignalGradingEvent = Schedule::command($nflSignalGradingCommand)
    // A Sunday slate can produce over 27,000 observations. Keep batches small
    // without stretching a normal slate into more than a day of grading lag.
    ->cron('5,20,35,50 * * * *')
    ->when($nflInSeason)
    ->name('NFL: Grade Signal Observations')
    ->onOneServer()
    ->withoutOverlapping(30);
$attachCommandHeartbeat($nflSignalGradingEvent, $nflSignalGradingCommand, 'NFL: Grade Signal Observations');
$scheduleDailySeasonJob(
    'sports:record-shadow-bet-decisions --sport=nfl',
    '10:15',
    $nflInSeason,
    'NFL: Record Shadow Bet Decisions'
);
$scheduleDailySeasonJob(
    "nfl:materialize-signal-observations --season={$fallSeasonYear}",
    '10:25',
    $nflInSeason,
    'NFL: Materialize Signal Observations'
);
$scheduleWeeklySeasonJob(
    "nfl:report-signal-grades --from-season=2009 --to-season={$fallSeasonYear} --limit=100",
    2,
    '11:25',
    $nflInSeason,
    'NFL: Weekly Signal Grade Report'
);
$scheduleWeeklySeasonJob(
    "nfl:readiness-pass --from-season=2021 --to-season={$fallSeasonYear} --current-season={$fallSeasonYear} --skip-backfill --reason-code-max-size=1 --spread-backtest-limit=2500",
    2,
    '11:35',
    $nflInSeason,
    'NFL: Weekly Readiness Pass'
);
$nflWeeklyTrainingCommand = 'sports:train-weekly-model-challenger nfl';
$nflWeeklyTraining = Schedule::command($nflWeeklyTrainingCommand)
    ->weeklyOn(2, '12:40')
    ->timezone(config('app.timezone'))
    ->when($nflInSeason)
    ->name('NFL: Weekly Model Challenger Training')
    ->withoutOverlapping(360)
    ->onOneServer()
    ->runInBackground();
$attachCommandHeartbeat(
    $nflWeeklyTraining,
    $nflWeeklyTrainingCommand,
    'NFL: Weekly Model Challenger Training',
);

// CFB
$scheduleSportPipeline(
    'espn:sync-cfb-current --skip-teams',
    '03:25',
    'CFB: Sync Current Week',
    'espn:sync-cfb-games-scoreboard',
    '10:00',
    '02:00',
    'CFB: Live Scoreboard Sync',
    'espn:sync-cfb-game-details --lookback-days=7 --days-forward=1 --limit=50 --latest',
    '14:00',
    '02:00',
    'CFB: Sync Game Details',
    'cfb',
    'CFB',
    $fallSeasonYear,
    $cfbInSeason,
    [
        'grade-predictions' => '03:00',
        'calculate-elo' => '03:30',
        'calculate-team-metrics' => '04:00',
        'generate-predictions' => '04:30',
    ],
    'cfb:sync-odds',
    'CFB: Sync Odds',
    null,
    null,
    null,
    null,
    [
        [
            'command' => "cfb:import-fpi --season={$fallSeasonYear} --week={$cfbCurrentRegularSeasonWeek}",
            'time' => '03:45',
            'name' => 'CFB: Import FPI',
        ],
    ]
);
$cfbCanonicalPipelineEnabled = fn (): bool => $cfbInSeason()
    && (bool) config('prediction_lifecycle.canonical_pipeline.cfb', false);
$scheduleDailySeasonJob("cfb:evaluate-canonical-predictions --season={$fallSeasonYear}", '03:05', $cfbCanonicalPipelineEnabled, 'CFB: Evaluate Canonical Predictions');
$scheduleDailySeasonJob('sports:settle-bet-decisions --sport=cfb --regrade-cfb', '03:10', $cfbCanonicalPipelineEnabled, 'CFB: Settle Model Decisions');
$scheduleDailySeasonJob("cfb:report-frozen-decisions --season={$fallSeasonYear}", '03:15', $cfbCanonicalPipelineEnabled, 'CFB: Audit Frozen Bet Decisions')
    ->appendOutputTo(storage_path('logs/cfb-frozen-decisions.log'));
$scheduleDailySeasonJob("cfb:compare-frozen-baselines --season={$fallSeasonYear}", '03:20', $cfbCanonicalPipelineEnabled, 'CFB: Compare Frozen Spread Baselines')
    ->appendOutputTo(storage_path('logs/cfb-frozen-baselines.log'));
$scheduleDailySeasonJob("cfb:report-signal-contributions --season={$fallSeasonYear}", '03:25', $cfbCanonicalPipelineEnabled, 'CFB: Grade Frozen Signal Contributions')
    ->appendOutputTo(storage_path('logs/cfb-signal-contributions.log'));
$scheduleDailySeasonJob('cfb:train-football-signals --queued', '03:15', $cfbCanonicalPipelineEnabled, 'CFB: Train Historical Football Signals')
    ->appendOutputTo(storage_path('logs/cfb-football-signal-training.log'));
$cfbSignalRecoveryCommand = 'cfb:train-football-signals --if-missing --queued';
$cfbSignalRecoveryEvent = Schedule::command($cfbSignalRecoveryCommand)
    ->hourlyAt(5)->timezone('America/Chicago')->between('06:00', '23:00')
    ->when($cfbCanonicalPipelineEnabled)->withoutOverlapping(120)->onOneServer()->runInBackground()
    ->appendOutputTo(storage_path('logs/cfb-football-signal-training.log'))
    ->name('CFB: Recover Missing Signal Training Evidence');
$attachCommandHeartbeat($cfbSignalRecoveryEvent, $cfbSignalRecoveryCommand, 'CFB: Recover Missing Signal Training Evidence');

$scheduleDailySeasonJob("cfb:report-football-signals --season={$fallSeasonYear}", '03:30', $cfbCanonicalPipelineEnabled, 'CFB: Audit Football Signal Rules')
    ->appendOutputTo(storage_path('logs/cfb-football-signals.log'));
$scheduleDailySeasonJob('cfb:train-frozen-moneyline-calibration', '03:35', $cfbCanonicalPipelineEnabled, 'CFB: Reassess Frozen Moneyline Calibration')
    ->appendOutputTo(storage_path('logs/cfb-moneyline-calibration.log'));
$cfbSpreadCandidateCommand = 'cfb:train-spread-calibration --release-version='.
    CfbCalculationReleaseDefinition::SEMANTIC_VERSION;
$cfbSpreadCandidateEvent = Schedule::command($cfbSpreadCandidateCommand)->weeklyOn(2, '02:10')
    ->when($cfbCanonicalPipelineEnabled)->withoutOverlapping(180)->onOneServer()->runInBackground()
    ->appendOutputTo(storage_path('logs/cfb-spread-calibration.log'))->name('CFB: Evaluate Spread Calibration Challenger');
$attachCommandHeartbeat($cfbSpreadCandidateEvent, $cfbSpreadCandidateCommand, 'CFB: Evaluate Spread Calibration Challenger');
$scheduleDailySeasonJob("cfb:review-model-candidates --season={$fallSeasonYear}", '03:40', $cfbCanonicalPipelineEnabled, 'CFB: Review Paired Forecast Candidates')
    ->appendOutputTo(storage_path('logs/cfb-model-candidates.log'));
$scheduleDailySeasonJob("cfb:run-pregame-pipeline --season={$fallSeasonYear} --days-forward=8 --resume --queued --heartbeat-name='CFB: Generate Canonical Predictions'", '04:35', $cfbCanonicalPipelineEnabled, 'CFB: Generate Canonical Predictions');
$cfbPregamePipelineCommand = "cfb:run-pregame-pipeline --season={$fallSeasonYear} --days-forward=8 --resume --queued --heartbeat-name='CFB: Refresh Pregame Inputs and Forecasts'";
$cfbPregamePipelineEvent = Schedule::command($cfbPregamePipelineCommand)
    ->hourlyAt(45)
    ->between('08:00', '23:00')
    ->when($cfbCanonicalPipelineEnabled)
    ->withoutOverlapping(60)
    ->onOneServer()
    ->runInBackground()
    ->name('CFB: Refresh Pregame Inputs and Forecasts');
$attachCommandHeartbeat($cfbPregamePipelineEvent, $cfbPregamePipelineCommand, 'CFB: Refresh Pregame Inputs and Forecasts');
$cfbForecastCoverageCommand = "cfb:check-forecast-coverage --season={$fallSeasonYear} --days-forward=8 --max-age-hours=6 --notify";
$cfbForecastCoverageEvent = Schedule::command($cfbForecastCoverageCommand)
    ->hourlyAt(20)->timezone('America/Chicago')->when($cfbCanonicalPipelineEnabled)
    ->withoutOverlapping(30)->onOneServer()->runInBackground()
    ->name('CFB: Monitor Forecast Coverage');
$attachCommandHeartbeat($cfbForecastCoverageEvent, $cfbForecastCoverageCommand, 'CFB: Monitor Forecast Coverage');

$scheduleWeeklySeasonJob(
    'espn:sync-cfb-teams',
    3,
    '00:10',
    $cfbInSeason,
    'CFB: Refresh Teams Weekly',
);
$scheduleDailySeasonJob("cfb:record-moneyline-calibration-shadow --season={$fallSeasonYear}", '08:10', $cfbCanonicalPipelineEnabled, 'CFB: Record Moneyline Calibration Shadow');
$scheduleDailySeasonJob('sports:record-shadow-bet-decisions --sport=cfb', '08:15', $cfbCanonicalPipelineEnabled, 'CFB: Record Shadow Bet Decisions');
$scheduleHalfHourlyWindowJob(
    'espn:sync-cfb-injuries',
    '08:00',
    '23:00',
    $cfbInSeason,
    'CFB: Sync Injuries',
    'injuries',
);
$scheduleIncrementalPlayEpa('cfb', 'CFB', $fallSeasonYear, $cfbInSeason, 27);

/*
|--------------------------------------------------------------------------
| Maintenance
|--------------------------------------------------------------------------
*/

$infrastructureHealthCommand = 'infrastructure:health';
$infrastructureHealthEvent = Schedule::command($infrastructureHealthCommand)
    ->hourlyAt(47)
    ->name('Infrastructure: Health Check')
    ->onOneServer()
    ->withoutOverlapping(10);
$attachCommandHeartbeat(
    $infrastructureHealthEvent,
    $infrastructureHealthCommand,
    'Infrastructure: Health Check',
);

$pruneStaleCacheTagsCommand = 'cache:prune-stale-tags';
$pruneStaleCacheTagsEvent = Schedule::command($pruneStaleCacheTagsCommand)
    ->dailyAt('03:15')
    ->name('Cache: Prune Stale Tags')
    ->onOneServer()
    ->withoutOverlapping(30);
$attachCommandHeartbeat(
    $pruneStaleCacheTagsEvent,
    $pruneStaleCacheTagsCommand,
    'Cache: Prune Stale Tags',
);

$reconcileStaleAiCommand = 'ai:reconcile-stale-generations --minutes=15 --limit=500';
$reconcileStaleAiEvent = Schedule::command($reconcileStaleAiCommand)
    ->hourlyAt(42)
    ->name('Maintenance: Reconcile Stale AI Generations')
    ->onOneServer()
    ->withoutOverlapping(10);
$attachCommandHeartbeat(
    $reconcileStaleAiEvent,
    $reconcileStaleAiCommand,
    'Maintenance: Reconcile Stale AI Generations',
);

$pruneFailedJobsEvent = Schedule::command('queue:prune-failed --hours=168')
    ->dailyAt('03:20')
    ->name('Queue: Prune Failed Jobs')
    ->onOneServer()
    ->withoutOverlapping()
    ->runInBackground();
$attachCommandHeartbeat($pruneFailedJobsEvent, 'queue:prune-failed --hours=168', 'Queue: Prune Failed Jobs');

$pruneCommandHeartbeatsCommand = 'model:prune --model='.escapeshellarg(CommandHeartbeat::class);
$pruneCommandHeartbeatsEvent = Schedule::command($pruneCommandHeartbeatsCommand)
    ->dailyAt('03:25')
    ->name('Maintenance: Prune Command Heartbeats')
    ->onOneServer()
    ->withoutOverlapping()
    ->runInBackground();
$attachCommandHeartbeat(
    $pruneCommandHeartbeatsEvent,
    $pruneCommandHeartbeatsCommand,
    'Maintenance: Prune Command Heartbeats',
);

$pruneApiIdempotencyKeysCommand = 'model:prune --model='.escapeshellarg(ApiIdempotencyKey::class);
$pruneApiIdempotencyKeysEvent = Schedule::command($pruneApiIdempotencyKeysCommand)
    ->dailyAt('03:30')
    ->name('Maintenance: Prune API Idempotency Keys')
    ->onOneServer()
    ->withoutOverlapping()
    ->runInBackground();
$attachCommandHeartbeat(
    $pruneApiIdempotencyKeysEvent,
    $pruneApiIdempotencyKeysCommand,
    'Maintenance: Prune API Idempotency Keys',
);

$scheduleEveryMinuteJob(
    'alerts:send-daily-digests',
    'Alerts: Send Daily Digests',
    fn () => (bool) config('alerts.daily_digest.enabled', true)
);

$adminEmailReportEvent = Schedule::command('alerts:send-admin-email-report')
    ->dailyAt((string) config('alerts.admin_report.daily_time', '07:30'))
    ->when(fn () => (bool) config('alerts.admin_report.enabled', true))
    ->name('Alerts: Send Admin Email Report')
    ->onOneServer()
    ->withoutOverlapping()
    ->runInBackground();
$attachCommandHeartbeat($adminEmailReportEvent, 'alerts:send-admin-email-report', 'Alerts: Send Admin Email Report');

// College football prop refresh includes January playoff games; the command scores after import.
$cfbPlayerPropsCommand = 'cfb:sync-player-props --prepare --queued';
$cfbPlayerPropsEvent = Schedule::command($cfbPlayerPropsCommand)
    ->hourlyAt(15)
    ->timezone('America/Chicago')
    ->between('07:00', '23:00')
    ->when($cfbInSeason)
    ->withoutOverlapping(60)
    ->onOneServer()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/cfb-player-props.log'))
    ->name('CFB: Sync and Analyze Player Props');
$attachCommandHeartbeat($cfbPlayerPropsEvent, $cfbPlayerPropsCommand, 'CFB: Sync and Analyze Player Props');

// Independent report still publishes coverage gaps when the refresh fails.
$cfbDailyBoardEvent = Schedule::command('cfb:daily-board')
    ->hourlyAt(35)->timezone('America/Chicago')->between('07:00', '23:00')
    ->when($cfbInSeason)->withoutOverlapping(30)->onOneServer()->runInBackground()
    ->appendOutputTo(storage_path('logs/cfb-daily-board.log'))
    ->name('CFB: Publish Daily Forecast and Player Prop Board');
$attachCommandHeartbeat($cfbDailyBoardEvent, 'cfb:daily-board', 'CFB: Publish Daily Forecast and Player Prop Board');
$scheduleDailySeasonJob("cfb:grade-player-props --season={$fallSeasonYear}", '08:40', $cfbInSeason, 'CFB: Grade Player Props');

$cfbLiveBettingEvent = Schedule::command('cfb:sync-live-betting')
    ->everyTwoMinutes()
    ->when($cfbInSeason)
    ->withoutOverlapping(10)
    ->onOneServer()
    ->runInBackground()
    ->name('CFB: Capture Live Betting Snapshots');
$attachCommandHeartbeat($cfbLiveBettingEvent, 'cfb:sync-live-betting', 'CFB: Capture Live Betting Snapshots');

// Official evidence ingestion and immutable research revisions are separate from canonical predictions.
$nflResearchIngestionCommand = 'nfl:research-pipeline --days-forward=7 --limit=8 --ingest-only';
$nflResearchIngestionEvent = Schedule::command($nflResearchIngestionCommand)
    ->everyFifteenMinutes()
    ->when(fn () => $nflInSeason() && config('nfl_research.enabled'))
    ->name('NFL: Ingest Research Evidence')
    ->onOneServer()
    ->withoutOverlapping(20)
    ->runInBackground();
$attachCommandHeartbeat(
    $nflResearchIngestionEvent,
    $nflResearchIngestionCommand,
    'NFL: Ingest Research Evidence',
);

$nflResearchRevisionCommand = 'nfl:research-pipeline --days-forward=7 --no-ingest --limit=4';
$nflResearchRevisionEvent = Schedule::command($nflResearchRevisionCommand)
    ->cron('7,22,37,52 * * * *')
    ->when(fn () => $nflInSeason() && config('nfl_research.enabled'))
    ->name('NFL: Build Research Revisions')
    ->onOneServer()
    ->withoutOverlapping(55)
    ->runInBackground();
$attachCommandHeartbeat(
    $nflResearchRevisionEvent,
    $nflResearchRevisionCommand,
    'NFL: Build Research Revisions',
);

$nflResearchReadinessCommand = 'nfl:research-readiness --days-forward=2';
$nflResearchReadinessEvent = Schedule::command($nflResearchReadinessCommand)
    ->cron('5,35 * * * *')
    ->when($nflInSeason)
    ->name('NFL: Research Readiness')
    ->onOneServer()
    ->withoutOverlapping(10);
$attachCommandHeartbeat($nflResearchReadinessEvent, $nflResearchReadinessCommand, 'NFL: Research Readiness');

$nflResearchGradingCommand = 'nfl:research-pipeline --grade --grade-limit=250 --grade-batch-size=50 --grade-retry-after-minutes=55';
$nflResearchGradingEvent = Schedule::command($nflResearchGradingCommand)
    ->hourlyAt(55)
    ->when(fn () => $nflInSeason() && config('nfl_research.enabled'))
    ->name('NFL: Grade Research Revisions')
    ->onOneServer()
    ->withoutOverlapping(30)
    ->runInBackground();
$attachCommandHeartbeat(
    $nflResearchGradingEvent,
    $nflResearchGradingCommand,
    'NFL: Grade Research Revisions',
);

// Keep non-FBS opponent results available without mixing their rankings into FBS metrics.
$scheduleDailySeasonJob('cfb:sync-opponent-history --days=14', '03:05', $cfbInSeason, 'CFB: Refresh Independent Opponent History')
    ->appendOutputTo(storage_path('logs/cfb-opponent-history.log'));

// Check pending admin report scopes; fresh reports are not rebuilt for fifteen minutes.
$nflMonitorCommand = 'nfl:refresh-model-monitor --batch';
$nflMonitorEvent = Schedule::command($nflMonitorCommand)->everyMinute()->timezone('America/Chicago')
    ->when(fn (): bool => app(NflMonitorReportCache::class)->hasRecentDemand())
    ->onOneServer()->withoutOverlapping(20)->runInBackground()->name('NFL: Refresh Admin Monitor Reports');
$attachCommandHeartbeat($nflMonitorEvent, $nflMonitorCommand, 'NFL: Refresh Admin Monitor Reports');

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

// Optional latency recovery only; SQL customer generations/leases remain the safety boundary.
$billingRecoveryCommand = 'billing:scan-reconciliation --limit=10 --apply';
$billingRecoveryName = 'Billing: Recover Durable Reconciliation';
$billingRecoveryEvent = Schedule::command($billingRecoveryCommand)->everyMinute()
    ->when(fn (): bool => (bool) config('billing.durable.enabled', false))
    ->onOneServer()->withoutOverlapping(5)->runInBackground()->name($billingRecoveryName);
$attachCommandHeartbeat($billingRecoveryEvent, $billingRecoveryCommand, $billingRecoveryName);

// Epoch-marked credentials use a separate bounded cleanup from Sanctum's naive-date pruning.
$apiTokenPruneCommand = 'auth:prune-policy-tokens --hours=24 --limit=1000 --apply';
$apiTokenPruneName = 'Auth: Prune Finite API Credentials';
$apiTokenPruneEvent = Schedule::command($apiTokenPruneCommand)->hourly()
    ->when(fn (): bool => config('api_tokens.finite_issuance_enabled', false) === true)
    ->onOneServer()->withoutOverlapping(10)->runInBackground()->name($apiTokenPruneName);
$attachCommandHeartbeat($apiTokenPruneEvent, $apiTokenPruneCommand, $apiTokenPruneName);

$billingMutationCommand = 'billing:scan-mutations --limit=10 --apply';
$billingMutationName = 'Billing: Recover Durable Mutations';
$billingMutationEvent = Schedule::command($billingMutationCommand)->everyMinute()
    ->when(fn (): bool => (bool) config('billing.durable.enabled', false))
    ->onOneServer()->withoutOverlapping(5)->runInBackground()->name($billingMutationName);
$attachCommandHeartbeat($billingMutationEvent, $billingMutationCommand, $billingMutationName);
