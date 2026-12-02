<?php

use App\Actions\CFB\CalculateElo as CfbCalculateElo;
use App\Actions\WNBA\CalculateElo as WnbaCalculateElo;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\Game as CfbGame;
use App\Models\CFB\Team as CfbTeam;
use App\Models\CFB\TeamSeasonAffiliation;
use App\Models\NBA\Game;
use App\Models\NBA\Team;
use App\Models\WNBA\Game as WnbaGame;
use App\Models\WNBA\Team as WnbaTeam;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ObservedCfbGameFixture;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    expect(DB::connection()->getDriverName())->toBe('sqlite')
        ->and(DB::connection()->getDatabaseName())->toBe(':memory:');
    $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
    config(['elo_integrity.enabled' => false]);
    Http::preventStrayRequests();
    Mail::fake();
    Notification::fake();
    Queue::fake();
    $this->eloFixture = function (string $sport, int $season = 2026): array {
        $teamClass = $sport === 'CFB' ? CfbTeam::class : WnbaTeam::class;
        $gameClass = $sport === 'CFB' ? CfbGame::class : WnbaGame::class;
        $home = $teamClass::factory()->create(['elo_rating' => 1500]);
        $away = $teamClass::factory()->create(['elo_rating' => 1500]);
        if ($sport === 'CFB') {
            foreach ([$home, $away] as $team) {
                foreach ([2025, 2026] as $year) {
                    TeamSeasonAffiliation::create(['team_id' => $team->id, 'season' => $year,
                        'subdivision' => 'FBS', 'conference' => 'Test', 'source' => 'test_provider']);
                }
            }
        }
        $game = $gameClass::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
            'status' => $sport === 'CFB' ? 'STATUS_SCHEDULED' : 'STATUS_FINAL', 'home_score' => 0, 'away_score' => 12,
            'season' => $season, 'week' => 1, 'season_type' => $sport === 'CFB' ? 'regular' : '2',
            'game_date' => $season.'-09-05', 'game_time' => '12:00:00', 'neutral_site' => false]);

        if ($sport === 'CFB') {
            $game = ObservedCfbGameFixture::observe($game, $season.'-09-05T12:00:00Z');
            $game->update(['status' => 'STATUS_FINAL']);
        }

        return [$home, $away, $game, $sport === 'CFB' ? new CfbCalculateElo : new WnbaCalculateElo];
    };
    $this->eloRows = function (string $sport, $connection = null): array {
        $connection ??= DB::connection();
        $prefix = strtolower($sport);
        $tables = [$prefix.'_teams', $prefix.'_elo_ratings'];
        if ($sport === 'CFB') {
            $tables[] = 'cfb_elo_season_initializations';
        }
        $rows = [];
        foreach ($tables as $table) {
            $rows[$table] = $connection->table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }

        return $rows;
    };
    $this->eloTrace = function (string $case, array $facts): void {
        $path = getenv('REVIEW_WNBA_CFB_ELO_TRACE');
        if ($path === false || $path === '') {
            return;
        }
        if (! str_starts_with($path, '/private/tmp/') || is_link($path) || ! is_dir(dirname($path))) {
            throw new RuntimeException('Owned Elo trace path refused.');
        }
        $line = json_encode(['case' => $case, 'facts' => $facts], JSON_THROW_ON_ERROR)."\n";
        $handle = fopen($path, 'c+b');
        if (! is_resource($handle)) {
            throw new RuntimeException('Owned Elo trace open refused.');
        }
        try {
            if (! flock($handle, LOCK_EX)) {
                throw new RuntimeException('Owned Elo trace lock refused.');
            }
            $stat = fstat($handle);
            if (($stat['mode'] & 0170000) !== 0100000 || $stat['size'] + strlen($line) > 4194304) {
                throw new RuntimeException('Owned Elo trace budget refused.');
            }
            chmod($path, 0600);
            fseek($handle, 0, SEEK_END);
            if (fwrite($handle, $line) !== strlen($line) || ! fflush($handle) || ! fsync($handle)) {
                throw new RuntimeException('Owned Elo trace persistence refused.');
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    };
});

