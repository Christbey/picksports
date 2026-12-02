<?php

use App\Exceptions\EloAdmissionRefused;
use App\Models\NFL\EloRating;
use App\Models\NFL\Game;
use App\Models\NFL\Team;
use App\Models\SportEloEntityHead;
use App\Models\SportEloWriterGate;
use App\Services\Sports\Elo\EloBaselineAdmission;
use App\Services\Sports\Elo\EloSportRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\StandaloneEloTestCase;
use Tests\Support\EloClockFixture;

uses(StandaloneEloTestCase::class);

function baselineHydrationRows(): array
{
    $out = [];
    foreach (['nfl_teams', 'nfl_games', 'nfl_elo_ratings', 'sport_elo_season_initializations', 'sport_elo_entity_heads'] as $table) {
        $out[$table] = DB::table($table)->orderBy('id')->limit(101)->get()->map(fn ($row) => (array) $row)->all();
        if (count($out[$table]) > 100) {
            throw new RuntimeException('Synthetic hydration state exceeds its bound.');
        }
    }

    return $out;
}

it('does not dispatch a new legacy Game hydration after admission rows have been checked', function (bool $rewrite): void {
    EloClockFixture::prepare();
    Http::preventStrayRequests();
    config(['elo_integrity.enabled' => true]);
    $definition = app(EloSportRegistry::class)->resolve('nfl', 'team');
    SportEloWriterGate::whereKey('nfl')->update(['mode' => 'admitting', 'protocol_version' => 1,
        'calculation_version' => $definition['version'], 'configuration_hash' => $definition['configuration_hash'],
        'drain_reference' => 'synthetic-final-hydration-review', 'drain_verified_at' => now()->subMinute()]);
    $home = Team::factory()->create(['elo_rating' => 1640]);
    $away = Team::factory()->create(['elo_rating' => 1360]);
    $game = Game::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
        'season' => 2026, 'season_type' => 2, 'week' => 1, 'game_date' => '2026-10-01', 'game_time' => '12:00:00',
        'status' => 'STATUS_FINAL', 'home_score' => 20, 'away_score' => 10]);
    foreach ([[$home, 1640], [$away, 1360]] as [$team, $rating]) {
        EloRating::create(['team_id' => $team->id, 'game_id' => $game->id, 'season' => 2026, 'week' => 1,
            'date' => '2026-10-01', 'elo_rating' => $rating, 'elo_change' => 0]);
    }
    $service = app(EloBaselineAdmission::class);
    $ids = [$home->id, $away->id];
    $plan = $service->inspect('nfl', 2026, 'team', $ids);
    expect($plan['items'][0]['status'])->toBe('admissible');
    $before = baselineHydrationRows();
    $dispatcher = Model::getEventDispatcher();
    Model::setEventDispatcher(clone $dispatcher);
    $hydrations = 0;
    $lateHits = 0;
    Game::retrieved(function (Game $source) use ($game, $home, $rewrite, &$hydrations, &$lateHits): void {
        if ((int) $source->id !== (int) $game->id) {
            return;
        }
        $hydrations++;
        $head = DB::table('sport_elo_entity_heads')->where('sport', 'nfl')->where('entity_type', 'team')->where('entity_id', $home->id)->first(['id', 'rating']);
        if ($head !== null) {
            $lateHits++;
            if ($rewrite && DB::table('sport_elo_entity_heads')->where('id', $head->id)->update(['rating' => (float) $head->rating + 100]) !== 1) {
                throw new RuntimeException('Synthetic final-hydration head rewrite did not execute.');
            }
        }
    });
    $caught = null;
    $result = null;
    try {
        try {
            $result = $service->apply('nfl', 2026, 'team', $ids, $plan['fingerprint'], 'synthetic-reviewed-legacy-hydration');
        } catch (EloAdmissionRefused $error) {
            $caught = $error;
        }
    } finally {
        Model::setEventDispatcher($dispatcher);
    }
    $after = baselineHydrationRows();
    fwrite(STDERR, json_encode(['case' => $rewrite ? 'final-hydration-head-rewrite' : 'unchanged-legacy-baseline',
        'hydrations' => $hydrations, 'late_hits' => $lateHits, 'result' => $result,
        'exception' => $caught?->reason, 'before' => $before, 'after' => $after,
        'depth' => DB::connection()->transactionLevel(), 'physical' => DB::connection()->getPdo()->inTransaction()], JSON_THROW_ON_ERROR).PHP_EOL);
    expect($hydrations)->toBeGreaterThan(0);
    if ($caught !== null) {
        expect($rewrite)->toBeTrue()->and($lateHits)->toBeGreaterThan(0)->and($result)->toBeNull()->and($after)->toBe($before);
    } else {
        if ($rewrite) {
            expect($lateHits)->toBe(0);
        }
        expect($result['receipt_ids'])->toHaveCount(2)
            ->and((float) SportEloEntityHead::where('entity_id', $home->id)->sole()->rating)->toBe(1640.0)
            ->and((float) $home->fresh()->elo_rating)->toBe(1640.0);
    }
    expect(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
})->with(['rewrite-only-if-new-head-exists' => true, 'ordinary-reviewed-legacy-baseline' => false]);
