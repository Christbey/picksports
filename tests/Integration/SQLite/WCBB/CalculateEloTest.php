<?php

use App\Actions\WCBB\CalculateElo;
use App\Exceptions\EloAdmissionRefused;
use App\Models\SportEloWriterGate;
use App\Models\WCBB\EloRating;
use App\Models\WCBB\Game;
use App\Models\WCBB\Team;
use App\Services\WCBB\EloRebuild;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\StandaloneEloTestCase;
use Tests\Support\ManagedEloBaselineFixture;

uses(StandaloneEloTestCase::class);

uses()->group('wcbb', 'elo');

beforeEach(function () {
    $this->homeTeam = Team::factory()->create(['elo_rating' => 1500]);
    $this->awayTeam = Team::factory()->create(['elo_rating' => 1500]);
});

it('calculates elo for a completed game', function () {
    $game = Game::factory()->create([
        'home_team_id' => $this->homeTeam->id,
        'away_team_id' => $this->awayTeam->id,
        'status' => 'STATUS_FINAL',
        'home_score' => 80,
        'away_score' => 70,
        'season' => 2026,
        'game_date' => now()->toDateString(),
    ]);

    $action = new CalculateElo;
    $result = $action->execute($game);

    expect($result['skipped'])->toBeFalse();
    expect($result['home_change'])->toBeGreaterThan(0);
    expect($result['away_change'])->toBeLessThan(0);
});

it('persists elo rating on the team model', function () {
    $game = Game::factory()->create([
        'home_team_id' => $this->homeTeam->id,
        'away_team_id' => $this->awayTeam->id,
        'status' => 'STATUS_FINAL',
        'home_score' => 80,
        'away_score' => 70,
        'season' => 2026,
        'game_date' => now()->toDateString(),
    ]);

    $action = new CalculateElo;
    $result = $action->execute($game);

    $this->homeTeam->refresh();
    $this->awayTeam->refresh();

    expect($this->homeTeam->elo_rating)->toBe($result['home_new_elo']);
    expect($this->awayTeam->elo_rating)->toBe($result['away_new_elo']);
    expect($this->homeTeam->elo_rating)->toBeGreaterThan(1500);
    expect($this->awayTeam->elo_rating)->toBeLessThan(1500);
});

it('saves elo history records', function () {
    $game = Game::factory()->create([
        'home_team_id' => $this->homeTeam->id,
        'away_team_id' => $this->awayTeam->id,
        'status' => 'STATUS_FINAL',
        'home_score' => 80,
        'away_score' => 70,
        'season' => 2026,
        'game_date' => now()->toDateString(),
    ]);

    $action = new CalculateElo;
    $action->execute($game);

    expect(EloRating::count())->toBe(2);
    expect(EloRating::where('team_id', $this->homeTeam->id)->exists())->toBeTrue();
    expect(EloRating::where('team_id', $this->awayTeam->id)->exists())->toBeTrue();
});

it('cascades elo across multiple games', function () {
    ManagedEloBaselineFixture::admit('wcbb', 2026, [$this->homeTeam->id, $this->awayTeam->id]);

    // First game: home wins
    $game1 = Game::factory()->create([
        'home_team_id' => $this->homeTeam->id,
        'away_team_id' => $this->awayTeam->id,
        'status' => 'STATUS_FINAL',
        'home_score' => 80,
        'away_score' => 70,
        'season' => 2026, 'season_type' => 2,
        'game_date' => now()->subDay()->toDateString(), 'game_time' => '12:00:00',
    ]);

    $action = new CalculateElo;
    $action->execute($game1);

    $this->homeTeam->refresh();
    $this->awayTeam->refresh();
    $eloAfterGame1Home = $this->homeTeam->elo_rating;
    $eloAfterGame1Away = $this->awayTeam->elo_rating;

    // Second game: away wins (revenge)
    $game2 = Game::factory()->create([
        'home_team_id' => $this->homeTeam->id,
        'away_team_id' => $this->awayTeam->id,
        'status' => 'STATUS_FINAL',
        'home_score' => 65,
        'away_score' => 75,
        'season' => 2026, 'season_type' => 2,
        'game_date' => now()->toDateString(), 'game_time' => '12:00:00',
    ]);

    $action->execute($game2);

    $this->homeTeam->refresh();
    $this->awayTeam->refresh();

    // After game 2, home team should have lost some rating from game 1 gains
    expect($this->homeTeam->elo_rating)->toBeLessThan($eloAfterGame1Home);
    expect($this->awayTeam->elo_rating)->toBeGreaterThan($eloAfterGame1Away);

    expect(EloRating::count())->toBe(4); // 2 per game
});

