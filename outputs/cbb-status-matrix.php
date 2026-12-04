<?php

use App\Support\EspnGameStatusResolver;
use Illuminate\Contracts\Console\Kernel;

require '/tmp/picksports-cbb-epa-consistency/vendor/autoload.php';
$app = require '/tmp/picksports-cbb-epa-consistency/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$r = app(EspnGameStatusResolver::class);
$cases = [['STATUS_SCHEDULED', 'STATUS_IN_PROGRESS', 'STATUS_IN_PROGRESS'], ['STATUS_IN_PROGRESS', 'STATUS_HALFTIME', 'STATUS_HALFTIME'], ['STATUS_HALFTIME', 'STATUS_IN_PROGRESS', 'STATUS_IN_PROGRESS'], ['STATUS_END_PERIOD', 'STATUS_IN_PROGRESS', 'STATUS_IN_PROGRESS'], ['STATUS_IN_PROGRESS', 'STATUS_FINAL', 'STATUS_FINAL'], ['STATUS_FINAL', 'STATUS_IN_PROGRESS', 'STATUS_FINAL'], ['STATUS_SCHEDULED', 'STATUS_CANCELED', 'STATUS_CANCELED'], ['STATUS_POSTPONED', 'STATUS_SCHEDULED', 'STATUS_SCHEDULED']];
$out = [];
foreach ($cases as [$from,$incoming,$expected]) {
    $actual = $r->resolveForUpdate($from, $incoming, 'scoreboard', 'cbb');
    $out[] = ['from' => $from, 'incoming' => $incoming, 'expected' => $expected, 'actual' => $actual, 'passes' => $actual === $expected];
}echo json_encode($out, JSON_PRETTY_PRINT).PHP_EOL;
