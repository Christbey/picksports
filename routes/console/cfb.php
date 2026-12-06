<?php

use App\Services\CFB\Predictions\CfbCalculationReleaseDefinition;
use Illuminate\Support\Facades\Schedule;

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
