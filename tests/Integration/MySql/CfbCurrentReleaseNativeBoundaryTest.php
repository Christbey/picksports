<?php

use App\Actions\CFB\CalculateElo;
use App\Actions\CFB\CalculateTeamMetrics;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CalculationRelease;
use App\Models\CFB\EloRating;
use App\Models\CFB\Game;
use App\Models\CFB\Play;
use App\Models\CFB\Player;
use App\Models\CFB\PlayerInjury;
use App\Models\CFB\PlayerStat;
use App\Models\CFB\Team;
use App\Models\CFB\TeamMetric;
use App\Models\CFB\TeamSeasonAffiliation;
use App\Models\CFB\TeamStat;
use App\Models\CfbdTeamMapping;
use App\Services\CFB\Elo\CfbCurrentReleaseAuthority;
use App\Services\CFB\Elo\CfbEloContextResolver;
use App\Services\CFB\Predictions\CfbCalculationReleaseRegistrar;
use App\Services\CollegeFootballData\CollegeFootballDataService;
use App\Services\Predictions\CalculationReleaseManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\StandaloneEloTestCase;

require_once __DIR__.'/../../Fixtures/cfb_prospective_producer.php';
uses(StandaloneEloTestCase::class);

beforeEach(function (): void {
    expect(DB::connection()->getDriverName())->toBe('mysql');
    $this->travelTo(CarbonImmutable::parse('2026-09-02T12:00:00Z'));
    config(['app.code_version' => str_repeat('a', 40)]);
    Http::preventStrayRequests();
    Queue::fake();
    $this->nativePeerAlias = 'cfb_current_native_peer';
    $configuration = DB::connection()->getConfig();
    unset($configuration['name']);
    config(['database.connections.'.$this->nativePeerAlias => $configuration]);
    $this->nativePeer = DB::connection($this->nativePeerAlias);
    $this->nativePeer->getPdo()->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $sql = 'SELECT @@server_uuid AS server_uuid, DATABASE() AS database_name, CONNECTION_ID() AS session_id';
    $owner = DB::connection()->getPdo()->query($sql)->fetch(PDO::FETCH_ASSOC);
    $peer = $this->nativePeer->getPdo()->query($sql)->fetch(PDO::FETCH_ASSOC);
    expect($peer['server_uuid'])->toBe($owner['server_uuid'])->and($peer['database_name'])->toBe($owner['database_name'])
        ->and((int) $peer['session_id'])->toBeGreaterThan(0)->and((int) $peer['session_id'])->not->toBe((int) $owner['session_id'])
        ->and($this->nativePeer->getPdo())->not->toBe(DB::connection()->getPdo());
});
afterEach(function (): void {
    $peer = $this->nativePeer ?? null;
    if ($peer && $peer->transactionLevel() > 0) {
        $peer->rollBack(0);
    }
    DB::purge($this->nativePeerAlias);
    $this->travelBack();
});

function cfbNativeBlocked(Closure $operation): PDOException
{
    $error = null;
    try {
        $operation();
    } catch (PDOException $caught) {
        $error = $caught;
    }
    expect($error)->toBeInstanceOf(PDOException::class);
    $native = [];
    $chain = [];
    for ($current = $error, $depth = 0; $current !== null && $depth < 8; $current = $current->getPrevious(), $depth++) {
        $chain[] = ['class' => $current::class, 'code' => $current->getCode()];
        if ($current instanceof PDOException && is_array($current->errorInfo)) {
            $native[] = array_slice($current->errorInfo, 0, 2);
        }
    }
    // Nested Laravel transactions can wrap a lock timeout in DeadlockException.
    // Require the actual driver pair; a wrapper class or message alone is insufficient.
    fwrite(STDOUT, 'NATIVE_BLOCK_CHAIN '.json_encode(['chain' => $chain, 'native_pairs' => $native], JSON_THROW_ON_ERROR).PHP_EOL);
    expect($native)->not->toBeEmpty();
    foreach ($native as $info) {
        expect($info[0] ?? null)->toBe('HY000')->and((int) ($info[1] ?? 0))->toBe(1205);
    }

    return $error;
}

