<?php

use App\Actions\CBB\GeneratePrediction;
use App\Models\CBB\Game;
use App\Models\CBB\Team;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Schema;

require '/tmp/picksports-cbb-epa-consistency/vendor/autoload.php';
$app = require '/tmp/picksports-cbb-epa-consistency/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
Schema::create('cbb_games', function ($t) {
    $t->id();
    $t->integer('home_team_id');
    $t->integer('away_team_id');
    $t->string('status');
    $t->date('game_date');
    $t->string('game_time');
    $t->timestamps();
});
foreach ([['2026-11-09', '20:00:00'], ['2026-11-11', '00:00:00']] as [$date,$time]) {
    Game::withoutEvents(fn () => Game::create(['home_team_id' => 1, 'away_team_id' => 2, 'status' => 'STATUS_FINAL', 'game_date' => $date, 'game_time' => $time]));
}
$target = new Game(['home_team_id' => 1, 'away_team_id' => 3, 'game_date' => '2026-11-11', 'game_time' => '23:00:00']);
$team = new Team;
$team->id = 1;
$rest = (new ReflectionMethod(GeneratePrediction::class, 'getRestDays'))->invoke(new GeneratePrediction, $team, $target);
$previous = CarbonImmutable::parse('2026-11-11T00:00:00Z')->setTimezone('America/Chicago');
$start = CarbonImmutable::parse('2026-11-11T23:00:00Z')->setTimezone('America/Chicago');
echo json_encode(['previous_tipoff' => $previous->toIso8601String(), 'target_tipoff' => $start->toIso8601String(), 'actual_calendar_day_gap' => (int) $previous->startOfDay()->diffInDays($start->startOfDay()), 'computed_rest_days' => $rest, 'effect' => 'Known previous evening game is excluded because its UTC date equals the target UTC date; one-day short-rest adjustment is missed.'], JSON_PRETTY_PRINT).PHP_EOL;
