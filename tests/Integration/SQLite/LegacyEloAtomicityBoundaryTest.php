<?php

use App\Exceptions\EloAdmissionRefused;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

require_once dirname(__DIR__, 2).'/Support/LegacyEloTrace.php';

beforeEach(function (): void {
    config(['elo_integrity.enabled' => false]);
    Http::preventStrayRequests();
    Mail::fake();
    Notification::fake();
});

dataset('legacy shared Elo sports', ['NFL', 'NBA', 'CBB', 'WCBB']);

function legacyEloFixture(string $sport, int $homeScore = 80, int $awayScore = 70): array
{
    $teamClass = 'App\\Models\\'.$sport.'\\Team';
    $gameClass = 'App\\Models\\'.$sport.'\\Game';
    $historyClass = 'App\\Models\\'.$sport.'\\EloRating';
    $actionClass = 'App\\Actions\\'.$sport.'\\CalculateElo';
    $home = $teamClass::factory()->create(['elo_rating' => 1500]);
    $away = $teamClass::factory()->create(['elo_rating' => 1500]);
    $game = $gameClass::factory()->create([
        'home_team_id' => $home->id, 'away_team_id' => $away->id,
        'status' => 'STATUS_FINAL', 'home_score' => $homeScore, 'away_score' => $awayScore,
        'season' => 2026, 'season_type' => 2,
    ]);

    return [$home, $away, $game, $historyClass, new $actionClass];
}

function legacyEloRows($home, $away, string $historyClass): array
{
    $history = new $historyClass;

    return [
        'teams' => DB::table($home->getTable())->whereIn('id', [$home->id, $away->id])->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        'history' => DB::table($history->getTable())->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
    ];
}

it('rolls back every legacy team and history row when the second history insert fails', function (string $sport): void {
    [$home, $away, $game, $historyClass, $action] = legacyEloFixture($sport);
    $before = legacyEloRows($home, $away, $historyClass);
    $event = 'eloquent.creating: '.$historyClass;
    $originalDispatcher = Model::getEventDispatcher();
    $ownedDispatcher = clone $originalDispatcher;
    Model::setEventDispatcher($ownedDispatcher);
    $ownedDispatcher->listen($event, function ($history) use ($away): void {
        if ((int) $history->team_id === (int) $away->id) {
            throw new RuntimeException('Owned second-history failure');
        }
    });
    $caught = null;
    try {
        $action->execute($game);
    } catch (RuntimeException $exception) {
        $caught = $exception;
    } finally {
        Model::setEventDispatcher($originalDispatcher);
    }
    legacyEloTrace('shared-rollback-'.$sport, ['before' => $before, 'after' => legacyEloRows($home, $away, $historyClass), 'error' => $caught?->getMessage()]);
    expect($caught?->getMessage())->toBe('Owned second-history failure');
    expect(legacyEloRows($home, $away, $historyClass))->toBe($before);
})->with('legacy shared Elo sports');

it('uses current persisted ratings rather than preloaded legacy team relations', function (string $sport): void {
    [$home, $away, $game, $historyClass, $action] = legacyEloFixture($sport);
    $game->load(['homeTeam', 'awayTeam']);
    $home->newQuery()->whereKey($home->id)->update(['elo_rating' => 1700]);
    $away->newQuery()->whereKey($away->id)->update(['elo_rating' => 1300]);
    $expected = $action->previewChanges($game, 1700, 1300);
    $actual = $action->execute($game);
    legacyEloTrace('shared-current-'.$sport, ['expected' => $expected, 'result' => $actual, 'after' => legacyEloRows($home, $away, $historyClass)]);
    expect($actual['home_new_elo'])->toBe($expected['home_new_elo']);
    expect($actual['away_new_elo'])->toBe($expected['away_new_elo']);
    expect((int) $home->fresh()->elo_rating)->toBe($expected['home_new_elo']);
    expect((int) $away->fresh()->elo_rating)->toBe($expected['away_new_elo']);
})->with('legacy shared Elo sports');

it('refuses a one-sided legacy pair instead of reporting the game already calculated', function (string $sport): void {
    [$home, $away, $game, $historyClass, $action] = legacyEloFixture($sport);
    $fields = ['team_id' => $home->id, 'game_id' => $game->id, 'season' => 2026, 'week' => 1,
        'date' => $game->game_date, 'game_date' => $game->game_date, 'elo_rating' => 1510, 'elo_change' => 10];
    $historyClass::create(array_intersect_key($fields, array_flip((new $historyClass)->getFillable())));
    $before = legacyEloRows($home, $away, $historyClass);
    $caught = null;
    try {
        $action->execute($game);
    } catch (RuntimeException $exception) {
        $caught = $exception;
    }
    legacyEloTrace('shared-partial-'.$sport, ['before' => $before, 'after' => legacyEloRows($home, $away, $historyClass), 'error' => $caught?->getMessage()]);
    expect($caught)->toBeInstanceOf(RuntimeException::class);
    expect(legacyEloRows($home, $away, $historyClass))->toBe($before);
})->with('legacy shared Elo sports');

it('preserves the observed zero-score calculation then requires cutover before complete-pair reuse', function (string $sport): void {
    [$home, $away, $game, $historyClass, $action] = legacyEloFixture($sport, 0, 12);
    $expected = $action->previewChanges($game, 1500, 1500);
    $first = $action->execute($game);
    legacyEloTrace('shared-zero-'.$sport, ['expected' => $expected, 'result' => $first, 'after' => legacyEloRows($home, $away, $historyClass)]);
    expect($first['home_new_elo'])->toBe($expected['home_new_elo']);
    expect($first['away_new_elo'])->toBe($expected['away_new_elo']);
    expect($historyClass::query()->where('game_id', $game->id)->count())->toBe(2);
    $beforeReplay = legacyEloRows($home, $away, $historyClass);
    $refusal = null;
    $replay = null;
    try {
        $replay = $action->execute($game);
    } catch (EloAdmissionRefused $exception) {
        $refusal = $exception;
    }
    legacyEloTrace('shared-complete-replay-'.$sport, ['before' => $beforeReplay, 'result' => $replay,
        'refusal' => $refusal?->context(), 'after' => legacyEloRows($home, $away, $historyClass)]);
    expect($refusal)->toBeInstanceOf(EloAdmissionRefused::class)
        ->and($refusal?->reason)->toBe('legacy_unreceipted_history_requires_cutover')
        ->and($replay)->toBeNull()->and($game->getConnection()->transactionLevel())->toBe(0)
        ->and($game->getConnection()->getPdo()->inTransaction())->toBeFalse();
    expect(legacyEloRows($home, $away, $historyClass))->toBe($beforeReplay);
})->with('legacy shared Elo sports');
