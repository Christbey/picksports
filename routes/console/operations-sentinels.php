<?php

use Illuminate\Support\Facades\Schedule;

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
