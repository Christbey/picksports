<?php

use App\Actions\OddsApi\CBB\SyncOddsForGames;
use App\Models\CBB\Game;
use App\Models\CBB\Team;
use App\Models\GameOddsSnapshot;
use App\Models\MarketQuote;
use App\Models\SportEvent;
use App\Models\SportEventProviderMapping;
use App\Services\CBB\CbbOddsWriteGuard;
use App\Services\OddsApi\GameOddsSnapshotRecorder;
use App\Services\OddsApi\OddsApiService;
use App\Services\Sports\Exceptions\SportEventIdentityConflict;
use App\Support\SportsViewCache;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->travelTo('2026-12-09 10:00:00');
    Http::preventStrayRequests();
});
afterEach(fn () => $this->travelBack());

function cbbOddsGame(?SportEvent $canonical = null, ?string $old = null): Game
{
    $start = now('UTC')->addDay()->setTime(18, 0);

    return Game::factory()->create([
        'espn_uid' => null, 'sport_event_id' => $canonical?->id,
        'home_team_id' => Team::factory()->create(['school' => 'Home School', 'mascot' => 'Home', 'espn_id' => 10000 + Team::count() + 1])->id,
        'away_team_id' => Team::factory()->create(['school' => 'Away School', 'mascot' => 'Away', 'espn_id' => 10000 + Team::count() + 1])->id,
        'season' => 2027, 'season_type' => '2', 'status' => 'STATUS_SCHEDULED',
        'game_date' => $start->toDateString(), 'game_time' => $start->format('H:i:s'),
        'odds_api_event_id' => $old, 'odds_data' => null, 'odds_updated_at' => null,
    ])->fresh();
}

function cbbOddsMap(SportEvent $event, string $provider, string $id): SportEventProviderMapping
{
    return SportEventProviderMapping::factory()->create(['sport_event_id' => $event->id, 'provider' => $provider, 'provider_event_id' => $id, 'provider_uid' => null]);
}

function cbbOddsPacket(string $id = 'incoming-alias'): array
{
    return ['id' => $id, 'home_team' => 'Home School Home', 'away_team' => 'Away School Away',
        'commence_time' => now('UTC')->addDay()->setTime(18, 0)->toIso8601String(),
        'bookmakers' => [['key' => 'test-book', 'title' => 'Test Book', 'last_update' => now()->toIso8601String(),
            'markets' => [['key' => 'spreads', 'outcomes' => [
                ['name' => 'Home School Home', 'point' => -2.5, 'price' => -110],
                ['name' => 'Away School Away', 'point' => 2.5, 'price' => -110],
            ]]],
        ]]];
}

function cbbOddsAction(array $packet, ?GameOddsSnapshotRecorder $recorder = null): SyncOddsForGames
{
    $api = Mockery::mock(OddsApiService::class)->makePartial();
    $api->shouldReceive('getOdds')->once()->with('basketball_ncaab')->andReturn([$packet]);
    $api->shouldReceive('mappedEspnTeamName')->with('basketball_ncaab', 'Home School Home')->andReturn('Home School Home');
    $api->shouldReceive('mappedEspnTeamName')->with('basketball_ncaab', 'Away School Away')->andReturn('Away School Away');

    return new SyncOddsForGames($api, app(SportsViewCache::class), $recorder);
}

function cbbOddsPreservedRows(): array
{
    return collect(['cbb_games', 'sport_events', 'sport_event_provider_mappings', 'game_odds_snapshots', 'market_quotes', 'predictions'])
        ->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()])->all();
}

it('preserves unconfigured canonical identity while atomically storing normal CBB odds', function () {
    $game = cbbOddsGame();
    expect(cbbOddsAction(cbbOddsPacket())->execute())->toBe(1)
        ->and($game->fresh()->sport_event_id)->toBeNull()
        ->and($game->fresh()->odds_api_event_id)->toBe('incoming-alias')
        ->and(GameOddsSnapshot::count())->toBe(1)
        ->and(MarketQuote::count())->toBe(2)
        ->and(SportEvent::count())->toBe(0)
        ->and(SportEventProviderMapping::count())->toBe(0);
    Http::assertNothingSent();
});

