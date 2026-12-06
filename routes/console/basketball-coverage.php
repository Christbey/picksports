<?php

use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Sport Pipelines
|--------------------------------------------------------------------------
*/

foreach (['nba' => $nbaInSeason, 'cbb' => $cbbInSeason, 'wcbb' => $wcbbInSeason] as $sport => $inSeason) {
    $command = "sports:ensure-basketball-predictions {$sport} --days-forward=8";
    $name = strtoupper($sport).': Ensure Pregame Prediction Coverage';
    $event = Schedule::command($command)
        ->everyFiveMinutes()
        ->when($inSeason)
        ->name($name)
        ->onOneServer()
        ->withoutOverlapping(10)
        ->runInBackground();
    $attachCommandHeartbeat($event, $command, $name);
}
