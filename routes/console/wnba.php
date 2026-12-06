<?php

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