it('rolls back full WNBA or CFB state when a meaningful model save returns false', function (string $sport, string $target) {
    [$home, $away, $game, $action] = ($this->eloFixture)($sport, $target === 'initial-team' ? 2025 : 2026);
    if ($target === 'initial-team') {
        $seed = $action->execute($game);
        expect($seed['skipped'])->toBeFalse();
        expect(DB::table('cfb_elo_ratings')->count())->toBe(2);
        $game = CfbGame::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
            'status' => 'STATUS_SCHEDULED', 'home_score' => 0, 'away_score' => 12,
            'season' => 2026, 'week' => 1, 'season_type' => 'regular',
            'game_date' => '2026-09-05', 'game_time' => '12:00:00', 'neutral_site' => false]);
        $game = ObservedCfbGameFixture::observe($game, '2026-09-05T12:00:00Z');
        $game->update(['status' => 'STATUS_FINAL']);
    }
    $before = ($this->eloRows)($sport);
    $hits = 0;
    $original = Model::getEventDispatcher();
    $owned = clone $original;
    Model::setEventDispatcher($owned);
    $model = $target === 'history' ? 'App\\Models\\'.$sport.'\\EloRating' : get_class($away);
    $event = 'eloquent.'.($target === 'history' ? 'creating' : 'updating').': '.$model;
    $caught = null;
    try {
        $owned->listen($event, function ($row) use ($away, $target, &$hits) {
            if (($target === 'history' ? (int) $row->team_id : (int) $row->id) !== (int) $away->id) {
                return null;
            }
            if ($target !== 'history' && ! $row->isDirty('elo_rating')) {
                return null;
            }
            if ($target === 'initial-team' && $hits > 0) {
                return null; // Cancel only initialization; the later final write stays possible.
            }
            $hits++;

            return false;
        });
        try {
            $action->execute($game);
        } catch (EloAdmissionRefused $exception) {
            $caught = $exception;
        }
    } finally {
        Model::setEventDispatcher($original);
    }
    $after = ($this->eloRows)($sport);
    ($this->eloTrace)($sport.'-'.$target, ['before' => $before, 'after' => $after,
        'callback_hits' => $hits, 'refusal_class' => $caught ? get_class($caught) : null, 'message' => $caught?->getMessage()]);
    expect($hits)->toBeGreaterThan(0)->and($caught)->toBeInstanceOf(EloAdmissionRefused::class)
        ->and($after)->toBe($before);
})->with([
    'WNBA final team veto' => ['WNBA', 'final-team'],
    'WNBA history veto' => ['WNBA', 'history'],
    'CFB history veto' => ['CFB', 'history'],
    'CFB final team veto' => ['CFB', 'final-team'],
    'CFB initialization veto' => ['CFB', 'initial-team'],
]);

it('preserves zero-score supported calculation and exact complete replay for the separate writer', function (string $sport) {
    [$home, $away, $game, $action] = ($this->eloFixture)($sport);
    $before = ($this->eloRows)($sport);
    $result = $action->execute($game);
    $after = ($this->eloRows)($sport);
    ($this->eloTrace)($sport.'-positive', ['before' => $before, 'result' => $result, 'after' => $after]);
    expect($result['skipped'])->toBeFalse()->and($after[strtolower($sport).'_elo_ratings'])->toHaveCount(2);
    $replay = $action->execute($game);
    $afterReplay = ($this->eloRows)($sport);
    ($this->eloTrace)($sport.'-replay', ['before' => $after, 'result' => $replay, 'after' => $afterReplay]);
    expect($replay['skipped'])->toBeTrue()->and($afterReplay)->toBe($after);
})->with(['CFB']);

it('retains zero-score WNBA calculation but refuses unreceipted legacy replay without changing rows', function () {
    [$home, $away, $game, $action] = ($this->eloFixture)('WNBA');
    $before = ($this->eloRows)('WNBA');
    $result = $action->execute($game);
    $after = ($this->eloRows)('WNBA');
    ($this->eloTrace)('WNBA-first-zero-score', ['before' => $before, 'result' => $result, 'after' => $after]);
    expect($result['skipped'])->toBeFalse()->and($after['wnba_elo_ratings'])->toHaveCount(2);
    $caught = null;
    try {
        $action->execute($game);
    } catch (EloAdmissionRefused $error) {
        $caught = $error;
    }
    $afterReplay = ($this->eloRows)('WNBA');
    ($this->eloTrace)('WNBA-unreceipted-replay', ['before' => $after, 'refusal' => $caught?->reason, 'after' => $afterReplay]);
    expect($caught)->toBeInstanceOf(EloAdmissionRefused::class)
        ->and($caught->reason)->toBe('legacy_unreceipted_history_requires_cutover')
        ->and($afterReplay)->toBe($after);
});

