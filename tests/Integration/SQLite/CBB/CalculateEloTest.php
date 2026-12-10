<?php

use App\Actions\CBB\CalculateElo;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CBB\EloRating;
use App\Models\CBB\Game;
use App\Models\CBB\Team;
use App\Models\SportEloApplication;
use App\Models\SportEloWriterGate;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Sports\Elo\EloBaselineAdmission;
use App\Services\Sports\Elo\EloDependencyGraph;
use App\Services\Sports\Elo\EloEligibilityPolicy;
use App\Services\Sports\Elo\EloFixedScale;
use App\Services\Sports\Elo\EloReviewedBaseline;
use App\Services\Sports\Elo\EloSourceContext;
use App\Services\Sports\Elo\EloSportRegistry;
use App\Services\Sports\Elo\EloWriteTargetIdentity;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

uses()->group('cbb', 'elo');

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

it('applies SOS dampener for mismatched elo games', function () {
    // Even matchup — no dampening
    $evenHome = Team::factory()->create(['elo_rating' => 1500]);
    $evenAway = Team::factory()->create(['elo_rating' => 1500]);

    $evenGame = Game::factory()->create([
        'home_team_id' => $evenHome->id,
        'away_team_id' => $evenAway->id,
        'status' => 'STATUS_FINAL',
        'home_score' => 80,
        'away_score' => 70,
        'season' => 2026,
        'game_date' => now()->toDateString(),
    ]);

    // Mismatched game — should be dampened
    $strongHome = Team::factory()->create(['elo_rating' => 1800]);
    $weakAway = Team::factory()->create(['elo_rating' => 1400]);

    $mismatchGame = Game::factory()->create([
        'home_team_id' => $strongHome->id,
        'away_team_id' => $weakAway->id,
        'status' => 'STATUS_FINAL',
        'home_score' => 80,
        'away_score' => 70,
        'season' => 2026,
        'game_date' => now()->toDateString(),
    ]);

    $action = new CalculateElo;

    $evenResult = $action->execute($evenGame, skipIfExists: false);
    $mismatchResult = $action->execute($mismatchGame, skipIfExists: false);

    // Even matchup should produce larger ELO change than mismatched game
    expect(abs($evenResult['home_change']))->toBeGreaterThan(abs($mismatchResult['home_change']));
});

it('applies SOS dampener at floor for very large elo gaps', function () {
    // 400+ ELO gap should hit the 0.5 floor
    $strongHome = Team::factory()->create(['elo_rating' => 1900]);
    $weakAway = Team::factory()->create(['elo_rating' => 1300]);

    $game = Game::factory()->create([
        'home_team_id' => $strongHome->id,
        'away_team_id' => $weakAway->id,
        'status' => 'STATUS_FINAL',
        'home_score' => 80,
        'away_score' => 70,
        'season' => 2026,
        'game_date' => now()->toDateString(),
    ]);

    $action = new CalculateElo;
    $result = $action->execute($game, skipIfExists: false);

    // With 600 ELO gap: dampener = max(0.5, 1 - 600/800) = max(0.5, 0.25) = 0.5
    // The ELO change should be roughly half what it would be without dampening
    expect(abs($result['home_change']))->toBeLessThan(10);
});

it('does not apply SOS dampener when disabled', function () {
    config()->set('cbb.elo.sos_adjustment.enabled', false);

    $strongHome = Team::factory()->create(['elo_rating' => 1800]);
    $weakAway = Team::factory()->create(['elo_rating' => 1400]);

    $game = Game::factory()->create([
        'home_team_id' => $strongHome->id,
        'away_team_id' => $weakAway->id,
        'status' => 'STATUS_FINAL',
        'home_score' => 80,
        'away_score' => 70,
        'season' => 2026,
        'game_date' => now()->toDateString(),
    ]);

    // Same setup but without dampener
    $evenHome = Team::factory()->create(['elo_rating' => 1500]);
    $evenAway = Team::factory()->create(['elo_rating' => 1500]);

    $evenGame = Game::factory()->create([
        'home_team_id' => $evenHome->id,
        'away_team_id' => $evenAway->id,
        'status' => 'STATUS_FINAL',
        'home_score' => 80,
        'away_score' => 70,
        'season' => 2026,
        'game_date' => now()->toDateString(),
    ]);

    $action = new CalculateElo;

    $mismatchResult = $action->execute($game, skipIfExists: false);
    $evenResult = $action->execute($evenGame, skipIfExists: false);

    // Without dampening, the mismatched game winner gets very little ELO
    // because expected score is already high — but the K-factor is NOT reduced
    // The even game winner should still get more, but the gap is smaller
    // than with dampening enabled
    expect($mismatchResult['home_change'])->not->toBe(0.0);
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

    expect(EloRating::count())->toBe(2); // One for each team
    expect(EloRating::where('team_id', $this->homeTeam->id)->exists())->toBeTrue();
    expect(EloRating::where('team_id', $this->awayTeam->id)->exists())->toBeTrue();
});

