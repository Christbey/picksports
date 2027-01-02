<?php

use App\Actions\CBB\GenerateCanonicalPrediction;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CanonicalPrediction;
use App\Models\CBB\Game;
use App\Models\CBB\Team;
use App\Models\SportEvent;
use App\Services\Predictions\Readiness\MissingPredictionTeams;
use App\Services\Predictions\Readiness\PredictionDeferred;
use App\Services\Predictions\Readiness\PredictionReadiness;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 10, 20)->setTime(12, 0));
    config(['prediction_readiness.mode' => 'enforce', 'prediction_readiness.store' => 'array']);
    $socket = getenv('READINESS_TEST_SOCKET');
    if ($socket && preg_match('#^/private/tmp/picksports-ready\.[a-zA-Z0-9]+/cache\.sock$#D', $socket)) {
        config(['database.redis.client' => 'phpredis', 'database.redis.readiness' => ['host' => $socket, 'port' => 0, 'database' => 0],
            'cache.stores.isolated' => ['driver' => 'redis', 'connection' => 'readiness', 'lock_connection' => 'readiness', 'prefix' => bin2hex(random_bytes(8)).':'],
            'prediction_readiness.store' => 'isolated']);
        expect(Cache::store('isolated')->put('probe', true, 60))->toBeTrue();
    }
});

function readinessFixture(int $id = 1, string $sport = 'cbb'): Game
{
    return (new Game)->forceFill(['id' => $id, 'home_team_id' => $id * 2, 'away_team_id' => $id * 2 + 1, 'season' => 2027, 'status' => 'STATUS_SCHEDULED'])
        ->setRelation('sportEvent', (new SportEvent)->forceFill(['sport' => $sport, 'starts_at' => now()->addDay()]));
}

function readinessRun(Game $game, string $sport = 'cbb', string $purpose = 'canonical'): Closure
{
    return app(PredictionReadiness::class)->candidates([$game], $sport, $purpose)->current()[1];
}

function readinessFailure(): never
{
    throw new EloAdmissionRefused('unreceipted_prior_final', [], [], ['game_id' => 8937]);
}

it('reconsiders linked teams without loading relations or querying SQL', function (string $sport) {
    $game = readinessFixture(1, $sport);
    DB::enableQueryLog();
    expect(fn () => readinessRun($game, $sport)(fn () => throw new MissingPredictionTeams('missing')))->toThrow(MissingPredictionTeams::class);
    expect(fn () => readinessRun($game, $sport)(fn () => true))->toThrow(PredictionDeferred::class);
    $game->setRelation('homeTeam', (new Team)->forceFill(['id' => 2]));
    expect(readinessRun($game, $sport)(fn () => true))->toBeTrue();
    expect(DB::getQueryLog())->toBeEmpty();
})->with(['cbb', 'wcbb', 'nba', 'wnba', 'nfl', 'mlb', 'cfb']);

it('skips 200 known failures and still runs all 150 later candidates with zero SQL', function () {
    $games = array_map(fn ($i) => readinessFixture($i), range(1, 350));
    DB::enableQueryLog();
    foreach (app(PredictionReadiness::class)->candidates(array_slice($games, 0, 200), 'cbb', 'canonical') as [$game,$run]) {
        try {
            $run(readinessFailure(...));
        } catch (EloAdmissionRefused) {
        }
    }
    $executed = [];
    $held = 0;
    foreach (app(PredictionReadiness::class)->candidates($games, 'cbb', 'canonical') as [$game,$run]) {
        try {
            $executed[] = $run(fn () => $game->id);
        } catch (PredictionDeferred) {
            $held++;
        }
    }
    expect($executed)->toBe(range(201, 350))->and($held)->toBe(200)->and(DB::getQueryLog())->toBeEmpty();
});

it('invalidates only affected teams and survives a receipt commit during failure', function () {
    $a = readinessFixture();
    $b = readinessFixture(2);
    $service = app(PredictionReadiness::class);
    $stale = readinessRun($a);
    expect(fn () => readinessRun($b)(readinessFailure(...)))->toThrow(EloAdmissionRefused::class);
    $service->receiptCommitted('cbb', 2, 100);
    expect(fn () => $stale(readinessFailure(...)))->toThrow(EloAdmissionRefused::class);
    expect(readinessRun($a)(fn () => true))->toBeTrue();
    expect(fn () => readinessRun($b)(fn () => true))->toThrow(PredictionDeferred::class);
    $service->receiptCommitted('cbb', 5, 100);
    expect(readinessRun($b)(fn () => true))->toBeTrue();
});

it('recovers on schedule changes, expiry, new model, cache loss and near tipoff', function () {
    foreach (['schedule', 'expiry', 'model', 'eviction', 'urgent'] as $i => $case) {
        $game = readinessFixture(1 + $i);
        if ($case === 'urgent') {
            $game->sportEvent->starts_at = now()->addMinutes(16);
        }
        expect(fn () => readinessRun($game)(readinessFailure(...)))->toThrow(EloAdmissionRefused::class);
        expect(fn () => readinessRun($game)(fn () => true))->toThrow(PredictionDeferred::class);
        match ($case) {
            'schedule' => $game->sportEvent->starts_at = now()->addHours(6),
            'expiry' => $this->travel(31)->minutes(),
            'model' => config(['prediction_readiness.revision' => 'next']),
            'eviction' => Cache::store(config('prediction_readiness.store'))->forget("prediction:blocked:v1:cbb:2027:{$game->id}:canonical"),
            'urgent' => $this->travel(2)->minutes(),
        };
        expect(readinessRun($game)(fn () => true))->toBeTrue();
    }
});

