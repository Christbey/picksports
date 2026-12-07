<?php

use App\Actions\ESPN\CFB\SyncPlays;
use App\Models\CFB\Game;
use App\Models\CFB\GameDataCheck;
use App\Models\CFB\Play;
use App\Models\CFB\Team;
use App\Services\CFB\Data\CfbDataReadiness;
use App\Services\CFB\Data\CfbGameDataValidator;
use App\Services\CFB\Data\CfbSourceRevision;
use App\Services\ESPN\CFB\EspnService;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

beforeEach(function (): void {
    expect(DB::connection()->getDriverName())->toBe('mysql')
        ->and(DB::connection()->transactionLevel())->toBe(0)
        ->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
    Http::preventStrayRequests();
    Storage::fake('cfb-observation-native');
    config(['cfb.data.source_disk' => 'cfb-observation-native',
        'database.connections.cfb_observation_peer' => DB::connection()->getConfig()]);
    DB::purge('cfb_observation_peer');
    $this->peer = DB::connection('cfb_observation_peer');
    $primary = DB::connection()->selectOne('SELECT @@server_uuid uuid,DATABASE() db,CONNECTION_ID() id');
    $peer = $this->peer->selectOne('SELECT @@server_uuid uuid,DATABASE() db,CONNECTION_ID() id');
    expect($peer->uuid)->toBe($primary->uuid)->and($peer->db)->toBe($primary->db)
        ->and($peer->id)->not->toBe($primary->id)->and($this->peer->getPdo())->not->toBe(DB::connection()->getPdo());
    $home = Team::factory()->create(['espn_id' => '101']);
    $away = Team::factory()->create(['espn_id' => '102']);
    $this->game = Game::factory()->create(['espn_event_id' => 'native-play-observation', 'season' => 2026,
        'status' => 'STATUS_FINAL', 'home_team_id' => $home->id, 'away_team_id' => $away->id, 'home_score' => 0, 'away_score' => 3]);
    $this->raw = ['count' => 1, 'items' => [['id' => 'terminal', 'text' => 'End of game',
        'period' => ['number' => 4], 'clock' => ['displayValue' => '0:00'], 'homeScore' => 0, 'awayScore' => 3]]];
    $espn = Mockery::mock(EspnService::class);
    $espn->shouldReceive('getPlays')->once()->andReturnUsing(function (): array {
        expect(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();

        return $this->raw;
    });
    $this->sync = new SyncPlays($espn);
});

afterEach(function (): void {
    DB::purge('cfb_observation_peer');
    Http::assertNothingSent();
});

it('refuses a peer source committed between recorder return and binding without reselecting the old source', function (): void {
    $interposed = false;
    Event::listen(TransactionCommitted::class, function ($event) use (&$interposed): void {
        if ($interposed || $event->connection !== DB::connection() || $event->connection->transactionLevel() !== 0
            || GameDataCheck::where('component', 'plays')->count() !== 1) {
            return;
        }
        $interposed = true;
        $peerGame = Game::on('cfb_observation_peer')->findOrFail($this->game->id);
        $newer = $this->raw;
        $newer['items'][0]['id'] = 'peer-terminal';
        $validation = app(CfbGameDataValidator::class)->plays($newer, $peerGame);
        app(CfbSourceRevision::class)->record($peerGame, 'plays', $newer, $validation);
    });
    expect(fn () => $this->sync->observe('native-play-observation'))->toThrow(RuntimeException::class, 'current matching observed source head')
        ->and($interposed)->toBeTrue()->and(GameDataCheck::where('component', 'plays')->count())->toBe(2)
        ->and(GameDataCheck::whereNotNull('accepted_at')->count())->toBe(0)->and(Play::count())->toBe(0);
});

it('refuses context committed on an independent connection after capture', function (): void {
    $capture = $this->sync->observe('native-play-observation');
    $this->peer->table('cfb_games')->where('id', $this->game->id)->update(['home_score' => 1]);
    expect($this->peer->transactionLevel())->toBe(0)->and($this->peer->getPdo()->inTransaction())->toBeFalse();
    expect(fn () => $this->sync->apply($capture))->toThrow(RuntimeException::class, 'observed source head changed')
        ->and(Play::count())->toBe(0)->and(GameDataCheck::whereNotNull('accepted_at')->count())->toBe(0);
});

it('holds the real game row lock against a peer until the capture phase finishes', function (string $phase): void {
    $this->peer->statement('SET SESSION innodb_lock_wait_timeout=1');
    $armed = false;
    $attempted = false;
    $blocked = false;
    if ($phase === 'binding') {
        Event::listen(TransactionCommitted::class, function ($event) use (&$armed): void {
            if ($event->connection === DB::connection() && $event->connection->transactionLevel() === 0) {
                $armed = true;
            }
        });
    }
    DB::listen(function ($query) use (&$armed, &$attempted, &$blocked): void {
        if (! $armed || $attempted || $query->connection !== DB::connection()
            || ! str_contains(strtolower($query->sql), 'for update') || ! str_contains($query->sql, 'cfb_games')) {
            return;
        }
        $attempted = true;
        try {
            $this->peer->table('cfb_games')->where('id', $this->game->id)->update(['home_score' => 1]);
        } catch (QueryException $exception) {
            if (($exception->errorInfo[1] ?? null) !== 1205) {
                throw $exception;
            }
            $blocked = true;
        }
    });
    $capture = $this->sync->observe('native-play-observation');
    if ($phase === 'application') {
        $armed = true;
    }
    expect($this->sync->apply($capture))->toBe(1)->and($attempted)->toBeTrue()->and($blocked)->toBeTrue()
        ->and($this->game->fresh()->home_score)->toBe(0)->and(Play::count())->toBe(1);
    // The peer becomes writable only after the owning transaction releases its game lock.
    expect($this->peer->table('cfb_games')->where('id', $this->game->id)->update(['home_score' => 1]))->toBe(1)
        ->and(app(CfbDataReadiness::class)->acceptedCheck($this->game->fresh(), 'plays'))->toBeNull();
})->with(['binding', 'application']);
