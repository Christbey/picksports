<?php

use App\Actions\MLB\CalculateElo;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CBB\Team;
use App\Models\NFL\EloRating;
use App\Models\NFL\Game;
use App\Models\SportEloApplication;
use App\Models\SportEloEntityHead;
use App\Models\SportEloSeasonInitialization;
use App\Models\SportEloWriterGate;
use App\Services\Sports\Elo\EloBaselineAdmission;
use App\Services\Sports\Elo\EloSeasonRollover;
use App\Services\Sports\Elo\EloSportRegistry;
use App\Services\Sports\Elo\EloWriterCapabilities;
use App\Services\Sports\Elo\EloWriteTargetIdentity;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;
use Tests\Support\EloClockFixture;

uses(StandaloneEloTestCase::class);

beforeEach(fn () => EloClockFixture::prepare());

function rolloverEloFixture(string $sport): array
{
    app()->instance(EloWriterCapabilities::class, new class extends EloWriterCapabilities
    {
        public function supports(string $sport, int $protocol): bool
        {
            return in_array($sport, ['nfl', 'nba', 'mlb', 'cbb', 'wcbb'], true) && $protocol === 1;
        }
    });
    config(['elo_integrity.enabled' => true]);
    $definition = app(EloSportRegistry::class)->resolve($sport, 'team');
    SportEloWriterGate::whereKey($sport)->update(['mode' => 'admitting', 'calculation_version' => $definition['version'],
        'configuration_hash' => $definition['configuration_hash'], 'drain_reference' => 'synthetic-rollover-drain', 'drain_verified_at' => now()->subMinute()]);
    $class = $definition['entity_model'];
    $home = $class::factory()->create(['elo_rating' => 1500]);
    $away = $class::factory()->create(['elo_rating' => 1500]);
    $admission = app(EloBaselineAdmission::class);
    $report = $admission->inspect($sport, 2026, 'team', [$home->id, $away->id]);
    $admission->apply($sport, 2026, 'team', [$home->id, $away->id], $report['fingerprint'], 'synthetic-baseline');
    config(['elo_integrity.write_target_fingerprints.'.$sport => app(EloWriteTargetIdentity::class)->describe(DB::connection())['fingerprint']]);
    SportEloWriterGate::whereKey($sport)->update(['mode' => 'active']);

    return [$home, $away];
}

it('records an empty-season rollover exactly once instead of relying on any game history marker', function (string $sport) {
    [$home, $away] = rolloverEloFixture($sport);
    expect(Artisan::call($sport.':calculate-elo', ['--season' => 2027, '--regress' => true]))->toBe(0);
    $before = [SportEloEntityHead::get()->toArray(), SportEloSeasonInitialization::get()->toArray(), $home->fresh()->getAttributes(), $away->fresh()->getAttributes()];
    expect(Artisan::call($sport.':calculate-elo', ['--season' => 2027, '--regress' => true]))->toBe(0)
        ->and(SportEloSeasonInitialization::where('kind', 'season_rollover')->count())->toBe(2)
        ->and([SportEloEntityHead::get()->toArray(), SportEloSeasonInitialization::get()->toArray(), $home->fresh()->getAttributes(), $away->fresh()->getAttributes()])->toBe($before);
    if ($sport === 'nfl') {
        expect(EloRating::where('season', 2027)->where('week', 0)->count())->toBe(2);
    }
})->with(['nfl', 'cbb', 'wcbb']);

it('rejects a factor change and skipped season while retaining the prior rollover evidence', function () {
    rolloverEloFixture('cbb');
    $service = app(EloSeasonRollover::class);
    $service->execute('cbb', 2027, ['team' => '0.3']);
    $before = [SportEloEntityHead::get()->toArray(), SportEloSeasonInitialization::get()->toArray()];
    expect(fn () => $service->execute('cbb', 2027, ['team' => '0.4']))->toThrow(RuntimeException::class)
        ->and(fn () => $service->execute('cbb', 2029, ['team' => '0.3']))->toThrow(InvalidArgumentException::class)
        ->and([SportEloEntityHead::get()->toArray(), SportEloSeasonInitialization::get()->toArray()])->toBe($before);
});

