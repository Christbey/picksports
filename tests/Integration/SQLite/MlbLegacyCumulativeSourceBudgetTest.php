<?php

use App\Actions\MLB\CalculateElo;
use App\Exceptions\EloAdmissionRefused;
use App\Models\MLB\Game;
use App\Models\MLB\Player;
use App\Models\MLB\PlayerStat;
use App\Models\MLB\Team;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\StandaloneEloTestCase;
use Tests\Support\ObservedMlbGameFixture;

uses(StandaloneEloTestCase::class);
uses()->group('sqlite-engine-only-contract');

it('refuses cumulative normalized MLB source bytes rather than publishing an over-budget cohort', function (): void {
    expect(DB::connection()->getDriverName())->toBe('sqlite');
    Http::preventStrayRequests();
    config(['elo_integrity.enabled' => false]);
    $teams = Team::factory()->count(2)->create(['elo_rating' => 1500]);
    $players = collect($teams)->map(fn ($team) => Player::factory()->pitcher()->create(['team_id' => $team->id, 'elo_rating' => 1500]));
    $target = Game::factory()->create(['home_team_id' => $teams[0]->id, 'away_team_id' => $teams[1]->id,
        'season' => 2026, 'season_type' => config('mlb.season.types.regular'), 'week' => 1,
        'game_date' => '2026-06-15', 'game_time' => '12:00:00', 'status' => 'STATUS_SCHEDULED',
        'home_score' => 0, 'away_score' => 3]);
    $target = ObservedMlbGameFixture::observe($target, CarbonImmutable::parse('2026-06-15T12:00:00Z'));
    $target->update(['status' => 'STATUS_FINAL']);
    foreach ($teams as $index => $team) {
        PlayerStat::factory()->pitching()->create(['game_id' => $target->id, 'team_id' => $team->id,
            'player_id' => $players[$index]->id, 'innings_pitched' => 6.0]);
    }
    // Deliberate damaged retained SQLite scalars, each individually within the SQL 256-byte bound.
    // These nonfinal rows are not declared valid observations or imported into production.
    $padding = str_repeat('x', 256);
    $template = ['home_team_id' => $teams[0]->id, 'away_team_id' => $teams[1]->id,
        'season' => $padding, 'season_type' => $padding, 'week' => $padding,
        'game_date' => '2026-06-16', 'game_time' => '12:00:00', 'status' => $padding,
        'home_score' => null, 'away_score' => null, 'neutral_site' => $padding,
        'start_time_version' => $padding, 'start_observation_id' => $padding,
        'start_epoch' => $padding, 'start_source_hash' => $padding, 'start_context_hash' => $padding, 'start_observed_at' => $padding];
    $template = array_intersect_key($template, array_flip(Schema::getColumnListing('mlb_games')));
    for ($offset = 0; $offset < 9999; $offset += 64) {
        $rows = [];
        for ($i = $offset; $i < min($offset + 64, 9999); $i++) {
            $rows[] = [...$template, 'espn_event_id' => str_pad('synthetic-byte-budget-'.$i, 256, 'x')];
        }
        DB::table('mlb_games')->insert($rows);
    }
    expect(DB::table('mlb_games')->count())->toBe(10000);
    $before = [DB::table('mlb_teams')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        DB::table('mlb_players')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()];
    $caught = null;
    try {
        (new CalculateElo)->execute($target);
    } catch (EloAdmissionRefused $error) {
        $caught = $error;
    }
    fwrite(STDERR, json_encode(['case' => 'cumulative-normalized-source-budget', 'source_games' => DB::table('mlb_games')->count(),
        'exception' => $caught?->reason, 'depth' => DB::connection()->transactionLevel(),
        'physical' => DB::connection()->getPdo()->inTransaction()], JSON_THROW_ON_ERROR).PHP_EOL);
    expect($caught)->toBeInstanceOf(EloAdmissionRefused::class)->and($caught->reason)->toBe('legacy_mlb_source_byte_budget')
        ->and([DB::table('mlb_teams')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            DB::table('mlb_players')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()])->toBe($before)
        ->and(DB::table('mlb_elo_ratings')->count())->toBe(0)->and(DB::table('mlb_pitcher_elo_ratings')->count())->toBe(0)
        ->and(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
});