it('fences actual peer Manager closure on the release before any business or foreign-key row exists in the operation', function (string $transition): void {
    [, , , , $release] = detailsReceiptFixture();
    $peerInput = CalculationRelease::on($this->nativePeerAlias)->findOrFail($release->id);
    $manager = app(CalculationReleaseManager::class);
    $operation = fn () => $transition === 'retire' ? $manager->retire($peerInput)
        : $manager->invalidate($peerInput, 'Synthetic native peer invalidation.');
    $context = app(CfbEloContextResolver::class)->resolve();
    $authority = app(CfbCurrentReleaseAuthority::class);
    $before = $release->getAttributes();
    expect(fn () => $authority->runPrepared($authority->prepare($context->expectation->toArray(), $context->profile), function () use ($operation): void {
        // No Event/Game callback or Elo insert has started: an FK cannot explain this timeout.
        expect(EloRating::count())->toBe(0);
        cfbNativeBlocked($operation);
        throw new RuntimeException('synthetic-release-owner-rollback');
    }))->toThrow(RuntimeException::class, 'synthetic-release-owner-rollback');
    expect($release->fresh()->getAttributes())->toBe($before)->and(DB::connection()->transactionLevel())->toBe(0)
        ->and($this->nativePeer->transactionLevel())->toBe(0)->and($this->nativePeer->getPdo()->inTransaction())->toBeFalse();
    $closed = $operation();
    expect($closed->status)->toBe($transition === 'retire' ? 'retired' : 'invalidated')
        ->and($release->fresh()->status)->toBe($closed->status);
})->with(['retire', 'invalidate']);

it('fences a genuinely approved competing recovery insertion and admits the same peer registration after rollback', function (): void {
    [, , , , $origin] = detailsReceiptFixture();
    app(CalculationReleaseManager::class)->retire($origin);
    $registrar = app(CfbCalculationReleaseRegistrar::class);
    $currentId = strtolower((string) Str::ulid());
    $current = $registrar->register('1.11.2+recovery.'.$currentId, true, 'synthetic-current', 'Genuine native current child.',
        publicId: $currentId, recoveryOrigin: $origin->public_id);
    $peerId = strtolower((string) Str::ulid());
    $originalDefault = DB::getDefaultConnection();
    $peerAlias = $this->nativePeerAlias;
    $peerRegistration = function () use ($registrar, $peerId, $origin, $originalDefault, $peerAlias) {
        DB::setDefaultConnection($peerAlias);
        try {
            return $registrar->register('1.11.2+recovery.'.$peerId, true, 'synthetic-peer', 'Independent native competing child.',
                publicId: $peerId, recoveryOrigin: $origin->public_id);
        } finally {
            DB::setDefaultConnection($originalDefault);
        }
    };
    $context = app(CfbEloContextResolver::class)->resolve();
    $authority = app(CfbCurrentReleaseAuthority::class);
    expect(fn () => $authority->runPrepared($authority->prepare($context->expectation->toArray(), $context->profile), function () use ($peerRegistration): void {
        // The peer inserts only Release rows; no Game/Team/Run foreign-key lock is involved.
        cfbNativeBlocked($peerRegistration);
        throw new RuntimeException('synthetic-negative-predicate-rollback');
    }))->toThrow(RuntimeException::class, 'synthetic-negative-predicate-rollback');
    expect(CalculationRelease::where('public_id', $peerId)->count())->toBe(0)
        ->and($current->fresh()->status)->toBe('approved')->and($this->nativePeer->transactionLevel())->toBe(0);
    $competing = $peerRegistration();
    expect($competing->status)->toBe('approved')->and($competing->approved_by)->toBe('synthetic-peer');
    expect(fn () => app(CfbEloContextResolver::class)->resolve())->toThrow(EloAdmissionRefused::class, 'cfb_current_release_not_unique');
});

