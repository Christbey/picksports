<?php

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