it('accepts a proved same-event alias without projecting canonical metadata or changing either mapping', function () {
    $event = SportEvent::factory()->create(['sport' => 'cbb']);
    $game = cbbOddsGame($event, 'old-alias');
    cbbOddsMap($event, 'odds_api', 'old-alias');
    cbbOddsMap($event, 'odds_api', 'incoming-alias');
    $before = cbbOddsPreservedRows();
    expect(cbbOddsAction(cbbOddsPacket())->execute())->toBe(1)
        ->and($game->fresh()->odds_api_event_id)->toBe('incoming-alias');
    $after = cbbOddsPreservedRows();
    expect($after['sport_events'])->toBe($before['sport_events'])
        ->and($after['sport_event_provider_mappings'])->toBe($before['sport_event_provider_mappings'])
        ->and($after['predictions'])->toBe($before['predictions'])
        ->and(GameOddsSnapshot::count())->toBe(1)->and(MarketQuote::count())->toBe(2);
});

it('keeps same-ID dedup and unmapped replacement behavior', function (bool $replace) {
    $game = cbbOddsGame(null, $replace ? 'old-unmapped' : 'incoming-alias');
    expect(cbbOddsAction(cbbOddsPacket())->execute())->toBe(1)
        ->and(cbbOddsAction(cbbOddsPacket())->execute())->toBe(1)
        ->and($game->fresh()->odds_api_event_id)->toBe('incoming-alias')
        ->and(GameOddsSnapshot::count())->toBe(1)->and(MarketQuote::count())->toBe(2);
})->with([false, true]);

it('uses a uniquely mapped ESPN owner without implicitly attaching a null canonical pointer', function () {
    $event = SportEvent::factory()->create(['sport' => 'cbb']);
    $game = cbbOddsGame();
    cbbOddsMap($event, 'espn', $game->espn_event_id);
    cbbOddsMap($event, 'odds_api', 'incoming-alias');
    $before = cbbOddsPreservedRows();
    expect(cbbOddsAction(cbbOddsPacket())->execute())->toBe(1)
        ->and($game->fresh()->sport_event_id)->toBeNull()
        ->and(cbbOddsPreservedRows()['sport_events'])->toBe($before['sport_events'])
        ->and(cbbOddsPreservedRows()['sport_event_provider_mappings'])->toBe($before['sport_event_provider_mappings']);
});

it('refuses incompatible owners before any snapshot or quote recorder is invoked', function (string $case) {
    $event = SportEvent::factory()->create(['sport' => 'cbb']);
    $foreign = SportEvent::factory()->create(['sport' => $case === 'wrong-sport' ? 'nba' : 'cbb']);
    $game = cbbOddsGame($case === 'unknown-owner' ? null : $event, $case === 'old-conflict' ? 'old-alias' : null);
    if ($case === 'old-conflict') {
        cbbOddsMap($foreign, 'odds_api', 'old-alias');
    } else {
        cbbOddsMap($foreign, 'odds_api', 'incoming-alias');
    }
    $recorder = Mockery::mock(GameOddsSnapshotRecorder::class);
    $recorder->shouldNotReceive('record');
    $before = cbbOddsPreservedRows();
    expect(fn () => cbbOddsAction(cbbOddsPacket(), $recorder)->execute())->toThrow(SportEventIdentityConflict::class);
    expect(cbbOddsPreservedRows())->toBe($before);
})->with(['foreign-owner', 'wrong-sport', 'unknown-owner', 'old-conflict']);

it('refuses a competing Game claim even when the provider mapping is absent', function () {
    $game = cbbOddsGame();
    $other = cbbOddsGame(null, 'incoming-alias');
    $before = cbbOddsPreservedRows();
    expect(fn () => app(CbbOddsWriteGuard::class)->persist($game, 'incoming-alias', fn () => throw new LogicException('Recorder must not run.')))
        ->toThrow(SportEventIdentityConflict::class);
    expect(cbbOddsPreservedRows())->toBe($before)->and($other->fresh()->odds_api_event_id)->toBe('incoming-alias');
});

it('refuses matched context drift before local writes', function (string $field) {
    $game = cbbOddsGame();
    DB::table('cbb_games')->where('id', $game->id)->update([$field => $field === 'status' ? 'STATUS_IN_PROGRESS' : '20:00:00']);
    $before = cbbOddsPreservedRows();
    expect(fn () => app(CbbOddsWriteGuard::class)->persist($game, 'incoming-alias', fn () => throw new LogicException('Recorder must not run.')))
        ->toThrow(SportEventIdentityConflict::class);
    expect(cbbOddsPreservedRows())->toBe($before);
})->with(['status', 'game_time']);