function wcbbRebuildFixture(): array
{
    Http::preventStrayRequests();
    config(['elo_integrity.enabled' => false, 'elo_integrity.enabled_sports.wcbb' => false]);
    $a = Team::factory()->create(['elo_rating' => 999]);
    $b = Team::factory()->create(['elo_rating' => 888]);
    $c = Team::factory()->create(['elo_rating' => 777]);
    $makeGame = fn ($home, $away, $season, $date, $homeScore, $awayScore) => Game::factory()->create([
        'home_team_id' => $home->id, 'away_team_id' => $away->id, 'sport_event_id' => null,
        'season' => $season, 'season_type' => '2', 'week' => 1, 'status' => 'STATUS_FINAL',
        'game_date' => $date, 'game_time' => '18:00:00', 'neutral_site' => true,
        'home_score' => $homeScore, 'away_score' => $awayScore,
    ]);
    $prior = $makeGame($a, $b, 2026, '2026-03-01', 70, 60);
    foreach ([[$a, 1600], [$b, 1400]] as [$team, $rating]) {
        EloRating::create(['team_id' => $team->id, 'game_id' => $prior->id, 'season' => 2026,
            'game_date' => '2026-03-01', 'elo_rating' => $rating, 'elo_change' => 0]);
    }
    // Insert the later game first so primary-key order cannot substitute for chronology.
    $second = $makeGame($a, $c, 2027, '2026-12-02', 65, 75);
    $first = $makeGame($a, $b, 2027, '2026-12-01', 80, 70);
    foreach ([[$a, 1200], [$b, 1800]] as [$team, $rating]) {
        EloRating::create(['team_id' => $team->id, 'game_id' => $first->id, 'season' => 2027,
            'game_date' => '2026-12-01', 'elo_rating' => $rating, 'elo_change' => 0]);
    }

    return compact('a', 'b', 'c', 'prior', 'first', 'second');
}

function wcbbRebuildStoredRows(): array
{
    $rows = [];
    foreach (['wcbb_teams', 'wcbb_games', 'wcbb_elo_ratings', 'sport_events', 'sport_elo_writer_gates',
        'sport_elo_entity_heads', 'sport_elo_season_initializations', 'sport_elo_applications', 'sport_elo_application_effects',
        'nba_teams', 'nba_games', 'nba_elo_ratings', 'nfl_teams', 'nfl_games', 'nfl_elo_ratings',
        'cbb_teams', 'cbb_games', 'cbb_elo_ratings'] as $table) {
        $rows[$table] = DB::table($table)
            ->orderBy($table === 'sport_elo_writer_gates' ? 'sport' : 'id')->get()
            ->map(fn ($row) => (array) $row)->all();
    }

    return $rows;
}