it('refuses a partially admitted roster before creating any season transitions', function () {
    rolloverEloFixture('cbb');
    Team::factory()->create(['elo_rating' => 1500]);
    expect(fn () => app(EloSeasonRollover::class)->execute('cbb', 2027, ['team' => '0.3']))->toThrow(RuntimeException::class);
    expect(SportEloSeasonInitialization::where('kind', 'season_rollover')->count())->toBe(0)
        ->and(SportEloEntityHead::where('season', 2027)->count())->toBe(0);
});

it('keeps all receipts and projections atomic when a rollover entity write fails', function () {
    [$home, $away] = rolloverEloFixture('nfl');
    $before = [SportEloEntityHead::get()->toArray(), SportEloSeasonInitialization::get()->toArray()];
    App\Models\NFL\Team::saving(function ($team) use ($away) {
        if ($team->id === $away->id) {
            throw new RuntimeException('synthetic rollover failure');
        }
    });
    try {
        expect(fn () => app(EloSeasonRollover::class)->execute('nfl', 2027, ['team' => '0.3']))->toThrow(RuntimeException::class, 'synthetic rollover');
    } finally {
        App\Models\NFL\Team::flushEventListeners();
    }
    expect([SportEloEntityHead::get()->toArray(), SportEloSeasonInitialization::get()->toArray()])->toBe($before)
        ->and(EloRating::count())->toBe(0)->and(SportEloApplication::count())->toBe(0);
});

it('requires an explicit coordinated MLB season and refuses the old imperative action bypass', function () {
    [$home] = rolloverEloFixture('mlb');
    expect(Artisan::call('mlb:apply-offseason-regression'))->toBe(1)
        ->and(fn () => (new CalculateElo)->applyTeamRegression($home))->toThrow(RuntimeException::class)
        ->and(SportEloSeasonInitialization::where('kind', 'season_rollover')->count())->toBe(0);
});

it('refuses rollover after a predecessor source correction before changing any entity', function () {
    [$home, $away] = rolloverEloFixture('nfl');
    $game = Game::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
        'season' => 2026, 'week' => 1, 'season_type' => '2', 'status' => 'STATUS_FINAL',
        'game_date' => '2026-10-01', 'game_time' => '18:00:00', 'home_score' => 20, 'away_score' => 10]);
    (new App\Actions\NFL\CalculateElo)->execute($game);
    Game::whereKey($game->id)->update(['away_score' => 30]);
    $before = [SportEloEntityHead::get()->toArray(), SportEloSeasonInitialization::get()->toArray()];
    expect(fn () => app(EloSeasonRollover::class)->execute('nfl', 2027, ['team' => '0.3']))->toThrow(RuntimeException::class, 'predecessor')
        ->and([SportEloEntityHead::get()->toArray(), SportEloSeasonInitialization::get()->toArray()])->toBe($before);
});

it('offers an NBA zero-factor dry run and applies only the exact reviewed whole plan once', function () {
    [$home, $away] = rolloverEloFixture('nba');
    $arguments = ['sport' => 'nba', '--season' => 2027, '--team-factor' => '0'];
    $before = [SportEloEntityHead::get()->toArray(), SportEloSeasonInitialization::get()->toArray()];
    expect(Artisan::call('sports:rollover-elo', $arguments))->toBe(0);
    $plan = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($plan['dry_run'])->toBeTrue()->and($plan['factors']['team'])->toBe('0.0000000')
        ->and([SportEloEntityHead::get()->toArray(), SportEloSeasonInitialization::get()->toArray()])->toBe($before);
    expect(Artisan::call('sports:rollover-elo', [...$arguments, '--apply' => true, '--fingerprint' => $plan['fingerprint']]))->toBe(0)
        ->and(SportEloSeasonInitialization::where('kind', 'season_rollover')->count())->toBe(2)
        ->and($home->fresh()->elo_rating)->toBe(1500)->and($away->fresh()->elo_rating)->toBe(1500);
    expect(Artisan::call('sports:rollover-elo', $arguments))->toBe(0);
    $again = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect(Artisan::call('sports:rollover-elo', [...$arguments, '--apply' => true, '--fingerprint' => $again['fingerprint']]))->toBe(0)
        ->and(SportEloSeasonInitialization::where('kind', 'season_rollover')->count())->toBe(2);
});