it('rolls observations and projection back when local callbacks corrupt identity or refuse a save', function (string $case) {
    $event = SportEvent::factory()->create(['sport' => 'cbb']);
    $foreign = SportEvent::factory()->create(['sport' => 'cbb']);
    $game = cbbOddsGame($event);
    $mapping = cbbOddsMap($event, 'odds_api', 'incoming-alias');
    $before = cbbOddsPreservedRows();
    $original = Game::getEventDispatcher();
    $dispatcher = clone $original;
    Game::setEventDispatcher($dispatcher);
    if ($case === 'refuse-save') {
        $dispatcher->listen('eloquent.updating: '.Game::class, fn () => false);
    } else {
        $dispatcher->listen('eloquent.created: '.GameOddsSnapshot::class, function () use ($case, $game, $mapping, $foreign, $event) {
            match ($case) {
                'mapping' => DB::table('sport_event_provider_mappings')->where('id', $mapping->id)->update(['sport_event_id' => $foreign->id]),
                'game' => DB::table('cbb_games')->where('id', $game->id)->update(['status' => 'STATUS_FINAL']),
                'event' => DB::table('sport_events')->where('id', $event->id)->update(['status' => 'source-tamper']),
                'throw' => throw new RuntimeException('synthetic quote boundary failure'),
            };
        });
    }
    try {
        expect(fn () => cbbOddsAction(cbbOddsPacket())->execute())->toThrow(RuntimeException::class);
    } finally {
        Game::setEventDispatcher($original);
    }
    expect(cbbOddsPreservedRows())->toBe($before);
})->with(['mapping', 'game', 'event', 'throw', 'refuse-save']);

it('preserves the nonempty zero provider identifier when rejecting duplicate claims', function () {
    $game = cbbOddsGame();
    cbbOddsGame(null, '0');
    $before = cbbOddsPreservedRows();
    expect(fn () => app(CbbOddsWriteGuard::class)->persist($game, '0', fn () => throw new LogicException('must not run')))->toThrow(SportEventIdentityConflict::class);
    expect(cbbOddsPreservedRows())->toBe($before);
});

it('refuses owned projection mutation and leaked callback frames while permitting balanced nesting', function (string $case) {
    $game = cbbOddsGame();
    $before = cbbOddsPreservedRows();
    $original = Game::getEventDispatcher();
    $dispatcher = clone $original;
    Game::setEventDispatcher($dispatcher);
    $entry = DB::transactionLevel();
    $dispatcher->listen('eloquent.updating: '.Game::class, function (Game $saving) use ($case) {
        if ($case === 'data') {
            $saving->odds_data = ['unrelated' => 77];
        }
        if ($case === 'time') {
            $saving->odds_updated_at = now()->addHour();
        }
        if ($case === 'leak') {
            DB::beginTransaction();
        }
        if ($case === 'balanced') {
            DB::transaction(fn () => DB::table('cbb_games')->where('id', $saving->id)->count());
        }
    });
    try {
        if ($case === 'balanced') {
            expect(cbbOddsAction(cbbOddsPacket())->execute())->toBe(1)->and(GameOddsSnapshot::count())->toBe(1);
        } else {
            expect(fn () => cbbOddsAction(cbbOddsPacket())->execute())->toThrow(SportEventIdentityConflict::class);
            expect(cbbOddsPreservedRows())->toBe($before);
        }
        expect(DB::transactionLevel())->toBe($entry);
    } finally {
        Game::setEventDispatcher($original);
    }
})->with(['data', 'time', 'leak', 'balanced']);

it('refuses storage-distinct object versus list projection changes', function (bool $numeric) {
    $game = cbbOddsGame();
    $before = cbbOddsPreservedRows();
    $intended = ['nested' => $numeric ? (object) ['0' => 'observed'] : []];
    $changed = ['nested' => $numeric ? ['observed'] : (object) []];
    expect(fn () => app(CbbOddsWriteGuard::class)->persist($game, 'typed-json', function (Game $locked) use ($intended, $changed): array {
        $projection = ['odds_api_event_id' => 'typed-json', 'odds_data' => $intended, 'odds_updated_at' => now()->toImmutable()];
        $locked->update(array_replace($projection, ['odds_data' => $changed]));

        return $projection;
    }))->toThrow(SportEventIdentityConflict::class, 'projection_changed');
    expect(cbbOddsPreservedRows())->toBe($before);
})->with([false, true]);

