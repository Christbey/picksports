<?php

use App\Models\ApiIdempotencyKey;
use App\Models\CommandHeartbeat;
use App\Services\HomePerformanceSnapshot;
use App\Services\PerformanceStatistics;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Maintenance
|--------------------------------------------------------------------------
*/

Artisan::command('home:refresh-performance', function (HomePerformanceSnapshot $snapshot, PerformanceStatistics $statistics) {
    $snapshot->refresh($statistics);
})->purpose('Refresh the verified homepage statistics snapshot');

// Run outside the sports queue. Missed intervals should never accumulate.
Schedule::command('home:refresh-performance')
    ->everyFiveMinutes()
    ->onOneServer()
    ->withoutOverlapping(5)
    ->runInBackground();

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