it('refuses stale roster context or factor fingerprints before an operator transition', function (bool $factorChanged) {
    [$home] = rolloverEloFixture('nba');
    $arguments = ['sport' => 'nba', '--season' => 2027, '--team-factor' => '0'];
    expect(Artisan::call('sports:rollover-elo', $arguments))->toBe(0);
    $plan = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    if ($factorChanged) {
        $arguments['--team-factor'] = '0.3';
    } else {
        App\Models\NBA\Team::factory()->create(['elo_rating' => 1500]);
    }
    expect(Artisan::call('sports:rollover-elo', [...$arguments, '--apply' => true, '--fingerprint' => $plan['fingerprint']]))->toBe(1)
        ->and(SportEloSeasonInitialization::where('kind', 'season_rollover')->count())->toBe(0)
        ->and(SportEloEntityHead::where('season', 2027)->count())->toBe(0);
})->with([true, false]);

function scopedCbbRolloverFixture(): array
{
    [$home, $away] = rolloverEloFixture('cbb');
    $alreadyCurrent = Team::factory()->create(['elo_rating' => 1500]);
    SportEloWriterGate::whereKey('cbb')->update(['mode' => 'admitting']);
    $admission = app(EloBaselineAdmission::class);
    $report = $admission->inspect('cbb', 2027, 'team', [$alreadyCurrent->id]);
    $admission->apply('cbb', 2027, 'team', [$alreadyCurrent->id], $report['fingerprint'], 'synthetic-current-cohort');
    SportEloWriterGate::whereKey('cbb')->update(['mode' => 'active']);
    $inactive = Team::factory()->create(['elo_rating' => 1234]); // Not a game participant; no fabricated baseline.

    return [$home, $away, $alreadyCurrent, $inactive];
}

it('rolls exactly the reviewed CBB scope alongside current baselines and inactive registry rows then permits real forward games', function () {
    [$home, $away, $current, $inactive] = scopedCbbRolloverFixture();
    $service = app(EloSeasonRollover::class);
    $preserved = [$current->fresh()->getRawOriginal(), $inactive->fresh()->getRawOriginal(), SportEloEntityHead::where('entity_id', $current->id)->firstOrFail()->getRawOriginal(), SportEloSeasonInitialization::where('entity_id', $current->id)->firstOrFail()->getRawOriginal()];
    expect(fn () => $service->inspect('cbb', 2027, ['team' => '0']))->toThrow(RuntimeException::class)
        ->and(fn () => $service->inspect('cbb', 2027, ['team' => '0'], [$home->id, $current->id]))->toThrow(RuntimeException::class);
    $arguments = ['sport' => 'cbb', '--season' => 2027, '--team-factor' => '0', '--team-ids' => $away->id.','.$home->id];
    $before = [SportEloEntityHead::get()->toArray(), SportEloSeasonInitialization::get()->toArray()];
    expect(Artisan::call('sports:rollover-elo', $arguments))->toBe(0);
    $plan = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($plan['dry_run'])->toBeTrue()->and($plan['selection']['entity_ids'])->toBe([$home->id, $away->id])
        ->and([SportEloEntityHead::get()->toArray(), SportEloSeasonInitialization::get()->toArray()])->toBe($before);
    // An unrelated new registry row does not widen or invalidate an explicit scope.
    Team::factory()->create(['elo_rating' => 1222]);
    expect(Artisan::call('sports:rollover-elo', [...$arguments, '--apply' => true, '--fingerprint' => $plan['fingerprint']]))->toBe(0)
        ->and(SportEloSeasonInitialization::where('kind', 'season_rollover')->count())->toBe(2);
    $receipt = SportEloSeasonInitialization::where('kind', 'season_rollover')->firstOrFail();
    $selection = $receipt->evidence['reviewed_selection'];
    $selectionKeys = array_keys($selection);
    sort($selectionKeys, SORT_STRING);
    expect($selectionKeys)->toBe(['entity_ids', 'entity_type', 'version']);
    expect($selection['version'])->toBe($plan['selection']['version']);
    expect($selection['entity_type'])->toBe($plan['selection']['entity_type']);
    expect($selection['entity_ids'])->toBe($plan['selection']['entity_ids'])
        ->and($receipt->evidence['reviewed_plan_fingerprint'])->toBe($plan['fingerprint'])
        ->and([$current->fresh()->getRawOriginal(), $inactive->fresh()->getRawOriginal(), SportEloEntityHead::where('entity_id', $current->id)->firstOrFail()->getRawOriginal(), SportEloSeasonInitialization::where('entity_id', $current->id)->firstOrFail()->getRawOriginal()])->toBe($preserved);
    $again = $service->inspect('cbb', 2027, ['team' => '0'], [$home->id, $away->id]);
    $stable = [SportEloEntityHead::get()->toArray(), SportEloSeasonInitialization::get()->toArray()];
    expect($service->execute('cbb', 2027, ['team' => '0'], $again['fingerprint'], [$home->id, $away->id])['changed_entities'])->toBe(0)
        ->and([SportEloEntityHead::get()->toArray(), SportEloSeasonInitialization::get()->toArray()])->toBe($stable);
    $game = App\Models\CBB\Game::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $current->id, 'season' => 2027, 'season_type' => '2', 'status' => 'STATUS_FINAL', 'home_score' => 80, 'away_score' => 70, 'game_date' => '2026-12-01', 'game_time' => '18:00:00']);
    (new App\Actions\CBB\CalculateElo)->execute($game);
    expect(SportEloApplication::where('sport', 'cbb')->where('game_id', $game->id)->count())->toBe(1)
        ->and(SportEloEntityHead::where('entity_id', $inactive->id)->exists())->toBeFalse();
});