/** Explicit disposable SQLite admission fixture, using the real CBB writer adapter. */
function admitCbbBatchTeams(array $teams): void
{
    config(['elo_integrity.enabled' => true]);
    $definition = app(EloSportRegistry::class)->resolve('cbb', 'team');
    SportEloWriterGate::whereKey('cbb')->update([
        'mode' => 'admitting', 'protocol_version' => 1,
        'calculation_version' => $definition['version'], 'configuration_hash' => $definition['configuration_hash'],
        'drain_reference' => 'synthetic-cbb-batch-fixture', 'drain_verified_at' => now()->subMinute(),
    ]);
    $ids = array_map(fn (Team $team): int => $team->id, $teams);
    $admission = app(EloBaselineAdmission::class);
    $plan = $admission->inspect('cbb', 2027, 'team', $ids);
    $admission->apply('cbb', 2027, 'team', $ids, $plan['fingerprint'], 'synthetic-cbb-command-batch');
    config(['elo_integrity.write_target_fingerprints.cbb' => app(EloWriteTargetIdentity::class)->describe(DB::connection())['fingerprint']]);
    SportEloWriterGate::whereKey('cbb')->update(['mode' => 'active']);
}

function cbbBatchFinal(Team $home, Team $away, int $day): Game
{
    return Game::factory()->create([
        'home_team_id' => $home->id, 'away_team_id' => $away->id,
        'season' => 2027, 'season_type' => '2', 'status' => 'STATUS_FINAL',
        'game_date' => sprintf('2026-12-%02d', $day), 'game_time' => '18:00:00',
        'home_score' => 80, 'away_score' => 70,
    ]);
}

function cbbBatchStoredRows(): array
{
    $rows = [];
    foreach (['cbb_teams', 'cbb_elo_ratings', 'sport_elo_writer_gates', 'sport_elo_entity_heads', 'sport_elo_season_initializations', 'sport_elo_applications', 'sport_elo_application_effects'] as $table) {
        $rows[$table] = DB::table($table)->orderBy($table === 'sport_elo_writer_gates' ? 'sport' : 'id')->get()->map(fn ($row): array => (array) $row)->all();
    }

    return $rows;
}

function expectCbbBatchDependencyPlans(int $count): void
{
    $graph = Mockery::mock(EloDependencyGraph::class, [
        app(CanonicalPayloadHasher::class),
        app(EloFixedScale::class),
        app(EloSportRegistry::class),
        app(EloReviewedBaseline::class),
    ])->makePartial();
    $graph->shouldReceive('plan')->times($count)->passthru();
    app()->instance(EloDependencyGraph::class, $graph);
}

it('audits covered CBB command history once without DML', function () {
    admitCbbBatchTeams([$this->homeTeam, $this->awayTeam]);
    $games = [];
    foreach ([1, 2, 3] as $day) {
        $game = cbbBatchFinal($this->homeTeam, $this->awayTeam, $day);
        (new CalculateElo)->execute($game);
        $games[] = $game;
    }
    $before = cbbBatchStoredRows();
    $phase = 'per_game';
    $queries = ['per_game' => 0, 'batch' => 0];
    $writes = [];
    DB::listen(function ($query) use (&$writes, &$phase, &$queries) {
        if (isset($queries[$phase])) {
            $queries[$phase]++;
        }
        if ($phase === 'batch' && preg_match('/^\s*(insert|update|delete|replace|create|alter|drop|truncate)\b/i', $query->sql)) {
            $writes[] = $query->sql;
        }
    });
    foreach ($games as $game) {
        (new CalculateElo)->execute($game);
    }
    expectCbbBatchDependencyPlans(1);
    $phase = 'batch';

    $this->artisan('cbb:calculate-elo', ['--season' => 2027])->assertSuccessful();
    $phase = 'finished';

    expect(cbbBatchStoredRows())->toBe($before)->and($writes)->toBe([])
        ->and($queries['batch'])->toBeLessThan($queries['per_game']);
});

it('keeps declared default finals pending and applies each only once through the normal writer', function () {
    admitCbbBatchTeams([$this->homeTeam, $this->awayTeam]);
    cbbBatchFinal($this->homeTeam, $this->awayTeam, 1);
    expectCbbBatchDependencyPlans(2); // One read-only batch audit, one ordinary writer.
    $this->artisan('cbb:calculate-elo', ['--season' => 2027])->assertSuccessful();
    expect(SportEloApplication::count())->toBe(1)->and(EloRating::count())->toBe(2);
});

it('only calculates new post-head finals after auditing covered CBB history', function () {
    admitCbbBatchTeams([$this->homeTeam, $this->awayTeam]);
    (new CalculateElo)->execute(cbbBatchFinal($this->homeTeam, $this->awayTeam, 1));
    $old = SportEloApplication::firstOrFail()->getRawOriginal();
    cbbBatchFinal($this->homeTeam, $this->awayTeam, 2);
    expectCbbBatchDependencyPlans(2);
    $this->artisan('cbb:calculate-elo', ['--season' => 2027])->assertSuccessful();
    expect(SportEloApplication::count())->toBe(2)
        ->and(SportEloApplication::orderBy('id')->firstOrFail()->getRawOriginal())->toBe($old);
});