it('keeps failures visible, protects concurrent work and bypasses unsupported stores', function () {
    $game = readinessFixture();
    expect(fn () => readinessRun($game)(fn () => throw new RuntimeException('down')))->toThrow(RuntimeException::class, 'down');
    readinessRun($game)(function () use ($game) {
        expect(fn () => readinessRun($game)(fn () => true))->toThrow(PredictionDeferred::class);
    });
    expect(fn () => readinessRun($game)(readinessFailure(...)))->toThrow(EloAdmissionRefused::class);
    expect(readinessRun($game, 'cbb', 'refresh')(fn () => true))->toBeTrue();
    config(['prediction_readiness.mode' => 'observe']);
    expect(readinessRun($game)(fn () => true))->toBeTrue();
    config(['prediction_readiness.mode' => 'enforce', 'prediction_readiness.store' => 'database']);
    DB::enableQueryLog();
    expect(readinessRun($game)(fn () => true))->toBeTrue();
    expect(DB::getQueryLog())->toBeEmpty();
});

it('preserves the CBB coverage query count and reaches the next eligible game at limit one', function () {
    config(['prediction_lifecycle.canonical_pipeline.cbb' => true]);
    $teams = Team::factory()->count(4)->create();
    $games = [];
    foreach ([0, 2] as $offset) {
        $event = SportEvent::factory()->create(['sport' => 'cbb', 'season' => 2027, 'starts_at' => '2026-10-21 01:30:00']);
        $games[] = Game::factory()->create(['sport_event_id' => $event->id, 'season' => 2027, 'season_type' => 2, 'status' => 'STATUS_SCHEDULED', 'game_date' => '2026-10-21', 'game_time' => '01:30:00', 'home_team_id' => $teams[$offset]->id, 'away_team_id' => $teams[$offset + 1]->id]);
    }
    $calls = [];
    $this->mock(GenerateCanonicalPrediction::class)->shouldReceive('execute')->andReturnUsing(function ($game) use (&$calls, $games) {
        $calls[] = $game->id;
        if ($game->id === $games[0]->id) {
            readinessFailure();
        }

        return (new CanonicalPrediction)->forceFill(['publication_state' => 'published']);
    });
    $run = function (string $mode) {
        config(['prediction_readiness.mode' => $mode]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->artisan('sports:ensure-basketball-predictions cbb --limit=1')->assertFailed();

        return array_column(DB::getQueryLog(), 'query');
    };
    $baseline = $run('off');
    $enabled = $run('enforce');
    $repeat = $run('enforce');
    expect($baseline)->not->toBeEmpty()->and($enabled)->toBe($baseline)->and($repeat)->toBe($baseline)
        ->and($calls)->toBe([$games[0]->id, $games[0]->id, $games[1]->id]);
    app(PredictionReadiness::class)->receiptCommitted('cbb', $games[0]->home_team_id, 999);
    $run('enforce');
    expect(end($calls))->toBe($games[0]->id);
});

it('runs the generator once even if the readiness cache cannot connect', function () {
    config(['cache.stores.broken' => ['driver' => 'redis', 'connection' => 'undefined_readiness_connection'],
        'prediction_readiness.store' => 'broken']);
    $calls = 0;
    expect(readinessRun(readinessFixture())(function () use (&$calls) {
        return ++$calls;
    }))->toBe(1);
    expect($calls)->toBe(1);
});

it('does not reuse a hold after a probable starter changes', function () {
    $game = readinessFixture(1, 'mlb');
    $game->probable_home_pitcher_espn_id = '10';
    expect(fn () => readinessRun($game, 'mlb')(readinessFailure(...)))->toThrow(EloAdmissionRefused::class);
    $game->probable_home_pitcher_espn_id = '11';
    expect(readinessRun($game, 'mlb')(fn () => true))->toBeTrue();
});

it('honors a blocker written after a competing coverage pass prefetched its page', function () {
    $game = readinessFixture();
    DB::enableQueryLog();
    $first = readinessRun($game);
    $later = readinessRun($game);
    expect(fn () => $first(readinessFailure(...)))->toThrow(EloAdmissionRefused::class);
    expect(fn () => $later(fn () => true))->toThrow(PredictionDeferred::class);
    app(PredictionReadiness::class)->receiptCommitted('cbb', 2, 3);
    expect(readinessRun($game)(fn () => true))->toBeTrue()
        ->and(DB::getQueryLog())->toBeEmpty();
});

it('never suppresses a transaction failure or an untraceable missing receipt', function () {
    $game = readinessFixture();
    foreach (['prediction_input_requires_standalone_capture_before_publication', 'unreceipted_prior_final'] as $reason) {
        expect(fn () => readinessRun($game)(fn () => throw new EloAdmissionRefused($reason, [], [])))
            ->toThrow(EloAdmissionRefused::class);
        expect(readinessRun($game)(fn () => true))->toBeTrue();
    }
});
