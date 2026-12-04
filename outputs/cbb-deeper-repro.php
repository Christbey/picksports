<?php

require '/tmp/picksports-cbb-epa-consistency/vendor/autoload.php';
$app = require '/tmp/picksports-cbb-epa-consistency/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
use App\Actions\ESPN\CBB\SyncTeamStats;
use App\DataTransferObjects\ESPN\GameData;
use App\Models\CBB\Game;
use App\Models\CBB\Team;
use App\Models\CBB\TeamStat;
use App\Models\MarketQuote;
use App\Services\Api\V2\PredictionModelBetContext;
use App\Services\CBB\CbbDataQuality;
use App\Services\CBB\CbbSeasonInputs;
use Illuminate\Contracts\Console\Kernel;

$stat = fn (int $id, int $points, float $possessions) => new TeamStat(['team_id' => $id, 'points' => $points, 'possessions' => $possessions, 'field_goals_made' => 25, 'field_goals_attempted' => 60, 'three_point_made' => 5, 'three_point_attempted' => 20, 'free_throws_made' => 10, 'free_throws_attempted' => 20, 'offensive_rebounds' => null, 'turnovers' => null]);
$g = new Game(['home_team_id' => 1, 'away_team_id' => 2, 'home_score' => 65, 'away_score' => 65, 'period' => 2]);
$g->setRelation('teamStats', collect([$stat(1, 65, 68), $stat(2, 65, 68)]));
$qualityIssues = (new CbbDataQuality)->boxScoreIssues($g, $g->teamStats);
$sync = (new ReflectionClass(SyncTeamStats::class))->newInstanceWithoutConstructor();
$est = (new ReflectionMethod($sync, 'calculatePossessions'))->invoke($sync, ['fieldGoalsAttempted' => 60, 'freeThrowsAttempted' => 20]);
$average = new ReflectionMethod(CbbSeasonInputs::class, 'average');
$reg = new Game(['period' => 2]);
$reg->setRelation('teamStats', collect([$stat(1, 64, 64), $stat(2, 64, 64)]));
$ot = new Game(['period' => 3]);
$ot->setRelation('teamStats', collect([$stat(1, 72, 72), $stat(2, 72, 72)]));
$season = new CbbSeasonInputs;
$regPace = $average->invoke($season, collect([$reg]), 1, 'tempo', 70);
$otPace = $average->invoke($season, collect([$ot]), 1, 'tempo', 70);
$payload = ['id' => '123', 'date' => '2026-11-25T20:00:00Z', 'season' => ['year' => 2027, 'type' => 2], 'competitions' => [['status' => ['period' => 3, 'displayClock' => '0:00', 'type' => ['name' => 'STATUS_FINAL']], 'competitors' => [['homeAway' => 'home', 'team' => ['id' => '1'], 'score' => '80'], ['homeAway' => 'away', 'team' => ['id' => '2'], 'score' => '75']]]]];
$dto = GameData::fromEspnResponse($payload);
$context = new PredictionModelBetContext;
$game = new Game;
$game->setRelation('homeTeam', new Team(['school' => 'Home', 'mascot' => 'Hawks']));
$game->setRelation('awayTeam', new Team(['school' => 'Away', 'mascot' => 'Bears']));
$quotes = collect([new MarketQuote(['game_odds_snapshot_id' => 1, 'market_key' => 'totals', 'side' => 'over', 'line' => 145.5, 'bookmaker_key' => 'example']), new MarketQuote(['game_odds_snapshot_id' => 1, 'market_key' => 'totals', 'side' => 'under', 'line' => 145.5, 'bookmaker_key' => 'example'])]);
$market = (new ReflectionMethod($context, 'marketContext'))->invoke($context, 'cbb', $game, $quotes, []);
echo json_encode(['missing_orb_and_turnovers' => ['estimated_possessions' => $est, 'quality_issues' => $qualityIssues], 'overtime' => ['regulation_64_possessions' => $regPace, 'overtime_72_possessions' => $otPace, 'same_rate_40_vs45_minutes' => true], 'competition_only_status' => ['actual_payload_period' => 3, 'parsed_period' => $dto->period, 'parsed_status' => $dto->status, 'parsed_clock' => $dto->gameClock], 'total_only_market' => ['provided_total' => 145.5, 'returned_context' => $market]], JSON_PRETTY_PRINT).PHP_EOL;
