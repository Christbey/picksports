<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Require in this order: included registrations share the helpers and season context.
// Keep late registrations in their original position to preserve scheduler ordering.
require __DIR__.'/console/helpers.php';
require __DIR__.'/console/basketball-coverage.php';
require __DIR__.'/console/nba.php';
require __DIR__.'/console/cbb.php';
require __DIR__.'/console/wcbb.php';
require __DIR__.'/console/mlb.php';
require __DIR__.'/console/operations-sentinels.php';
require __DIR__.'/console/mlb-inputs.php';
require __DIR__.'/console/wnba.php';
require __DIR__.'/console/nfl.php';
require __DIR__.'/console/cfb.php';
require __DIR__.'/console/maintenance.php';
require __DIR__.'/console/cfb-props.php';
require __DIR__.'/console/nfl-research.php';
require __DIR__.'/console/cfb-opponents.php';
require __DIR__.'/console/publication-and-research.php';
require __DIR__.'/console/billing-and-auth.php';