it('refuses a changed prior CFB result before extending its recorded rating lineage', function () {
    [$home, $away, $prior, $action] = ($this->eloFixture)('CFB', 2025);
    $action->execute($prior);
    $prior->update(['away_score' => 13]);
    $next = CfbGame::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
        'status' => 'STATUS_SCHEDULED', 'home_score' => 0, 'away_score' => 12,
        'season' => 2026, 'week' => 1, 'season_type' => 'regular', 'game_date' => '2026-09-05', 'game_time' => '12:00:00']);
    $next = ObservedCfbGameFixture::observe($next, '2026-09-05T12:00:00Z');
    $next->update(['status' => 'STATUS_FINAL']);
    $before = ($this->eloRows)('CFB');
    $caught = null;
    try {
        $action->execute($next);
    } catch (EloAdmissionRefused $exception) {
        $caught = $exception;
    }
    $after = ($this->eloRows)('CFB');
    ($this->eloTrace)('CFB-corrected-prior', ['before' => $before, 'after' => $after, 'prior_current_fingerprint' => $action->fingerprint($prior->fresh()), 'refusal_class' => $caught ? get_class($caught) : null]);
    expect($caught)->toBeInstanceOf(EloAdmissionRefused::class)->and($after)->toBe($before);
});

it('extends untouched CFB prior-season lineage through its existing initialization contract', function () {
    [$home, $away, $prior, $action] = ($this->eloFixture)('CFB', 2025);
    $action->execute($prior);
    $next = CfbGame::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
        'status' => 'STATUS_SCHEDULED', 'home_score' => 0, 'away_score' => 12,
        'season' => 2026, 'week' => 1, 'season_type' => 'regular', 'game_date' => '2026-09-05', 'game_time' => '12:00:00']);
    $next = ObservedCfbGameFixture::observe($next, '2026-09-05T12:00:00Z');
    $next->update(['status' => 'STATUS_FINAL']);
    $before = ($this->eloRows)('CFB');
    $result = $action->execute($next);
    $after = ($this->eloRows)('CFB');
    ($this->eloTrace)('CFB-untouched-prior', ['before' => $before, 'result' => $result, 'after' => $after]);
    expect($result['skipped'])->toBeFalse()->and($after['cfb_elo_ratings'])->toHaveCount(4)
        ->and($after['cfb_elo_season_initializations'])->toHaveCount(4);
});

it('refuses a wrong-league model whose ID collides with a real CFB game', function () {
    [$home, $away, $game, $action] = ($this->eloFixture)('CFB');
    $nbaHome = Team::factory()->create(['elo_rating' => 1500]);
    $nbaAway = Team::factory()->create(['elo_rating' => 1500]);
    $wrong = Game::factory()->create(['home_team_id' => $nbaHome->id, 'away_team_id' => $nbaAway->id,
        'status' => 'STATUS_FINAL', 'home_score' => 0, 'away_score' => 12,
        'season' => 2026, 'season_type' => '2', 'game_date' => '2026-09-05', 'game_time' => '12:00:00']);
    expect($wrong->id)->toBe($game->id);
    $before = ['CFB' => ($this->eloRows)('CFB'), 'NBA' => ($this->eloRows)('NBA')];
    $caught = null;
    try {
        $action->execute($wrong);
    } catch (EloAdmissionRefused $exception) {
        $caught = $exception;
    }
    $after = ['CFB' => ($this->eloRows)('CFB'), 'NBA' => ($this->eloRows)('NBA')];
    ($this->eloTrace)('CFB-wrong-league-ID', ['before' => $before, 'after' => $after,
        'input_class' => get_class($wrong), 'refusal_class' => $caught ? get_class($caught) : null]);
    expect($caught)->toBeInstanceOf(EloAdmissionRefused::class)->and($after)->toBe($before);
});