it('rebuilds only target WCBB history from regressed prior closers and chronological pure previews', function () {
    $f = wcbbRebuildFixture();
    foreach (['NBA', 'NFL', 'CBB'] as $sport) {
        $teamClass = 'App\\Models\\'.$sport.'\\Team';
        $gameClass = 'App\\Models\\'.$sport.'\\Game';
        $historyClass = 'App\\Models\\'.$sport.'\\EloRating';
        $home = $teamClass::factory()->create(['elo_rating' => 1711]);
        $away = $teamClass::factory()->create(['elo_rating' => 1289]);
        $game = $gameClass::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
            'season' => 2026, 'status' => 'STATUS_FINAL', 'home_score' => 20, 'away_score' => 10]);
        foreach ([[$home, 1711], [$away, 1289]] as [$team, $rating]) {
            $row = ['team_id' => $team->id, 'game_id' => $game->id, 'season' => 2026,
                'date' => '2026-03-01', 'week' => 1, 'elo_rating' => $rating, 'elo_change' => 0];
            $historyClass::create(array_intersect_key($row, array_flip((new $historyClass)->getFillable())));
        }
    }
    $before = wcbbRebuildStoredRows();
    $service = app(EloRebuild::class);
    $plan = $service->inspect(2027);
    expect(wcbbRebuildStoredRows())->toBe($before)
        ->and($plan['prior_closers'])->toBe(2)
        ->and($plan['default_teams'])->toBe(1)
        ->and($plan['games'])->toBe([$f['first']->id, $f['second']->id]);
    $baselines = collect($plan['baselines'])->keyBy('team_id');
    expect($baselines[$f['a']->id]['initial_rating'])->toBe(1570)
        ->and($baselines[$f['b']->id]['initial_rating'])->toBe(1430)
        ->and($baselines[$f['c']->id]['initial_rating'])->toBe(1500);
    $calculator = new CalculateElo;
    $first = $calculator->previewChanges($f['first'], 1570, 1430);
    $second = $calculator->previewChanges($f['second'], $first['home_new_elo'], 1500);
    $service->apply(2027, $plan['fingerprint'], 'synthetic-reviewed-wcbb-rebuild');
    $after = wcbbRebuildStoredRows();
    expect((int) $f['a']->fresh()->elo_rating)->toBe($second['home_new_elo'])
        ->and((int) $f['b']->fresh()->elo_rating)->toBe($first['away_new_elo'])
        ->and((int) $f['c']->fresh()->elo_rating)->toBe($second['away_new_elo']);
    $history = EloRating::where('season', 2027)->orderBy('id')->get();
    expect($history->count())->toBe(4)
        ->and($history->pluck('game_id')->all())->toBe([$f['first']->id, $f['first']->id, $f['second']->id, $f['second']->id])
        ->and((float) $history[0]->elo_rating)->toBe((float) $first['home_new_elo'])
        ->and((float) $history[1]->elo_rating)->toBe((float) $first['away_new_elo'])
        ->and((float) $history[2]->elo_rating)->toBe((float) $second['home_new_elo'])
        ->and((float) $history[3]->elo_rating)->toBe((float) $second['away_new_elo']);
    foreach (array_keys($before) as $table) {
        if (! in_array($table, ['wcbb_teams', 'wcbb_elo_ratings'], true)) {
            expect($after[$table])->toBe($before[$table]);
        }
    }
    expect(EloRating::where('season', 2026)->orderBy('id')->get()->map(fn ($r) => $r->getRawOriginal())->all())
        ->toBe(array_values(array_filter($before['wcbb_elo_ratings'], fn ($r) => (int) $r['season'] === 2026)));
});

it('refuses stale or unsafe WCBB rebuilds atomically', function (string $failure) {
    $f = wcbbRebuildFixture();
    $service = app(EloRebuild::class);
    $plan = $service->inspect(2027);
    match ($failure) {
        'stale_projection' => $f['a']->update(['elo_rating' => 1001]),
        'corrected_source' => $f['first']->update(['home_score' => 81]),
        'malformed_pair' => EloRating::where('season', 2026)->where('team_id', $f['b']->id)->delete(),
        'same_clock_participant' => Game::factory()->create(['home_team_id' => $f['a']->id, 'away_team_id' => $f['c']->id,
            'sport_event_id' => null, 'season' => 2027, 'season_type' => '2', 'status' => 'STATUS_FINAL',
            'home_score' => 80, 'away_score' => 70, 'game_date' => '2026-12-01', 'game_time' => '18:00:00']),
        'missing_facts' => $f['first']->update(['home_score' => null]),
        'managed_gate' => SportEloWriterGate::whereKey('wcbb')->update(['mode' => 'active', 'generation' => 2]),
    };
    $before = wcbbRebuildStoredRows();
    $apply = fn () => $service->apply(2027, $plan['fingerprint'], 'synthetic-reviewed-wcbb-rebuild');
    if ($failure === 'malformed_pair') {
        expect($apply)->toThrow(EloAdmissionRefused::class, 'wcbb_rebuild_prior_pair');
    } else {
        expect($apply)->toThrow($failure === 'missing_facts' ? DomainException::class : RuntimeException::class);
    }
    expect(wcbbRebuildStoredRows())->toBe($before);
})->with(['stale_projection', 'corrected_source', 'malformed_pair', 'same_clock_participant', 'missing_facts', 'managed_gate']);