it('takes Release authority before actual producer Event and Game locks and releases it after rollback', function (): void {
    [$game, $event, $payload, , $release] = detailsReceiptFixture();
    $peer = $this->nativePeer;
    $owner = DB::connection();
    $peerRelease = CalculationRelease::on($this->nativePeerAlias)->findOrFail($release->id);
    $before = $game->getAttributes();
    $eventBefore = $event->fresh()->getAttributes();
    $dispatcher = Game::getEventDispatcher();
    Game::setEventDispatcher(clone $dispatcher);
    $hits = 0;
    Game::retrieved(function (Game $row) use ($game, $event, $owner, $peer, $peerRelease, &$hits): void {
        if ($row->getConnection() !== $owner || $row->id !== $game->id || $owner->transactionLevel() !== 1) {
            return;
        }
        expect(++$hits)->toBe(1);
        // Identity discovery is before Event/Game locking. Same-value native updates must still acquire X locks.
        $peer->getPdo()->exec('UPDATE sport_events SET status = status WHERE id = '.(int) $event->id);
        $peer->getPdo()->exec('UPDATE cfb_games SET home_score = home_score WHERE id = '.(int) $game->id);
        cfbNativeBlocked(fn () => app(CalculationReleaseManager::class)->invalidate($peerRelease, 'Native producer peer closure.'));
        throw new RuntimeException('synthetic-producer-order-rollback');
    });
    try {
        expect(fn () => detailsReceiptAction($payload)->execute('901'))->toThrow(RuntimeException::class, 'synthetic-producer-order-rollback');
    } finally {
        Game::setEventDispatcher($dispatcher);
    }
    expect($hits)->toBe(1)->and($game->fresh()->getAttributes())->toBe($before)
        ->and($event->fresh()->getAttributes())->toBe($eventBefore)->and($release->fresh()->status)->toBe('approved')
        ->and($owner->transactionLevel())->toBe(0)->and($peer->transactionLevel())->toBe(0);
    expect(app(CalculationReleaseManager::class)->invalidate($peerRelease, 'Same peer closure after producer rollback.')->status)->toBe('invalidated');
});

it('refuses unsupported session isolation without changing it or invoking the business callback', function (): void {
    [, , , , $release] = detailsReceiptFixture();
    $context = app(CfbEloContextResolver::class)->resolve();
    $before = $release->getAttributes();
    $pdo = DB::connection()->getPdo();
    $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    $called = false;
    try {
        $operation = function () use ($context, &$called): void {
            $authority = app(CfbCurrentReleaseAuthority::class);
            $authority->runPrepared($authority->prepare($context->expectation->toArray(), $context->profile), function () use (&$called): void {
                $called = true;
            });
        };
        expect($operation)->toThrow(EloAdmissionRefused::class, 'cfb_current_release_target_or_isolation_unsupported');
        expect($called)->toBeFalse()->and($pdo->query('SELECT @@transaction_isolation')->fetchColumn())->toBe('READ-COMMITTED')
            ->and($release->fresh()->getAttributes())->toBe($before)->and(DB::connection()->transactionLevel())->toBe(0);
    } finally {
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    }
});

