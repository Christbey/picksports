<?php

use App\Actions\ESPN\CFB\SyncGameDetails;
use App\Actions\ESPN\CFB\SyncPlayerStats;
use App\Actions\ESPN\CFB\SyncPlays;
use App\Actions\ESPN\CFB\SyncTeamStats;
use App\Models\CFB\Game;
use App\Models\CFB\GameDataCheck;
use App\Models\CFB\Play;
use App\Models\CFB\PlayerStat;
use App\Models\CFB\SourceAssessmentRevision;
use App\Models\CFB\Team;
use App\Models\CFB\TeamStat;
use App\Services\CFB\Data\CfbDataReadiness;
use App\Services\CFB\Data\CfbGameDataValidator;
use App\Services\CFB\Data\CfbSourceRevision;
use App\Services\ESPN\CFB\EspnService;
use App\Support\CFB\CfbGameStart;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);
require_once __DIR__.'/../../Fixtures/cfb_complete_box.php';

beforeEach(function (): void {
    Http::preventStrayRequests();
    Queue::fake();
    Storage::fake('cfb-observation-test');
    config(['cfb.data.source_disk' => 'cfb-observation-test']);
    $home = Team::factory()->create(['espn_id' => '101']);
    $away = Team::factory()->create(['espn_id' => '102']);
    $this->game = Game::factory()->create(['espn_event_id' => '901', 'season' => 2026,
        'home_team_id' => $home->id, 'away_team_id' => $away->id, 'status' => 'STATUS_FINAL', 'home_score' => 24, 'away_score' => 17,
        ...CfbGameStart::attributes('2026-09-11T20:00:00Z', [], 'espn_scoreboard', '901')]);
    $this->raw = ['items' => [['id' => 'terminal', 'text' => 'End of game', 'period' => ['number' => 4],
        'clock' => ['displayValue' => '0:00'], 'homeScore' => 24, 'awayScore' => 17]], 'count' => 1];
    $this->summary = [...cfbCompleteBox($this->game), 'header' => ['id' => '901', 'season' => ['year' => 2026], 'competitions' => [[
        'date' => '2026-09-11T20:00:00Z', 'status' => ['type' => ['name' => 'STATUS_FINAL']],
        'competitors' => [['homeAway' => 'home', 'team' => ['id' => '101'], 'score' => '24'],
            ['homeAway' => 'away', 'team' => ['id' => '102'], 'score' => '17']],
    ]]]];
    $this->espn = Mockery::mock(EspnService::class);
    $this->observe = function (?array $raw = null) {
        $raw ??= $this->raw;
        $this->espn->shouldReceive('getPlays')->once()->andReturnUsing(function () use ($raw): array {
            expect(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();

            return $raw;
        });

        return (new SyncPlays($this->espn))->observe('901');
    };
});

it('retains a genuine unaccepted observation before applying once with no second provider capture', function (): void {
    $capture = ($this->observe)();
    $check = GameDataCheck::findOrFail($capture->checkId);
    expect($capture->complete)->toBeTrue()->and(Play::count())->toBe(0)->and($check->accepted_at)->toBeNull()
        ->and(Storage::disk('cfb-observation-test')->exists($check->source_path))->toBeTrue();
    $head = $capture->observedReceiptId;
    $sync = new SyncPlays($this->espn);
    expect($sync->apply($capture))->toBe(1)->and(Play::count())->toBe(1)->and($check->fresh()->isCurrentAccepted())->toBeTrue()
        ->and(SourceAssessmentRevision::where('evidence_kind', 'observed_assessment')->max('id'))->toBe($head);
    Http::assertNothingSent();
});

it('preserves standalone complete idempotence and incomplete zero semantics', function (bool $complete): void {
    $raw = $complete ? $this->raw : ['items' => [], 'count' => 0];
    $this->espn->shouldReceive('getPlays')->twice()->andReturn($raw);
    $sync = new SyncPlays($this->espn);
    expect($sync->execute('901'))->toBe($complete ? 1 : 0);
    $before = Play::get()->toArray();
    expect($sync->execute('901'))->toBe(0)->and(Play::get()->toArray())->toBe($before);
})->with([true, false]);

it('refuses a delayed observation after a newer source head without restoring the old head', function (): void {
    $first = ($this->observe)();
    $new = $this->raw;
    $new['items'][0]['id'] = 'new-terminal';
    $second = ($this->observe)($new);
    $before = SourceAssessmentRevision::orderBy('id')->get()->toArray();
    expect(fn () => (new SyncPlays($this->espn))->apply($first))->toThrow(RuntimeException::class, 'observed source head changed')
        ->and(Play::count())->toBe(0)->and(GameDataCheck::whereNotNull('accepted_at')->count())->toBe(0)
        ->and(SourceAssessmentRevision::orderBy('id')->get()->toArray())->toBe($before);
    expect((new SyncPlays($this->espn))->apply($second))->toBe(1);
});

it('uses the global observed head even across validator families', function (): void {
    $capture = ($this->observe)();
    $validation = app(CfbGameDataValidator::class)->plays($this->raw, $this->game);
    app(CfbSourceRevision::class)->record($this->game, 'plays', $this->raw, $validation, validatorVersion: 'synthetic-other-family');
    $before = SourceAssessmentRevision::orderBy('id')->get()->toArray();
    expect(fn () => (new SyncPlays($this->espn))->apply($capture))->toThrow(RuntimeException::class, 'observed source head changed')
        ->and(SourceAssessmentRevision::orderBy('id')->get()->toArray())->toBe($before)->and(Play::count())->toBe(0);
});

it('refuses delayed context and provider team binding drift', function (string $drift): void {
    $capture = ($this->observe)();
    if ($drift === 'score') {
        $this->game->update(['home_score' => 25]);
    } else {
        $this->game->homeTeam->update(['espn_id' => '999']);
    }
    expect(fn () => (new SyncPlays($this->espn))->apply($capture))->toThrow(RuntimeException::class)
        ->and(Play::count())->toBe(0)->and(GameDataCheck::whereNotNull('accepted_at')->count())->toBe(0);
})->with(['score', 'provider_team']);

it('records a partial observation if game context changes during provider acquisition', function (): void {
    $this->espn->shouldReceive('getPlays')->once()->andReturnUsing(function (): array {
        $this->game->update(['home_score' => 25]);

        return $this->raw;
    });
    $sync = new SyncPlays($this->espn);
    $capture = $sync->observe('901');
    expect($capture->complete)->toBeFalse()->and($sync->apply($capture))->toBe(0)
        ->and(GameDataCheck::findOrFail($capture->checkId)->state)->toBe('partial')
        ->and(Play::count())->toBe(0);
});

it('archives current plays before a real guarded player refusal without applying them', function (): void {
    $this->game->update(['status' => 'STATUS_IN_PROGRESS', 'home_score' => 0, 'away_score' => 0]);
    $old = ['items' => [['id' => 'old-live', 'text' => 'Retained live play', 'period' => ['number' => 2],
        'clock' => ['displayValue' => '1:00'], 'homeScore' => 0, 'awayScore' => 0]], 'count' => 1];
    $oldEspn = Mockery::mock(EspnService::class);
    $oldEspn->shouldReceive('getPlays')->once()->andReturn($old);
    expect((new SyncPlays($oldEspn))->execute('901'))->toBe(1);
    $priorPlays = Play::orderBy('id')->get()->toArray();
    $this->game->update(['status' => 'STATUS_FINAL', 'home_score' => 24, 'away_score' => 17]);
    $this->game->refresh();
    $seed = $this->summary;
    $seed['boxscore']['players'][0]['statistics'][] = ['name' => 'receiving', 'labels' => ['REC', 'YDS', 'TD'],
        'athletes' => [['athlete' => ['id' => '90003', 'displayName' => 'Synthetic Receiver'], 'stats' => ['1', '3', '0']]]];
    $players = app(SyncPlayerStats::class);
    $teams = app(SyncTeamStats::class);
    expect($players->execute($seed, $this->game))->toBe(3)->and($teams->execute($seed, $this->game))->toBe(2);
    $priorPlayers = PlayerStat::orderBy('id')->get()->toArray();
    $priorTeams = TeamStat::orderBy('id')->get()->toArray();
    $this->espn->shouldReceive('getGame')->once()->andReturn($this->summary);
    $this->espn->shouldReceive('getPlays')->once()->andReturnUsing(function (): array {
        expect(DB::connection()->transactionLevel())->toBe(0);

        return $this->raw;
    });
    $action = new SyncGameDetails($this->espn, $players, $teams, new SyncPlays($this->espn));
    expect(fn () => $action->execute('901'))->toThrow(DomainException::class, 'observed_player_fields_missing');
    $check = GameDataCheck::where('component', 'plays')->whereNull('accepted_at')->sole();
    expect($check->accepted_at)->toBeNull()->and($check->state)->toBe('complete')
        ->and(Storage::disk('cfb-observation-test')->exists($check->source_path))->toBeTrue()
        ->and(Play::orderBy('id')->get()->toArray())->toBe($priorPlays)->and(PlayerStat::orderBy('id')->get()->toArray())->toBe($priorPlayers)
        ->and(TeamStat::orderBy('id')->get()->toArray())->toBe($priorTeams)
        ->and(app(CfbDataReadiness::class)->acceptedCheck($this->game->fresh(), 'plays'))->toBeNull();
});

it('does not let failed play acquisition starve boxscore application or claim complete details', function (bool $throws): void {
    $this->espn->shouldReceive('getGame')->once()->andReturn($this->summary);
    $fetch = $this->espn->shouldReceive('getPlays')->once();
    $throws ? $fetch->andThrow(new RuntimeException('private.example?token=do-not-export')) : $fetch->andReturn(null);
    $action = new SyncGameDetails($this->espn, app(SyncPlayerStats::class), app(SyncTeamStats::class), new SyncPlays($this->espn));
    try {
        $action->execute('901');
        test()->fail('Acquisition failure was silently completed.');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('CFB plays acquisition failed')->not->toContain('private.example', 'do-not-export');
    }
    expect(PlayerStat::count())->toBe(2)->and(TeamStat::count())->toBe(2)
        ->and(GameDataCheck::where('component', 'boxscore')->sole()->isCurrentAccepted())->toBeTrue()
        ->and(Play::count())->toBe(0)->and(GameDataCheck::where('component', 'plays')->count())->toBe(0);
})->with([true, false]);

it('refuses capture projection drift without minting another observed receipt', function (): void {
    $capture = ($this->observe)();
    DB::table('cfb_game_data_checks')->where('id', $capture->checkId)->update(['evidence' => json_encode(['tampered' => true])]);
    $head = SourceAssessmentRevision::max('id');
    expect(fn () => (new SyncPlays($this->espn))->apply($capture))->toThrow(RuntimeException::class, 'observed source head changed')
        ->and(SourceAssessmentRevision::max('id'))->toBe($head)->and(Play::count())->toBe(0);
});

it('keeps the original player guard refusal primary when play acquisition also fails', function (): void {
    $seed = $this->summary;
    $seed['boxscore']['players'][0]['statistics'][] = ['name' => 'receiving', 'labels' => ['REC', 'YDS', 'TD'],
        'athletes' => [['athlete' => ['id' => '90003', 'displayName' => 'Synthetic Receiver'], 'stats' => ['1', '3', '0']]]];
    $players = app(SyncPlayerStats::class);
    $teams = app(SyncTeamStats::class);
    $players->execute($seed, $this->game);
    $teams->execute($seed, $this->game);
    $this->espn->shouldReceive('getGame')->once()->andReturn($this->summary);
    $this->espn->shouldReceive('getPlays')->once()->andThrow(new RuntimeException('private source exception'));
    $action = new SyncGameDetails($this->espn, $players, $teams, new SyncPlays($this->espn));
    expect(fn () => $action->execute('901'))->toThrow(DomainException::class, 'observed_player_fields_missing')
        ->and(Play::count())->toBe(0)->and(GameDataCheck::where('component', 'boxscore')->latest('id')->firstOrFail()->accepted_at)->toBeNull();
});

it('leaves a partial ledger-dependent capture held until a later genuine observation', function (): void {
    $this->game->update(['home_score' => 7, 'away_score' => 0]);
    $summary = $this->summary;
    $summary['header']['competitions'][0]['competitors'][0]['score'] = '7';
    $summary['header']['competitions'][0]['competitors'][1]['score'] = '0';
    $summary['scoringPlays'] = [['id' => 'td', 'homeScore' => 7, 'awayScore' => 0,
        'team' => ['id' => '101'], 'type' => ['text' => 'Rushing Touchdown'], 'text' => 'Touchdown (A Kicker Kick)']];
    $raw = ['count' => 2, 'items' => [
        ['id' => 'td', 'homeScore' => 7, 'awayScore' => 0, 'text' => 'Touchdown', 'period' => ['number' => 1], 'clock' => ['displayValue' => '10:00']],
        ['id' => 'end', 'homeScore' => 6, 'awayScore' => 0, 'text' => 'End of Game', 'period' => ['number' => 4], 'clock' => ['displayValue' => '0:00']],
    ]];
    $this->espn->shouldReceive('getGame')->twice()->andReturn($summary);
    $this->espn->shouldReceive('getPlays')->twice()->andReturn($raw);
    $sync = new SyncGameDetails($this->espn, app(SyncPlayerStats::class), app(SyncTeamStats::class), new SyncPlays($this->espn));
    expect($sync->execute('901')['plays'])->toBe(0)
        ->and(app(CfbDataReadiness::class)->acceptedCheck($this->game->fresh(), 'boxscore'))->not->toBeNull()
        ->and(app(CfbDataReadiness::class)->acceptedCheck($this->game->fresh(), 'plays'))->toBeNull()
        ->and(Play::count())->toBe(0);
    $partial = GameDataCheck::where('component', 'plays')->sole();
    expect($partial->state)->toBe('partial')->and($partial->accepted_at)->toBeNull();
    expect($sync->execute('901')['plays'])->toBe(2)
        ->and(Play::where('espn_play_id', 'end')->sole()->home_score)->toBe(6)
        ->and(app(CfbDataReadiness::class)->acceptedCheck($this->game->fresh(), 'plays'))->not->toBeNull()
        ->and($partial->fresh()->accepted_at)->toBeNull();
});

it('creates the source archive before the binding transaction starts', function (): void {
    $store = Storage::disk('cfb-observation-test');
    $spy = Mockery::mock(FilesystemAdapter::class);
    $spy->shouldReceive('exists')->once()->andReturnUsing(function (string $path) use ($store): bool {
        expect(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();

        return $store->exists($path);
    });
    $spy->shouldReceive('put')->once()->andReturnUsing(function (string $path, string $body) use ($store): bool {
        expect(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();

        return $store->put($path, $body);
    });
    Storage::shouldReceive('disk')->with('cfb-observation-test')->andReturn($spy);
    expect(($this->observe)()->complete)->toBeTrue()->and(Play::count())->toBe(0);
});

it('refuses a newer observation committed between source recording and capture binding', function (): void {
    $interposed = false;
    Event::listen(TransactionCommitted::class,
        function ($event) use (&$interposed): void {
            if ($interposed || $event->connection->transactionLevel() !== 0
                || GameDataCheck::where('component', 'plays')->count() !== 1) {
                return;
            }
            $interposed = true;
            $newer = $this->raw;
            $newer['items'][0]['id'] = 'newer-before-binding';
            $validation = app(CfbGameDataValidator::class)->plays($newer, $this->game);
            app(CfbSourceRevision::class)->record($this->game, 'plays', $newer, $validation);
        });
    expect(fn () => ($this->observe)())->toThrow(RuntimeException::class, 'current matching observed source head')
        ->and($interposed)->toBeTrue()->and(GameDataCheck::where('component', 'plays')->count())->toBe(2)
        ->and(GameDataCheck::whereNotNull('accepted_at')->count())->toBe(0)->and(Play::count())->toBe(0);
});