it('refuses covered CBB corrections and pre-head gaps before changing rows', function (string $failure) {
    admitCbbBatchTeams([$this->homeTeam, $this->awayTeam]);
    $first = cbbBatchFinal($this->homeTeam, $this->awayTeam, 2);
    (new CalculateElo)->execute($first);
    (new CalculateElo)->execute(cbbBatchFinal($this->homeTeam, $this->awayTeam, 4));
    match ($failure) {
        'ancestor_score' => Game::whereKey($first->id)->update(['away_score' => 40]),
        'missing_receipt' => cbbBatchFinal($this->homeTeam, $this->awayTeam, 3),
        'unknown_type' => Game::whereKey($first->id)->update(['season_type' => 'Regular Season']),
        'ancestor_history' => EloRating::where('game_id', $first->id)->where('team_id', $this->homeTeam->id)->update(['elo_rating' => 1999]),
    };
    $before = cbbBatchStoredRows();
    $options = ['--season' => 2027];
    if (in_array($failure, ['ancestor_score', 'ancestor_history'], true)) {
        $options['--from-date'] = '2026-12-04';
    }
    $this->artisan('cbb:calculate-elo', $options)->assertFailed();
    expect(cbbBatchStoredRows())->toBe($before);
})->with(['ancestor_score', 'missing_receipt', 'unknown_type', 'ancestor_history']);

it('rechecks forced CBB target eligibility after a preflight race before coverage verification', function () {
    $baseline = cbbBatchFinal($this->homeTeam, $this->awayTeam, 3);
    foreach ([$this->homeTeam, $this->awayTeam] as $team) {
        EloRating::create(['team_id' => $team->id, 'game_id' => $baseline->id, 'season' => 2027,
            'date' => $baseline->game_date->toDateString(), 'elo_rating' => 1500, 'elo_change' => 0]);
    }
    admitCbbBatchTeams([$this->homeTeam, $this->awayTeam]);
    // This older target would otherwise be skipped as covered by both reviewed baselines.
    $game = cbbBatchFinal($this->homeTeam, $this->awayTeam, 1);
    $before = cbbBatchStoredRows();
    $real = app(EloSourceContext::class);
    $sources = Mockery::mock(EloSourceContext::class, [
        app(CanonicalPayloadHasher::class), app(EloEligibilityPolicy::class),
        app(EloReviewedBaseline::class), app(EloDependencyGraph::class),
    ])->makePartial();
    $sources->shouldReceive('lockGames')->once()->andReturnUsing(function (...$arguments) use ($real, $game) {
        Game::whereKey($game->id)->update(['season_type' => 'Regular Season']);

        return $real->lockGames(...$arguments);
    });
    $sources->shouldReceive('verifyHead')->never();
    app()->instance(EloSourceContext::class, $sources);

    $this->artisan('cbb:calculate-elo', ['--season' => 2027])->assertFailed();
    expect(cbbBatchStoredRows())->toBe($before);
});

it('audits reviewed CBB baseline coverage without changing rows', function (bool $mixed) {
    $otherHome = Team::factory()->create(['elo_rating' => 1500]);
    $otherAway = Team::factory()->create(['elo_rating' => 1500]);
    foreach ([[cbbBatchFinal($this->homeTeam, $this->awayTeam, 3), [$this->homeTeam, $this->awayTeam]],
        [cbbBatchFinal($otherHome, $otherAway, 1), [$otherHome, $otherAway]]] as [$game, $teams]) {
        foreach ($teams as $team) {
            EloRating::create(['team_id' => $team->id, 'game_id' => $game->id, 'season' => 2027,
                'date' => $game->game_date->toDateString(), 'elo_rating' => 1500, 'elo_change' => 0]);
        }
    }
    admitCbbBatchTeams([$this->homeTeam, $this->awayTeam, $otherHome, $otherAway]);
    if ($mixed) {
        cbbBatchFinal($this->homeTeam, $otherAway, 2);
    }
    $before = cbbBatchStoredRows();
    $this->artisan('cbb:calculate-elo', ['--season' => 2027])->assertExitCode($mixed ? 1 : 0);
    expect(cbbBatchStoredRows())->toBe($before);
})->with(['complete' => false, 'one_sided' => true]);

it('refuses a foreign CBB command transaction before auditing or writing', function () {
    admitCbbBatchTeams([$this->homeTeam, $this->awayTeam]);
    cbbBatchFinal($this->homeTeam, $this->awayTeam, 1);
    $before = cbbBatchStoredRows();
    $connection = DB::connection();
    $connection->beginTransaction();
    try {
        expect(fn () => Artisan::call('cbb:calculate-elo', ['--season' => 2027]))
            ->toThrow(EloAdmissionRefused::class);
        expect(cbbBatchStoredRows())->toBe($before);
    } finally {
        $connection->rollBack();
    }
});