it('preserves a pre-existing repeatable-read snapshot refusal and sees peer closure at the next fresh entry', function (): void {
    [, , , , $release] = detailsReceiptFixture();
    $context = app(CfbEloContextResolver::class)->resolve();
    $connection = DB::connection();
    $connection->beginTransaction();
    try {
        expect(CalculationRelease::findOrFail($release->id)->status)->toBe('approved');
        $peerInput = CalculationRelease::on($this->nativePeerAlias)->findOrFail($release->id);
        expect(app(CalculationReleaseManager::class)->invalidate($peerInput, 'Native peer closure after owner snapshot.')->status)->toBe('invalidated');
        expect(CalculationRelease::findOrFail($release->id)->status)->toBe('approved');
        expect(fn () => app(CfbCurrentReleaseAuthority::class)->prepare($context->expectation->toArray(), $context->profile))
            ->toThrow(EloAdmissionRefused::class, 'cfb_current_release_requires_fresh_entry');
        expect($connection->transactionLevel())->toBe(1)->and($connection->getPdo()->inTransaction())->toBeTrue();
    } finally {
        $connection->rollBack();
    }
    expect($release->fresh()->status)->toBe('invalidated');
    expect(fn () => app(CfbEloContextResolver::class)->resolve())->toThrow(EloAdmissionRefused::class, 'cfb_current_release_not_unique');
});

it('fences peer release closure during actual default calculator publication and permits both operations after rollback', function (): void {
    [$game, , , , $release] = detailsReceiptFixture();
    foreach ([$game->home_team_id, $game->away_team_id] as $id) {
        DB::table('cfb_teams')->where('id', $id)->update(['elo_rating' => 1500]);
        TeamSeasonAffiliation::create(['team_id' => $id, 'season' => 2026, 'subdivision' => 'FBS',
            'conference' => 'Synthetic', 'source' => 'synthetic_native_current']);
    }
    $peerInput = CalculationRelease::on($this->nativePeerAlias)->findOrFail($release->id);
    $dispatcher = EloRating::getEventDispatcher();
    EloRating::setEventDispatcher(clone $dispatcher);
    $hits = 0;
    EloRating::creating(function () use ($peerInput, &$hits): void {
        expect(++$hits)->toBe(1)->and(EloRating::count())->toBe(0);
        cfbNativeBlocked(fn () => app(CalculationReleaseManager::class)->retire($peerInput));
        throw new RuntimeException('synthetic-calculator-native-rollback');
    });
    try {
        expect(fn () => app(CalculateElo::class)->execute($game))->toThrow(RuntimeException::class, 'synthetic-calculator-native-rollback');
    } finally {
        EloRating::setEventDispatcher($dispatcher);
    }
    expect($hits)->toBe(1)->and(EloRating::count())->toBe(0)->and($release->fresh()->status)->toBe('approved')
        ->and(DB::table('cfb_elo_season_initializations')->count())->toBe(0)->and(DB::connection()->transactionLevel())->toBe(0);
    expect(app(CalculateElo::class)->execute($game)['skipped'])->toBeFalse()
        ->and(EloRating::where('model_version', 'cfb-elo-2.0.3')->count())->toBe(2);
    $rows = DB::table('cfb_elo_ratings')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    expect(app(CalculateElo::class)->execute($game->fresh())['skipped'])->toBeTrue()
        ->and(DB::table('cfb_elo_ratings')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all())->toBe($rows)
        ->and(app(CalculationReleaseManager::class)->retire($peerInput)->status)->toBe('retired');
});