it('refuses unsafe CBB scoped inputs without changing default rollover behavior or any ledger', function (string $problem) {
    [$home, $away] = rolloverEloFixture('cbb');
    $ids = match ($problem) {
        'empty' => [], 'duplicate' => [$home->id, $home->id], 'zero' => [0], 'string' => [(string) $home->id],
        'over budget' => range(1, 101), 'missing' => [$home->id, 999999], 'other sport' => [$home->id],
    };
    $before = [SportEloEntityHead::get()->toArray(), SportEloSeasonInitialization::get()->toArray()];
    expect(fn () => app(EloSeasonRollover::class)->inspect($problem === 'other sport' ? 'nfl' : 'cbb', 2027, ['team' => '0'], $ids))->toThrow($problem === 'missing' ? RuntimeException::class : InvalidArgumentException::class)
        ->and([SportEloEntityHead::get()->toArray(), SportEloSeasonInitialization::get()->toArray()])->toBe($before);
})->with(['empty', 'duplicate', 'zero', 'string', 'over budget', 'missing', 'other sport']);

it('binds selected IDs and factor to the reviewed CBB plan and requires an explicit fingerprint', function () {
    [$home, $away] = rolloverEloFixture('cbb');
    $service = app(EloSeasonRollover::class);
    $single = $service->inspect('cbb', 2027, ['team' => '0'], [$home->id]);
    expect(fn () => $service->execute('cbb', 2027, ['team' => '0'], null, [$home->id]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $service->execute('cbb', 2027, ['team' => '0'], $single['fingerprint'], [$home->id, $away->id]))->toThrow(RuntimeException::class)
        ->and(fn () => $service->execute('cbb', 2027, ['team' => '0.3'], $single['fingerprint'], [$home->id]))->toThrow(RuntimeException::class)
        ->and(SportEloSeasonInitialization::where('kind', 'season_rollover')->count())->toBe(0);
});

it('keeps prior-season pending source closure mandatory in a selected CBB transition', function () {
    [$home, $away] = rolloverEloFixture('cbb');
    App\Models\CBB\Game::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id, 'season' => 2026, 'season_type' => '2', 'status' => 'STATUS_FINAL', 'home_score' => 80, 'away_score' => 70, 'game_date' => '2026-03-01', 'game_time' => '18:00:00']);
    $before = [SportEloEntityHead::get()->toArray(), SportEloSeasonInitialization::get()->toArray()];
    expect(fn () => app(EloSeasonRollover::class)->inspect('cbb', 2027, ['team' => '0'], [$home->id]))->toThrow(EloAdmissionRefused::class)
        ->and([SportEloEntityHead::get()->toArray(), SportEloSeasonInitialization::get()->toArray()])->toBe($before);
});

