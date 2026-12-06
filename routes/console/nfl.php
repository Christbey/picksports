<?php

use App\Models\NFL\Game;
use App\Services\NFL\Predictions\NflPregameHorizon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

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