it('refuses a named other-connection CFB input without writing either synthetic database', function () {
    [$home, $away, $game, $action] = ($this->eloFixture)('CFB');
    $default = DB::connection();
    $name = 'frontend_cfb_selected_synthetic';
    $oldConfig = config('database.connections.'.$name);
    config(['database.connections.'.$name => ['driver' => 'sqlite', 'database' => ':memory:',
        'prefix' => '', 'foreign_key_constraints' => true]]);
    DB::purge($name);
    $selected = DB::connection($name);
    try {
        $selected->statement('PRAGMA foreign_keys = OFF');
        $tables = $default->select("SELECT name, sql FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name");
        expect(count($tables))->toBeLessThanOrEqual(500);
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
        expect($selected->select('PRAGMA foreign_key_check'))->toBe([])
            ->and($selected->getPdo())->not->toBe($default->getPdo());
        $input = CfbGame::on($name)->findOrFail($game->id);
        expect($input->getConnection())->toBe($selected);
        $before = ['default' => ($this->eloRows)('CFB', $default), 'selected' => ($this->eloRows)('CFB', $selected)];
        $caught = null;
        try {
            $action->execute($input);
        } catch (EloAdmissionRefused $exception) {
            $caught = $exception;
        }
        $after = ['default' => ($this->eloRows)('CFB', $default), 'selected' => ($this->eloRows)('CFB', $selected)];
        ($this->eloTrace)('CFB-other-connection', ['before' => $before, 'after' => $after,
            'distinct_PDOs' => $selected->getPdo() !== $default->getPdo(),
            'refusal_class' => $caught ? get_class($caught) : null]);
        expect($caught)->toBeInstanceOf(EloAdmissionRefused::class)->and($after)->toBe($before);
    } finally {
        DB::purge($name);
        config(['database.connections.'.$name => $oldConfig]);
    }
});

it('calculates the persisted final CFB result when the supplied game still caches scheduled status', function () {
    $home = CfbTeam::factory()->create(['elo_rating' => 1500]);
    $away = CfbTeam::factory()->create(['elo_rating' => 1500]);
    foreach ([$home, $away] as $team) {
        TeamSeasonAffiliation::create(['team_id' => $team->id, 'season' => 2026,
            'subdivision' => 'FBS', 'conference' => 'Test', 'source' => 'test_provider']);
    }
    $cached = CfbGame::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
        'status' => 'STATUS_SCHEDULED', 'home_score' => 0, 'away_score' => 3,
        'season' => 2026, 'week' => 1, 'season_type' => 'regular',
        'game_date' => '2026-09-05', 'game_time' => '12:00:00', 'neutral_site' => false]);
    $cached = ObservedCfbGameFixture::observe($cached, '2026-09-05T12:00:00Z');
    $connection = $cached->getConnection();
    $connection->table($cached->getTable())->where('id', $cached->id)->update(['status' => 'STATUS_FINAL']);
    $before = ($this->eloRows)('CFB');
    $currentGame = (array) $connection->table($cached->getTable())->where('id', $cached->id)->first();
    $cachedGame = $cached->getRawOriginal();
    expect($cached->status)->toBe('STATUS_SCHEDULED')->and($currentGame['status'])->toBe('STATUS_FINAL');
    $result = (new CfbCalculateElo)->execute($cached);
    $after = ($this->eloRows)('CFB');
    ($this->eloTrace)('CFB-cached-scheduled-current-final', ['before' => $before, 'after' => $after,
        'cached_game' => $cachedGame, 'persisted_game_before_call' => $currentGame, 'result' => $result]);
    expect($result['skipped'])->toBeFalse()->and($result['home_change'])->toBeLessThan(0)
        ->and($after['cfb_elo_ratings'])->toHaveCount(2);
});

afterEach(function () {
    // Standalone migrate:fresh fixtures must not leak cached state into RefreshDatabase suites.
    RefreshDatabaseState::$migrated = false;
    RefreshDatabaseState::$inMemoryConnections = [];
    DB::disconnect();
});