it('seals after wildcard committing listeners and rolls the entire observation back', function () {
    $game = cbbOddsGame();
    $before = cbbOddsPreservedRows();
    $connection = DB::connection();
    $original = $connection->getEventDispatcher();
    $dispatcher = clone $original;
    $connection->setEventDispatcher($dispatcher);
    $dispatcher->listen('Illuminate\\Database\\Events\\*', function ($eventName, $events) use ($game) {
        $event = $events[0] ?? null;
        if ($event instanceof TransactionCommitting && $event->connection === DB::connection()) {
            DB::table('cbb_games')->where('id', $game->id)->update(['odds_data' => json_encode(['late' => true])]);
        }
    });
    try {
        expect(fn () => cbbOddsAction(cbbOddsPacket())->execute())->toThrow(SportEventIdentityConflict::class, 'projection_changed');
    } finally {
        $connection->setEventDispatcher($original);
    }
    expect(cbbOddsPreservedRows())->toBe($before)->and(DB::transactionLevel())->toBe(0);
});

it('never rolls a replacement PDO back when a local writer loses ownership', function () {
    $game = cbbOddsGame();
    $before = cbbOddsPreservedRows();
    $connection = DB::connection();
    $captured = $connection->getPdo();
    $peer = DB::build(config('database.connections.'.config('database.default')));
    // A different physical owner, same disposable synthetic schema/config.
    $foreign = $peer->getPdo();
    $foreign->beginTransaction();
    try {
        expect(fn () => app(CbbOddsWriteGuard::class)->persist($game, 'never-committed', function (Game $locked) use ($connection, $foreign): array {
            $projection = ['odds_api_event_id' => 'never-committed', 'odds_data' => [], 'odds_updated_at' => now()->toImmutable()];
            $locked->update($projection);
            $connection->setPdo($foreign);

            return $projection;
        }))->toThrow(SportEventIdentityConflict::class, 'owner_changed');
        expect($foreign->inTransaction())->toBeTrue()->and($captured->inTransaction())->toBeFalse();
    } finally {
        if ($foreign->inTransaction()) {
            $foreign->rollBack();
        }
        $connection->setPdo($captured);
    }
    expect(cbbOddsPreservedRows())->toBe($before);
});

