<?php

use App\Actions\ESPN\Concerns\UpdatesGameFromSummary;
use App\Models\CBB\Game;
use App\Services\GameFinalizationDispatcher;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

require '/tmp/picksports-cbb-epa-consistency/vendor/autoload.php';
$app = require '/tmp/picksports-cbb-epa-consistency/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
Schema::create('cbb_games', function ($t) {
    $t->id();
    $t->string('status');
    $t->integer('period')->nullable();
    $t->string('game_clock')->nullable();
    $t->integer('home_score')->nullable();
    $t->integer('away_score')->nullable();
    $t->text('home_linescores')->nullable();
    $t->text('away_linescores')->nullable();
    $t->text('broadcast_networks')->nullable();
    $t->timestamps();
});
$app->instance(GameFinalizationDispatcher::class, Mockery::mock(GameFinalizationDispatcher::class)->shouldReceive('dispatchIfFinalizedTransition')->andReturnNull()->getMock());
$game = Game::withoutEvents(fn () => Game::create(['status' => 'STATUS_FINAL', 'period' => 3, 'game_clock' => '0:00', 'home_score' => 80, 'away_score' => 75]));
$action = new class
{
    use UpdatesGameFromSummary;

    public function run(array $p, Model $g): bool
    {
        return $this->updateGameFromSummary($p, $g);
    }
};
$payload = ['header' => ['competitions' => [['status' => ['type' => ['name' => 'STATUS_FINAL']], 'competitors' => [['homeAway' => 'home', 'score' => '80'], ['homeAway' => 'away', 'score' => '75']]]]]];
$before = $game->only(['status', 'period', 'game_clock']);
Game::withoutEvents(fn () => $action->run($payload, $game));
echo json_encode(['before' => $before, 'after' => $game->fresh()->only(['status', 'period', 'game_clock'])], JSON_PRETTY_PRINT).PHP_EOL;