it('uses current play EPA after a peer commit behind the recovery origin snapshot during an actual metric write', function (): void {
    [$game, , , , $origin] = detailsReceiptFixture();
    $game->forceFill(['week' => 1, 'season_type' => 'regular', 'neutral_site' => false])->saveQuietly();
    foreach ([$game->homeTeam, $game->awayTeam] as $team) {
        $team->forceFill(['elo_rating' => 1500, 'cfbd_team_id' => $team->id === $game->home_team_id ? 1001 : 1002])->saveQuietly();
        TeamSeasonAffiliation::create(['team_id' => $team->id, 'season' => 2026, 'subdivision' => 'FBS',
            'conference' => 'Synthetic', 'source' => 'synthetic_native_metric']);
        TeamStat::create(['team_id' => $team->id, 'game_id' => $game->id,
            'team_type' => $team->id === $game->home_team_id ? 'home' : 'away',
            'total_yards' => 350, 'passing_yards' => 200, 'rushing_yards' => 150,
            'interceptions' => 0, 'fumbles_lost' => 0]);
    }
    app(CalculationReleaseManager::class)->retire($origin);
    $childId = strtolower((string) Str::ulid());
    $child = app(CfbCalculationReleaseRegistrar::class)->register('1.11.2+recovery.'.$childId, true,
        'synthetic-native-metric', 'Native metric snapshot regression.', publicId: $childId, recoveryOrigin: $origin->public_id);
    expect(app(CalculateElo::class)->execute($game->fresh())['skipped'])->toBeFalse();
    $play = Play::create(['game_id' => $game->id, 'possession_team_id' => $game->home_team_id,
        'espn_play_id' => 'synthetic-metric-native-home', 'sequence_number' => 1, 'period' => 1,
        'is_epa_eligible' => true, 'true_epa' => 1]);
    Play::create(['game_id' => $game->id, 'possession_team_id' => $game->away_team_id,
        'espn_play_id' => 'synthetic-metric-native-away', 'sequence_number' => 2, 'period' => 1,
        'is_epa_eligible' => true, 'true_epa' => -1]);
    config(['services.collegefootballdata.api_key' => 'synthetic-metric-provider-key']);
    $provider = Mockery::mock(CollegeFootballDataService::class);
    foreach (['getWepaTeamSeason' => [2026], 'getAdvancedTeamSeasonStats' => [2026, null, null, true]] as $method => $arguments) {
        $provider->shouldReceive($method)->withArgs($arguments)->once()->andReturnUsing(function (): array {
            expect(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();

            return [];
        });
    }
    app()->instance(CollegeFootballDataService::class, $provider);
    $owner = DB::connection();
    $peer = $this->nativePeer;
    $hits = 0;
    $scopes = Game::getAllGlobalScopes();
    Game::addGlobalScope('synthetic-native-metric-peer', function () use ($owner, $peer, $play, &$hits): void {
        if ($owner->transactionLevel() !== 1 || $hits !== 0) {
            return;
        }
        $hits++;
        // Scope application is before the first source-world Game locking query.
        // This peer update completes before that lock and before metric derivation.
        expect($peer->table('cfb_plays')->where('id', $play->id)->update(['true_epa' => 3]))->toBe(1);
        expect($peer->transactionLevel())->toBe(0)->and($peer->getPdo()->inTransaction())->toBeFalse();
        // This is the first diagnostic owner read: the recovery-origin lookup already
        // established the older RR view; the test does not prime one before the commit.
        expect((float) $owner->table('cfb_plays')->where('id', $play->id)->value('true_epa'))->toBe(1.0);
        fwrite(STDOUT, 'NATIVE_METRIC_PEER_COMMIT_BEFORE_GAME_LOCK'.PHP_EOL);
    });
    $metricDispatcher = TeamMetric::getEventDispatcher();
    TeamMetric::setEventDispatcher(clone $metricDispatcher);
    $saveHits = 0;
    TeamMetric::saving(function () use ($peer, $play, &$saveHits): void {
        expect(++$saveHits)->toBe(1);
        cfbNativeBlocked(fn () => $peer->table('cfb_plays')->where('id', $play->id)->update(['true_epa' => 4]));
        expect((float) $peer->table('cfb_plays')->where('id', $play->id)->value('true_epa'))->toBe(3.0);
    });
    try {
        $metric = app(CalculateTeamMetrics::class)->execute($game->homeTeam, 2026);
    } finally {
        Game::setAllGlobalScopes($scopes);
        TeamMetric::setEventDispatcher($metricDispatcher);
    }
    expect($hits)->toBe(1)->and($metric)->not->toBeNull()
        ->and((float) $metric->fresh()->offensive_true_epa_per_play)->toBe(3.0)
        ->and((float) $metric->fresh()->defensive_true_epa_per_play)->toBe(-1.0)
        ->and((float) $metric->fresh()->net_true_epa_per_play)->toBe(4.0)
        ->and((float) $play->fresh()->true_epa)->toBe(3.0)
        ->and($child->fresh()->status)->toBe('approved')->and($owner->transactionLevel())->toBe(0);
    expect($saveHits)->toBe(1)
        ->and($peer->table('cfb_plays')->where('id', $play->id)->update(['true_epa' => 4]))->toBe(1)
        ->and((float) $play->fresh()->true_epa)->toBe(4.0)
        ->and((float) $metric->fresh()->offensive_true_epa_per_play)->toBe(3.0);

});

function nativeMetricAvailabilityFixture(): array
{
    [$game, , , , $release] = detailsReceiptFixture();
    $game->forceFill(['week' => 1, 'season_type' => 'regular', 'neutral_site' => false])->saveQuietly();
    foreach ([$game->homeTeam, $game->awayTeam] as $team) {
        $team->forceFill(['elo_rating' => 1500, 'cfbd_team_id' => $team->id === $game->home_team_id ? 1001 : 1002])->saveQuietly();
        TeamSeasonAffiliation::create(['team_id' => $team->id, 'season' => 2026, 'subdivision' => 'FBS',
            'conference' => 'Synthetic', 'source' => 'synthetic_metric_writer']);
        TeamStat::create(['team_id' => $team->id, 'game_id' => $game->id,
            'team_type' => $team->id === $game->home_team_id ? 'home' : 'away',
            'total_yards' => 350, 'passing_yards' => 200, 'rushing_yards' => 150,
            'interceptions' => 0, 'fumbles_lost' => 0]);
    }
    expect(app(CalculateElo::class)->execute($game->fresh())['skipped'])->toBeFalse();

    return [$game->fresh(), Team::findOrFail($game->home_team_id), $release];
}

it('uses current availability inputs after a peer commit behind the recovery origin snapshot', function (string $source): void {
    [$game, $team, $origin] = nativeMetricAvailabilityFixture();
    app(CalculationReleaseManager::class)->retire($origin);
    $id = strtolower((string) Str::ulid());
    app(CfbCalculationReleaseRegistrar::class)->register('1.11.2+recovery.'.$id, true,
        'synthetic-native-availability', 'Native availability snapshot regression.', publicId: $id, recoveryOrigin: $origin->public_id);
    config(['services.collegefootballdata.api_key' => 'synthetic-metric-provider-key',
        'cfb.predictions.player_availability.enabled' => true,
        'cfb.predictions.player_availability.position_weights.QB' => 1,
        'cfb.predictions.player_availability.position_weights.WR' => 2,
        'cfb.predictions.player_availability.production_baselines.QB' => 34,
        'cfb.predictions.player_availability.production_baselines.WR' => 5.4,
        'cfb.predictions.player_availability.availability_weights.out' => 1,
        'cfb.predictions.player_availability.availability_weights.questionable' => 0.5,
        'cfb.metrics.injury_out_rating_penalty' => 18, 'cfb.metrics.injury_questionable_rating_penalty' => 7,
        'cfb.predictions.injury_out_total_penalty' => 0.3]);
    $player = Player::create(['espn_id' => 'synthetic-native-availability', 'team_id' => $team->id, 'full_name' => 'Synthetic Player', 'position' => 'QB']);
    $injury = PlayerInjury::create(['player_id' => $player->id, 'team_id' => $team->id, 'injury_key' => 'synthetic-injury', 'is_active' => true, 'status' => $source === 'status' ? 'Questionable' : 'Out']);
    $stat = PlayerStat::create(['player_id' => $player->id, 'team_id' => $team->id, 'game_id' => $game->id,
        'passing_attempts' => 40, 'passing_yards' => 300, 'passing_touchdowns' => 2, 'receptions' => 6]);
    [$table, $rowId, $field, $old, $new] = match ($source) {
        'status' => ['cfb_player_injuries', $injury->id, 'status', 'Questionable', 'Out'],
        'position' => ['cfb_players', $player->id, 'position', 'QB', 'WR'],
        'production' => ['cfb_player_stats', $stat->id, 'passing_yards', 300, 1150],
    };
    $provider = Mockery::mock(CollegeFootballDataService::class);
    foreach (['getWepaTeamSeason' => [2026], 'getAdvancedTeamSeasonStats' => [2026, null, null, true]] as $method => $arguments) {
        $provider->shouldReceive($method)->withArgs($arguments)->once()->andReturnUsing(function (): array {
            expect(DB::connection()->transactionLevel())->toBe(0);

            return [];
        });
    }
    app()->instance(CollegeFootballDataService::class, $provider);
    $peer = $this->nativePeer;
    $owner = DB::connection();
    $scopes = Game::getAllGlobalScopes();
    $hits = 0;
    Game::addGlobalScope('synthetic-native-availability-peer', function () use ($owner, $peer, $table, $rowId, $field, $old, $new, &$hits): void {
        if ($owner->transactionLevel() !== 1 || $hits !== 0) {
            return;
        }
        $hits++;
        expect($peer->table($table)->where('id', $rowId)->update([$field => $new]))->toBe(1);
        expect((string) $owner->table($table)->where('id', $rowId)->value($field))->toBe((string) $old);
        fwrite(STDOUT, 'NATIVE_AVAILABILITY_PEER_COMMIT_BEFORE_GAME_LOCK'.PHP_EOL);
    });
    $dispatcher = TeamMetric::getEventDispatcher();
    TeamMetric::setEventDispatcher(clone $dispatcher);
    $saveHits = 0;
    TeamMetric::saving(function () use ($peer, $table, $rowId, $field, $old, &$saveHits): void {
        expect(++$saveHits)->toBe(1);
        cfbNativeBlocked(fn () => $peer->table($table)->where('id', $rowId)->update([$field => $old]));
    });
    try {
        $metric = app(CalculateTeamMetrics::class)->execute($team, 2026);
    } finally {
        Game::setAllGlobalScopes($scopes);
        TeamMetric::setEventDispatcher($dispatcher);
    }
    $impact = $source === 'status' ? 1 : 2;
    expect($hits)->toBe(1)->and($saveHits)->toBe(1)->and($metric)->not->toBeNull()
        ->and((float) $metric->fresh()->injury_adjusted_team_rating)->toBe(round((float) $team->elo_rating - 18 * $impact, 3))
        ->and((float) $metric->fresh()->injury_total_adjustment)->toBe(-0.3 * $impact)
        ->and($peer->table($table)->where('id', $rowId)->update([$field => $old]))->toBe(1)
        ->and((string) $owner->table($table)->where('id', $rowId)->value($field))->toBe((string) $old)
        ->and($owner->transactionLevel())->toBe(0);
})->with(['status', 'position', 'production']);

it('uses current mapping or fallback injury inputs behind the recovery snapshot and holds their locks through metric save', function (string $source): void {
    [$game, $team, $origin] = nativeMetricAvailabilityFixture();
    app(CalculationReleaseManager::class)->retire($origin);
    $id = strtolower((string) Str::ulid());
    app(CfbCalculationReleaseRegistrar::class)->register('1.11.2+recovery.'.$id, true,
        'synthetic-native-remaining-inputs', 'Native mapping and fallback regression.', publicId: $id, recoveryOrigin: $origin->public_id);
    config(['services.collegefootballdata.api_key' => 'synthetic-metric-provider-key',
        'cfb.predictions.player_availability.enabled' => false,
        'cfb.metrics.injury_out_rating_penalty' => 18, 'cfb.predictions.injury_out_total_penalty' => 0.3]);
    if ($source === 'mapping') {
        $team->forceFill(['cfbd_team_id' => null, 'school' => 'Synthetic Mapping School'])->saveQuietly();
        $mapping = CfbdTeamMapping::create(['cfbd_team_id' => 1001, 'cfbd_team_name' => 'Synthetic Mapping School', 'espn_team_name' => 'Synthetic Mapping School']);
        [$table, $rowId, $field, $old, $new] = ['cfbd_team_mappings', $mapping->id, 'cfbd_team_id', 1001, 1002];
    } else {
        $player = Player::create(['espn_id' => 'synthetic-native-fallback', 'team_id' => $team->id, 'full_name' => 'Synthetic Player', 'position' => 'QB']);
        $injury = PlayerInjury::create(['player_id' => $player->id, 'team_id' => $team->id, 'injury_key' => 'synthetic-injury', 'is_active' => true, 'status' => 'Questionable']);
        [$table, $rowId, $field, $old, $new] = ['cfb_player_injuries', $injury->id, 'status', 'Questionable', 'Out'];
    }
    $provider = Mockery::mock(CollegeFootballDataService::class);
    $provider->shouldReceive('getWepaTeamSeason')->with(2026)->once()->andReturnUsing(function () use ($source): array {
        expect(DB::connection()->transactionLevel())->toBe(0);

        return $source === 'mapping' ? [['teamId' => 1001, 'offense' => 1, 'defense' => 0.2], ['teamId' => 1002, 'offense' => 3, 'defense' => 0.2]] : [];
    });
    $provider->shouldReceive('getAdvancedTeamSeasonStats')->with(2026, null, null, true)->once()->andReturnUsing(function (): array {
        expect(DB::connection()->transactionLevel())->toBe(0);

        return [];
    });
    app()->instance(CollegeFootballDataService::class, $provider);
    $peer = $this->nativePeer;
    $owner = DB::connection();
    $scopes = Game::getAllGlobalScopes();
    $hits = 0;
    Game::addGlobalScope('synthetic-native-remaining-input-peer', function () use ($owner, $peer, $table, $rowId, $field, $old, $new, &$hits): void {
        if ($owner->transactionLevel() !== 1 || $hits !== 0) {
            return;
        }
        $hits++;
        expect($peer->table($table)->where('id', $rowId)->update([$field => $new]))->toBe(1);
        expect((string) $owner->table($table)->where('id', $rowId)->value($field))->toBe((string) $old);
        fwrite(STDOUT, 'NATIVE_MAPPING_FALLBACK_PEER_COMMIT_BEFORE_GAME_LOCK'.PHP_EOL);
    });
    $dispatcher = TeamMetric::getEventDispatcher();
    TeamMetric::setEventDispatcher(clone $dispatcher);
    $saveHits = 0;
    TeamMetric::saving(function () use ($peer, $table, $rowId, $field, $old, &$saveHits): void {
        expect(++$saveHits)->toBe(1);
        cfbNativeBlocked(fn () => $peer->table($table)->where('id', $rowId)->update([$field => $old]));
    });
    try {
        $metric = app(CalculateTeamMetrics::class)->execute($team, 2026);
    } finally {
        Game::setAllGlobalScopes($scopes);
        TeamMetric::setEventDispatcher($dispatcher);
    }
    expect($hits)->toBe(1)->and($saveHits)->toBe(1)->and($metric)->not->toBeNull();
    if ($source === 'mapping') {
        expect((float) $metric->fresh()->cfbd_wepa_offense)->toBe(3.0)
            ->and((float) $metric->fresh()->cfbd_wepa_net)->toBe(2.8)
            ->and($team->fresh()->cfbd_team_id)->toBeNull();
    } else {
        expect((float) $metric->fresh()->injury_adjusted_team_rating)->toBe(round((float) $team->elo_rating - 18, 3))
            ->and((float) $metric->fresh()->injury_total_adjustment)->toBe(-0.3);
    }
    expect($peer->table($table)->where('id', $rowId)->update([$field => $old]))->toBe(1)
        ->and((string) $owner->table($table)->where('id', $rowId)->value($field))->toBe((string) $old)
        ->and($owner->transactionLevel())->toBe(0);
})->with(['mapping', 'fallback']);
