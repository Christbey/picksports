<?php

use App\Services\NBA\TrueEpaCalculator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

it('keeps default basketball command calculation, filtering and dry-run behavior unchanged', function (string $sport, bool $dryRun) {
    Http::preventStrayRequests();
    $prefix = 'App\\Models\\'.strtoupper($sport).'\\';
    $teamModel = $prefix.'Team';
    $gameModel = $prefix.'Game';
    $playModel = $prefix.'Play';
    $home = $teamModel::factory()->create(['espn_id' => 'synthetic-epa-home']);
    $away = $teamModel::factory()->create(['espn_id' => 'synthetic-epa-away']);
    $game = $gameModel::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id, 'season' => 2027]);
    $first = $playModel::factory()->create(['game_id' => $game->id, 'sequence_number' => 1, 'epa_calculated_at' => null]);
    $second = $playModel::factory()->create(['game_id' => $game->id, 'sequence_number' => 2, 'epa_calculated_at' => null]);
    $prior = $playModel::factory()->create(['game_id' => $game->id, 'sequence_number' => 3, 'epa_calculated_at' => now()->subDay(), 'true_epa' => '7.000']);
    $before = $playModel::orderBy('id')->get()->toArray();
    $level = DB::connection()->transactionLevel();
    $calculator = Mockery::mock(TrueEpaCalculator::class);
    $calculator->shouldReceive('calculateForGame')->once()->andReturnUsing(function ($plays, $homeId, $awayId, $season, $actualSport) use ($first, $second, $prior, $home, $away, $sport, $level): array {
        expect($plays->pluck('id')->all())->toBe([$first->id, $second->id, $prior->id])
            ->and([$homeId, $awayId, $season, $actualSport])->toBe([$home->id, $away->id, 2027, $sport])
            ->and(DB::connection()->transactionLevel())->toBe($level + ($sport === 'cbb' ? 1 : 0));

        return [$first->id => ['eligible' => true, 'ep_before' => 2.0, 'ep_after' => 3.0, 'epa' => 1.0],
            $second->id => ['eligible' => false, 'ep_before' => null, 'ep_after' => null, 'epa' => null],
            $prior->id => ['eligible' => true, 'ep_before' => 0.0, 'ep_after' => 0.0, 'epa' => 0.0]];
    });
    app()->instance(TrueEpaCalculator::class, $calculator);
    $this->artisan($sport.':calculate-play-epa', ['--game_id' => $game->id, '--season' => 2027, '--limit' => 1, '--dry-run' => $dryRun])->assertSuccessful();
    if ($dryRun) {
        expect($playModel::orderBy('id')->get()->toArray())->toBe($before);
    } else {
        expect((float) $first->fresh()->true_epa)->toBe(1.0)->and($first->fresh()->epa_calculated_at)->not->toBeNull()
            ->and($second->fresh()->epa_calculated_at)->not->toBeNull()->and($second->fresh()->true_epa)->toBeNull()
            ->and((float) $prior->fresh()->true_epa)->toBe(7.0);
    }
    Http::assertNothingSent();
})->with([['nba', false], ['nba', true], ['cbb', false], ['cbb', true]]);
