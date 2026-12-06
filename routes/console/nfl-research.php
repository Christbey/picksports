<?php

use Illuminate\Support\Facades\Schedule;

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
