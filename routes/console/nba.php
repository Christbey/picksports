<?php

use App\Services\Validation\NbaScoreboardCadence;
use Illuminate\Support\Facades\Schedule;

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
    NbaScoreboardCadence::dailyTime(),
    'NBA: Sync Scoreboard (Today + 7 Days)',
    'espn:sync-nba-games-scoreboard',
    NbaScoreboardCadence::liveStart(),
    NbaScoreboardCadence::liveEnd(),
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
