<?php

use App\Services\Predictions\PredictionDeliverySource;
use Illuminate\Support\Facades\Schedule;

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