it('refuses an inherited WCBB rebuild transaction without ending its caller frame', function () {
    wcbbRebuildFixture();
    $service = app(EloRebuild::class);
    $plan = $service->inspect(2027);
    $connection = DB::connection();
    $connection->beginTransaction();
    try {
        $before = wcbbRebuildStoredRows();
        expect(fn () => $service->apply(2027, $plan['fingerprint'], 'synthetic-reviewed-wcbb-rebuild'))
            ->toThrow(RuntimeException::class);
        expect($connection->transactionLevel())->toBe(1)
            ->and($connection->getPdo()->inTransaction())->toBeTrue()
            ->and(wcbbRebuildStoredRows())->toBe($before);
    } finally {
        $connection->rollBack();
    }
});

it('previews the WCBB rebuild command without writes and requires an explicit review reference to apply', function () {
    wcbbRebuildFixture();
    $before = wcbbRebuildStoredRows();
    $this->artisan('wcbb:calculate-elo', ['--season' => 2027, '--rebuild' => true])->assertSuccessful();
    expect(wcbbRebuildStoredRows())->toBe($before);
    $plan = app(EloRebuild::class)->inspect(2027);
    $this->artisan('wcbb:calculate-elo', ['--season' => 2027, '--apply-rebuild' => $plan['fingerprint']])->assertFailed();
    expect(wcbbRebuildStoredRows())->toBe($before);
});

it('rolls back a WCBB rebuild when a committing listener changes its sealed source', function () {
    wcbbRebuildFixture();
    $service = app(EloRebuild::class);
    $plan = $service->inspect(2027);
    $before = wcbbRebuildStoredRows();
    $connection = DB::connection();
    $original = $connection->getEventDispatcher();
    $dispatcher = clone $original;
    $hits = 0;
    $dispatcher->listen(TransactionCommitting::class, function ($event) use ($connection, &$hits): void {
        if ($event->connection === $connection && ++$hits === 1) {
            DB::table('wcbb_games')->where('season', 2027)->update(['home_score' => 81]);
        }
    });
    $connection->setEventDispatcher($dispatcher);
    try {
        expect(fn () => $service->apply(2027, $plan['fingerprint'], 'synthetic-reviewed-wcbb-commit-source'))
            ->toThrow(RuntimeException::class);
    } finally {
        $connection->setEventDispatcher($original);
    }
    expect($hits)->toBeGreaterThanOrEqual(1)->and(wcbbRebuildStoredRows())->toBe($before);
});

it('rolls back an unowned WCBB team field rewritten by a rating update listener', function () {
    $f = wcbbRebuildFixture();
    $service = app(EloRebuild::class);
    $plan = $service->inspect(2027);
    $before = wcbbRebuildStoredRows();
    $original = Team::getEventDispatcher();
    Team::setEventDispatcher(clone $original);
    $hits = 0;
    Team::updated(function (Team $team) use ($f, &$hits): void {
        if ($team->id === $f['a']->id) {
            $hits++;
            DB::table('wcbb_teams')->where('id', $team->id)->update(['conference' => 'Unowned callback rewrite']);
        }
    });
    try {
        expect(fn () => $service->apply(2027, $plan['fingerprint'], 'synthetic-reviewed-wcbb-team-seal'))
            ->toThrow(RuntimeException::class);
    } finally {
        Team::setEventDispatcher($original);
    }
    expect($hits)->toBe(1)->and(wcbbRebuildStoredRows())->toBe($before);
});

it('refuses a WCBB rebuild with unobserved current neutral-site facts', function () {
    $f = wcbbRebuildFixture();
    $f['first']->update(['neutral_site' => null]);
    $before = wcbbRebuildStoredRows();
    expect(fn () => app(EloRebuild::class)->inspect(2027))
        ->toThrow(EloAdmissionRefused::class, 'wcbb_rebuild_current_neutral_unobserved');
    expect(wcbbRebuildStoredRows())->toBe($before);
});
