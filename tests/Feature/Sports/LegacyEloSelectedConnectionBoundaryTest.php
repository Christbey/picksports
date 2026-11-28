<?php

use App\Actions\NFL\CalculateElo;
use App\Models\NFL\EloRating;
use App\Models\NFL\Game;
use App\Models\NFL\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require_once dirname(__DIR__, 2).'/Support/LegacyEloTrace.php';

uses(RefreshDatabase::class);

it('keeps legacy Elo history admission and writes on the selected synthetic database', function (): void {
    config(['elo_integrity.enabled' => false]);
    Http::preventStrayRequests();
    $home = Team::factory()->create(['elo_rating' => 1500]);
    $away = Team::factory()->create(['elo_rating' => 1500]);
    $game = Game::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
        'home_score' => 0, 'away_score' => 12, 'status' => 'STATUS_FINAL', 'season' => 2026, 'season_type' => 2]);
    $default = DB::connection();
    // This is a SQLite-only isolation control over exact migrated synthetic schema, not a MySQL contract.
    expect($default->getDriverName())->toBe('sqlite');
    $name = 'elo_selected_synthetic';
    config(['database.connections.'.$name => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
    DB::purge($name);
    $selected = DB::connection($name);
    try {
        $selected->statement('PRAGMA foreign_keys = OFF');
        $tables = $default->select("SELECT name, sql FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name");
        foreach ($tables as $table) {
            $selected->statement($table->sql);
        }
        foreach ($tables as $table) {
            expect($default->table($table->name)->count())->toBeLessThanOrEqual(2000);
            foreach ($default->table($table->name)->get() as $row) {
                $selected->table($table->name)->insert((array) $row);
            }
        }
        foreach ($default->select("SELECT sql FROM sqlite_master WHERE type = 'index' AND sql IS NOT NULL ORDER BY name") as $index) {
            $selected->statement($index->sql);
        }
        $selected->statement('PRAGMA foreign_keys = ON');
        expect($selected->select('PRAGMA foreign_key_check'))->toBe([]);
        expect($selected->getPdo())->not->toBe($default->getPdo());
        // Deliberately colliding default IDs: these rows must never authorize skipping the selected game.
        foreach ([$home, $away] as $team) {
            EloRating::create(['team_id' => $team->id, 'game_id' => $game->id, 'season' => 2026,
                'week' => $game->week, 'date' => $game->game_date, 'elo_rating' => 1500, 'elo_change' => 0]);
        }
        $defaultBefore = [
            'teams' => $default->table('nfl_teams')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            'history' => $default->table('nfl_elo_ratings')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ];
        $selectedGame = Game::on($name)->findOrFail($game->id);
        $result = (new CalculateElo)->execute($selectedGame);
        legacyEloTrace('NFL-selected-PDO', ['default_before' => $defaultBefore, 'result' => $result, 'selected_teams' => $selected->table('nfl_teams')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(), 'selected_history' => $selected->table('nfl_elo_ratings')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(), 'default_teams_after' => $default->table('nfl_teams')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(), 'default_history' => $default->table('nfl_elo_ratings')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()]);
        expect($result['skipped'])->toBeFalse();
        expect($selected->table('nfl_elo_ratings')->where('game_id', $game->id)->count())->toBe(2);
        expect([
            'teams' => $default->table('nfl_teams')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            'history' => $default->table('nfl_elo_ratings')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ])->toBe($defaultBefore);
    } finally {
        DB::purge($name);
    }
});