it('rolls a failed selected CBB persistence operation back without changing unselected baselines', function () {
    [$home, $away, $current] = scopedCbbRolloverFixture();
    $service = app(EloSeasonRollover::class);
    $plan = $service->inspect('cbb', 2027, ['team' => '0.3'], [$home->id, $away->id]);
    $before = [Team::get()->map->getRawOriginal()->all(), SportEloEntityHead::get()->toArray(), SportEloSeasonInitialization::get()->toArray()];
    $original = Team::getEventDispatcher();
    $dispatcher = clone $original;
    $dispatcher->listen('eloquent.saving: '.Team::class, function ($team) use ($away) {
        if ($team->id === $away->id) {
            throw new RuntimeException('selected fixture write failure');
        }
    });
    Team::setEventDispatcher($dispatcher);
    try {
        expect(fn () => $service->execute('cbb', 2027, ['team' => '0.3'], $plan['fingerprint'], [$home->id, $away->id]))->toThrow(RuntimeException::class, 'selected fixture write failure');
    } finally {
        Team::setEventDispatcher($original);
    }
    expect([Team::get()->map->getRawOriginal()->all(), SportEloEntityHead::get()->toArray(), SportEloSeasonInitialization::get()->toArray()])->toBe($before);
});

it('does not turn an unselected registry row into an exemption when it becomes a real CBB game participant', function () {
    [$home, , , $inactive] = scopedCbbRolloverFixture();
    $service = app(EloSeasonRollover::class);
    $plan = $service->inspect('cbb', 2027, ['team' => '0'], [$home->id]);
    $service->execute('cbb', 2027, ['team' => '0'], $plan['fingerprint'], [$home->id]);
    $game = App\Models\CBB\Game::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $inactive->id, 'season' => 2027, 'season_type' => '2', 'status' => 'STATUS_FINAL', 'home_score' => 80, 'away_score' => 70, 'game_date' => '2026-12-01', 'game_time' => '18:00:00']);
    $before = [Team::get()->map->getRawOriginal()->all(), SportEloEntityHead::get()->toArray(), SportEloSeasonInitialization::get()->toArray()];
    expect(fn () => (new App\Actions\CBB\CalculateElo)->execute($game))->toThrow(RuntimeException::class)
        ->and(SportEloApplication::where('sport', 'cbb')->where('game_id', $game->id)->count())->toBe(0)
        ->and([Team::get()->map->getRawOriginal()->all(), SportEloEntityHead::get()->toArray(), SportEloSeasonInitialization::get()->toArray()])->toBe($before);
});

it('rejects malformed scoped CLI identities before touching a managed cohort', function () {
    [$home] = rolloverEloFixture('cbb');
    $before = [SportEloEntityHead::get()->toArray(), SportEloSeasonInitialization::get()->toArray()];
    foreach (['', '0', '01', '1,', '1, 2', '9999999999999999999999', $home->id.','.$home->id] as $ids) {
        expect(Artisan::call('sports:rollover-elo', ['sport' => 'cbb', '--season' => 2027, '--team-factor' => '0', '--team-ids' => $ids]))->toBe(1);
    }
    expect(Artisan::call('sports:rollover-elo', ['sport' => 'nfl', '--season' => 2027, '--team-factor' => '0', '--team-ids' => (string) $home->id]))->toBe(1)
        ->and([SportEloEntityHead::get()->toArray(), SportEloSeasonInitialization::get()->toArray()])->toBe($before);
});
