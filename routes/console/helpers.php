<?php

use App\Models\NFL\Game;
use App\Services\CommandHeartbeatService;
use App\Services\Predictions\PredictionDeliverySource;
use App\Support\BasketballSeason;
use App\Support\CFB\CfbWeek;
use App\Support\MlbSeasonActivity;
use Illuminate\Console\Application;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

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
