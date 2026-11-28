<?php

use App\Exceptions\EloAdmissionRefused;
use App\Models\MLB\Player;
use App\Models\MLB\Team;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['elo_integrity.enabled' => false]);
    Http::preventStrayRequests();
});

it('refuses an oversized manual MLB roster before any projection write', function (string $kind): void {
    // Deterministic synthetic rows exercise the actual finite admission threshold, not a mocked count or throughput SLO.
    $class = $kind === 'teams' ? Team::class : Player::class;
    $count = $kind === 'teams' ? 1001 : 20001;
    $template = $class::factory()->make(['elo_rating' => 1800])->getAttributes();
    unset($template['id']);
    $table = (new $class)->getTable();
    for ($offset = 0; $offset < $count; $offset += 128) {
        $rows = [];
        for ($i = $offset; $i < min($offset + 128, $count); $i++) {
            $row = $template;
            $row['espn_id'] = (string) (90000000 + $i);
            if ($kind === 'teams') {
                $row['abbreviation'] = 'Q'.str_pad(base_convert((string) $i, 10, 36), 3, '0', STR_PAD_LEFT);
            }
            $rows[] = $row;
        }
        DB::table($table)->insert($rows);
    }
    if ($kind === 'players') {
        Team::factory()->create(['elo_rating' => 1800]);
    }
    $before = ['teams' => DB::table('mlb_teams')->count(), 'players' => DB::table('mlb_players')->count(),
        'team_sum' => (string) DB::table('mlb_teams')->sum('elo_rating'), 'player_sum' => (string) DB::table('mlb_players')->sum('elo_rating')];
    $original = Model::getEventDispatcher();
    $owned = clone $original;
    Model::setEventDispatcher($owned);
    $hits = 0;
    foreach ([Team::class, Player::class] as $model) {
        $owned->listen('eloquent.updating: '.$model, function () use (&$hits): void {
            $hits++;
        });
    }
    $refusal = null;
    $exit = null;
    try {
        $exit = Artisan::call('mlb:apply-offseason-regression');
    } catch (EloAdmissionRefused $exception) {
        $refusal = $exception->context();
    } finally {
        Model::setEventDispatcher($original);
    }
    expect($refusal !== null || ($exit !== null && $exit !== 0))->toBeTrue();
    expect($hits)->toBe(0);
    expect(['teams' => DB::table('mlb_teams')->count(), 'players' => DB::table('mlb_players')->count(),
        'team_sum' => (string) DB::table('mlb_teams')->sum('elo_rating'), 'player_sum' => (string) DB::table('mlb_players')->sum('elo_rating')])->toBe($before);
    expect(DB::table('mlb_teams')->where('elo_rating', '<>', 1800)->count())->toBe(0);
    expect(DB::table('mlb_players')->where('elo_rating', '<>', 1800)->count())->toBe(0);
})->with(['teams', 'players']);