it('bounds inherited owner-loss cleanup to its acknowledged marker without rolling the caller transaction back', function () {
    $game = cbbOddsGame();
    $connection = DB::connection();
    $captured = $connection->getPdo();
    $peer = DB::build(config('database.connections.'.config('database.default')));
    $foreign = $peer->getPdo();
    $foreign->beginTransaction();
    $connection->beginTransaction();
    DB::table('cbb_games')->where('id', $game->id)->update(['home_score' => 7]);
    $game = $game->fresh();
    try {
        expect(fn () => app(CbbOddsWriteGuard::class)->persist($game, 'never-committed', function (Game $locked) use ($connection, $foreign): array {
            $projection = ['odds_api_event_id' => 'never-committed', 'odds_data' => [], 'odds_updated_at' => now()->toImmutable()];
            $locked->update($projection);
            $connection->setPdo($foreign);

            return $projection;
        }))->toThrow(SportEventIdentityConflict::class, 'owner_changed');
        $query = $captured->prepare('SELECT home_score, odds_api_event_id FROM cbb_games WHERE id=?');
        $query->execute([$game->id]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        $query->closeCursor();
        expect($captured->inTransaction())->toBeTrue()->and($foreign->inTransaction())->toBeTrue()
            ->and((int) $row['home_score'])->toBe(7)->and($row['odds_api_event_id'])->toBeNull();
    } finally {
        // The caller, not the guard, explicitly ends its still-live outer owner.
        // A changed Connection binding is a reconciliation boundary, not a
        // claim that its framework counters were restored by the operation.
        if ($captured->inTransaction()) {
            $captured->rollBack();
        }
        if ($foreign->inTransaction()) {
            $foreign->rollBack();
        }
        $connection->setPdo($captured);
    }
});

function cbbWeakOddsGame(): Game
{
    $game = cbbOddsGame();
    $game->homeTeam->update(['school' => 'Separate Northern College', 'mascot' => 'Falcons', 'abbreviation' => 'Home']);
    $game->awayTeam->update(['school' => 'Separate Southern College', 'mascot' => 'Tigers', 'abbreviation' => 'Away']);

    return $game->fresh();
}

function cbbSelectionPacket(string $home = 'Home School Home', string $away = 'Away School Away'): array
{
    $packet = cbbOddsPacket();
    $packet['home_team'] = $home;
    $packet['away_team'] = $away;
    $packet['bookmakers'][0]['markets'][0]['outcomes'][0]['name'] = $home;
    $packet['bookmakers'][0]['markets'][0]['outcomes'][1]['name'] = $away;

    return $packet;
}

function cbbSelectionAction(array $packet, ?string $home = null, ?string $away = null, ?GameOddsSnapshotRecorder $recorder = null): SyncOddsForGames
{
    $api = Mockery::mock(OddsApiService::class)->makePartial();
    $api->shouldReceive('getOdds')->once()->with('basketball_ncaab')->andReturn([$packet]);
    $api->shouldReceive('mappedEspnTeamName')->with('basketball_ncaab', $packet['home_team'])->andReturn($home);
    $api->shouldReceive('mappedEspnTeamName')->with('basketball_ncaab', $packet['away_team'])->andReturn($away);

    return new SyncOddsForGames($api, app(SportsViewCache::class), $recorder);
}

it('prefers the unique exact pair over an earlier candidate that also passes the real fuzzy predicate', function () {
    // Shape established by retained104043 replay: both unmapped, both fuzzy,
    // only the later candidate exact on BOTH sides; not original-writer proof.
    $weak = cbbWeakOddsGame();
    $exact = cbbOddsGame();
    $packet = cbbSelectionPacket();
    $api = app(OddsApiService::class);
    expect($api->fuzzyMatchTeams($packet['home_team'], $packet['away_team'], ['Separate Northern College', 'Falcons', 'Home'], ['Separate Southern College', 'Tigers', 'Away'], 85, null))->toBeTrue();
    expect(cbbSelectionAction($packet)->execute())->toBe(1)
        ->and($weak->fresh()->odds_api_event_id)->toBeNull()
        ->and($exact->fresh()->odds_api_event_id)->toBe('incoming-alias')
        ->and(GameOddsSnapshot::sole()->game_id)->toBe($exact->id);
});

it('never treats an absent mapped side as paired identity authority', function (bool $partial) {
    cbbWeakOddsGame();
    $packet = cbbSelectionPacket('Home School Home', 'Completely Unrelated Opponent');
    $recorder = Mockery::mock(GameOddsSnapshotRecorder::class);
    $recorder->shouldNotReceive('record');
    $before = cbbOddsPreservedRows();
    expect(cbbSelectionAction($packet, $partial ? 'Separate Northern College Falcons' : null, null, $recorder)->execute())->toBe(0);
    expect(cbbOddsPreservedRows())->toBe($before);
})->with([false, true]);

it('holds ambiguous exact mapped or fuzzy pairs before any observation is recorded', function (string $tier) {
    if ($tier === 'fuzzy') {
        $weak = cbbWeakOddsGame();
        cbbOddsGame()->update(['home_team_id' => $weak->home_team_id, 'away_team_id' => $weak->away_team_id]);
    } else {
        cbbOddsGame();
        cbbOddsGame();
    }
    $packet = $tier === 'mapped' ? cbbSelectionPacket('Provider Home Label', 'Provider Away Label') : cbbSelectionPacket();
    $recorder = Mockery::mock(GameOddsSnapshotRecorder::class);
    $recorder->shouldNotReceive('record');
    $before = cbbOddsPreservedRows();
    expect(cbbSelectionAction($packet, $tier === 'mapped' ? 'Home School Home' : null, $tier === 'mapped' ? 'Away School Away' : null, $recorder)->execute())->toBe(0);
    expect(cbbOddsPreservedRows())->toBe($before);
})->with(['exact', 'mapped', 'fuzzy']);

it('retains a unique complete mapped alias and unique full fuzzy pair', function (bool $mapped) {
    $game = $mapped ? cbbOddsGame() : cbbWeakOddsGame();
    $packet = $mapped ? cbbSelectionPacket('Provider Home Label', 'Provider Away Label') : cbbSelectionPacket();
    expect(cbbSelectionAction($packet, $mapped ? 'Home School Home' : null, $mapped ? 'Away School Away' : null)->execute())->toBe(1)
        ->and(GameOddsSnapshot::sole()->game_id)->toBe($game->id)
        ->and($game->fresh()->odds_api_event_id)->toBe('incoming-alias');
})->with([false, true]);

it('holds a raw exact pair that contradicts a different fully validated declared pair', function (bool $partial) {
    $exact = cbbOddsGame();
    $mapped = cbbWeakOddsGame();
    if ($partial) {
        $mapped->update(['away_team_id' => $exact->away_team_id]);
    }
    $recorder = Mockery::mock(GameOddsSnapshotRecorder::class);
    $recorder->shouldNotReceive('record');
    $before = cbbOddsPreservedRows();
    expect(cbbSelectionAction(cbbSelectionPacket(), 'Separate Northern College Falcons', $partial ? null : 'Separate Southern College Tigers', $recorder)->execute())->toBe(0);
    expect(cbbOddsPreservedRows())->toBe($before);
})->with([false, true]);

it('refuses empty raw sides and keeps the existing six-hour time tolerance', function (string $case) {
    $game = cbbOddsGame();
    $packet = cbbSelectionPacket();
    if ($case === 'time') {
        $packet['commence_time'] = now('UTC')->addDay()->setTime(5, 0)->toIso8601String();
    } else {
        $packet[$case] = '   ';
    }
    $before = cbbOddsPreservedRows();
    expect(cbbSelectionAction($packet)->execute())->toBe(0);
    expect(cbbOddsPreservedRows())->toBe($before)->and($game->fresh()->odds_api_event_id)->toBeNull();
})->with(['home_team', 'away_team', 'time']);

it('accepts one explicit alias only when the opposite raw side is independently exact', function () {
    $game = cbbOddsGame();
    $packet = cbbSelectionPacket('Provider Home Label', 'Away School Away');
    expect(cbbSelectionAction($packet, 'Home School Home', null)->execute())->toBe(1)
        ->and(GameOddsSnapshot::sole()->game_id)->toBe($game->id)
        ->and($game->fresh()->odds_api_event_id)->toBe('incoming-alias');
});

it('seals current rows without invoking a query listener armed by committing callbacks', function () {
    $game = cbbOddsGame();
    $before = cbbOddsPreservedRows();
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $original = $connection->getEventDispatcher();
    $dispatcher = clone $original;
    $connection->setEventDispatcher($dispatcher);
    $armed = false;
    $changed = false;
    $dispatcher->listen(TransactionCommitting::class, function ($event) use ($connection, &$armed) {
        if ($event->connection === $connection) {
            $armed = true;
        }
    });
    $dispatcher->listen(QueryExecuted::class, function ($event) use ($connection, $pdo, $game, &$armed, &$changed) {
        if ($armed && ! $changed && $event->connection === $connection && str_starts_with(strtolower($event->sql), 'select *') && str_contains($event->sql, 'cbb_games')) {
            $changed = true;
            $q = $pdo->prepare('UPDATE cbb_games SET odds_data=? WHERE id=?');
            $q->execute([json_encode(['late_query' => true]), $game->id]);
            $q->closeCursor();
        }
    });
    try {
        expect(cbbOddsAction(cbbOddsPacket())->execute())->toBe(1);
    } finally {
        $connection->setEventDispatcher($original);
    }
    // MySQL JSON reorders object properties. Sort maps only, retaining list
    // order and strict scalar types in the complete intended projection.
    $sortMaps = function (mixed $value) use (&$sortMaps): mixed {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map($sortMaps, $value);
    };
    $after = cbbOddsPreservedRows();
    expect($armed)->toBeTrue()->and($changed)->toBeFalse()
        ->and($game->fresh()->odds_api_event_id)->toBe('incoming-alias')
        ->and($sortMaps($game->fresh()->odds_data))->toBe($sortMaps(app(OddsApiService::class)->extractOddsData(cbbOddsPacket())))
        ->and(GameOddsSnapshot::count())->toBe(1)->and(MarketQuote::count())->toBe(2)
        ->and($after['sport_events'])->toBe($before['sport_events'])
        ->and($after['sport_event_provider_mappings'])->toBe($before['sport_event_provider_mappings'])
        ->and($after['predictions'])->toBe($before['predictions'])
        ->and(DB::transactionLevel())->toBe(0);

});
