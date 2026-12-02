<?php

use App\Actions\ESPN\CFB\SyncGameMetadata;
use App\Actions\ESPN\CFB\SyncGamesFromSchedule;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Models\SportEvent;
use App\Models\SportEventProviderMapping;
use App\Services\CFB\Elo\CfbFinalStartObservation;
use App\Services\CFB\Elo\CfbGameProducerCoordinator;
use App\Services\ESPN\CFB\EspnService;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Sports\Exceptions\SportEventIdentityConflict;
use App\Services\Sports\SportEventIdentitySynchronizer;
use App\Support\CFB\CfbGameStart;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-02T14:00:00Z'));
    Http::preventStrayRequests();
    Queue::fake();
    $home = Team::factory()->create(['espn_id' => '100']);
    $away = Team::factory()->create(['espn_id' => '200']);
    $this->game = Game::factory()->create(['espn_event_id' => '9001', 'season' => 2026, 'week' => 1,
        'season_type' => 'regular', 'home_team_id' => $home->id, 'away_team_id' => $away->id,
        'status' => 'STATUS_FINAL', 'home_score' => 0, 'away_score' => 3,
        'game_date' => '2026-09-01', 'game_time' => '12:00:00', 'kickoff_observation' => null]);
    $this->competition = ['date' => '2026-09-01T12:00:00Z', 'dateValid' => true, 'timeValid' => true,
        'status' => ['type' => ['name' => 'STATUS_FINAL', 'completed' => true]],
        'competitors' => [['homeAway' => 'home', 'team' => ['id' => '100', 'displayName' => 'Home'], 'score' => '0'],
            ['homeAway' => 'away', 'team' => ['id' => '200', 'displayName' => 'Away'], 'score' => '3']]];
    $this->summary = ['header' => ['id' => '9001', 'season' => ['year' => 2026], 'competitions' => [$this->competition]]];
    $source = [...$this->game->getAttributes(), 'home_provider_team_id' => '100', 'away_provider_team_id' => '200'];
    $hash = new CanonicalPayloadHasher;
    $receipt = (new CfbFinalStartObservation($hash))->propose($source, $this->summary);
    DB::table('cfb_games')->where('id', $this->game->id)->update(['kickoff_observation' => $hash->encode($receipt)]);
    $this->game = $this->game->fresh();
    app(SportEventIdentitySynchronizer::class)->sync('cfb', $this->game);
    $this->state = fn () => [
        'game' => (array) DB::table('cfb_games')->where('id', $this->game->id)->first(),
        'history' => DB::table('cfb_elo_ratings')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        'teams' => DB::table('cfb_teams')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
    ];
});

it('retains the actual final Metadata refusal before replacing a summary receipt or changing stored facts', function (): void {
    $provider = Mockery::mock(EspnService::class);
    $provider->shouldReceive('getGame')->once()->with('9001')->andReturn($this->summary);
    $before = ($this->state)();
    expect(fn () => (new SyncGameMetadata($provider))->execute($this->game))->toThrow(RuntimeException::class, 'already started')
        ->and(($this->state)())->toBe($before);
});

it('retains the actual schedule final skip instead of treating it as an implicit late-summary update', function (): void {
    $competition = $this->competition;
    $competition['competitors'][1]['score'] = '4'; // Deliberately disagrees; final schedule path must still skip mutation.
    $event = ['id' => '9001', 'date' => '2026-09-01T13:00:00Z', 'season' => ['year' => 2026, 'type' => 2],
        'week' => ['number' => 1], 'name' => 'Away at Home', 'shortName' => 'AWY@HME',
        'status' => $competition['status'], 'competitions' => [$competition]];
    $provider = Mockery::mock(EspnService::class);
    $provider->shouldReceive('getSchedule')->once()->with('100', 2026)->andReturn(['events' => [$event]]);
    $before = ($this->state)();
    $this->travelTo(CarbonImmutable::parse('2026-09-02T14:01:00Z'));
    expect((new SyncGamesFromSchedule($provider))->execute('100', 2026))->toBe(1)
        ->and(($this->state)())->toBe($before);
});

it('refuses and rolls back a schedule callback that writes an already final game while claiming the skip', function (): void {
    $before = ($this->state)();
    $eventBefore = (array) DB::table('sport_events')->where('id', $this->game->sport_event_id)->first();
    expect(fn () => app(CfbGameProducerCoordinator::class)->mutateAndSync(
        $this->game, [], 'schedule', function (Game $locked): void {
            $locked->forceFill(['away_score' => 99])->saveQuietly();
        },
    ))->toThrow(EloAdmissionRefused::class, 'cfb_clock_final_schedule_skip_wrote_game');
    expect(($this->state)())->toBe($before)
        ->and((array) DB::table('sport_events')->where('id', $this->game->sport_event_id)->first())->toBe($eventBefore)
        ->and(DB::connection()->transactionLevel())->toBe(0);
});

it('keeps the recovered Event instant and first-known receipt for every identical producer', function (string $producer): void {
    $before = $this->game->fresh()->getRawOriginal('kickoff_observation');
    $payload = in_array($producer, ['details_summary', 'scoreboard_summary'], true) ? $this->summary
        : ['id' => '9001', 'date' => $this->competition['date'], 'season' => ['year' => 2026],
            'status' => $this->competition['status'], 'competitions' => [$this->competition]];
    $event = app(CfbGameProducerCoordinator::class)->mutateAndSync($this->game, $payload, $producer, static fn (Game $locked) => null);
    expect($event->starts_at?->utc()->format('Y-m-d\TH:i:s\Z'))->toBe('2026-09-01T12:00:00Z')
        ->and($this->game->fresh()->getRawOriginal('kickoff_observation'))->toBe($before)
        ->and(CfbGameStart::for($this->game->fresh()))->toBeNull();
})->with(['core', 'schedule', 'scoreboard', 'details_summary', 'scoreboard_summary']);

it('creates a canonical Event from valid recovered evidence without admitting it to the live reader', function (): void {
    $id = $this->game->sport_event_id;
    DB::table('sport_event_provider_mappings')->where('sport_event_id', $id)->delete();
    DB::table('cfb_games')->where('id', $this->game->id)->update(['sport_event_id' => null]);
    DB::table('sport_events')->where('id', $id)->delete();
    $event = app(SportEventIdentitySynchronizer::class)->sync('cfb', $this->game->fresh());
    expect($event->starts_at?->utc()->format('Y-m-d\TH:i:s\Z'))->toBe('2026-09-01T12:00:00Z')
        ->and($this->game->fresh()->sport_event_id)->toBe($event->id)
        ->and(CfbGameStart::for($this->game->fresh()))->toBeNull();
});

it('refuses recovered Event projection when current source evidence disagrees', function (string $drift): void {
    if ($drift === 'score') {
        DB::table('cfb_games')->where('id', $this->game->id)->update(['away_score' => 7]);
    } elseif ($drift === 'carrier') {
        DB::table('cfb_games')->where('id', $this->game->id)->update(['game_time' => '13:00:00']);
    } elseif ($drift === 'team') {
        DB::table('cfb_teams')->where('id', $this->game->away_team_id)->update(['espn_id' => '201']);
    } else {
        $receipt = $this->game->kickoff_observation;
        $receipt['facts']['kickoff_utc'] = '2026-09-01T13:00:00Z';
        DB::table('cfb_games')->where('id', $this->game->id)->update(['kickoff_observation' => json_encode($receipt, JSON_THROW_ON_ERROR)]);
    }
    $before = ($this->state)();
    $eventBefore = (array) DB::table('sport_events')->where('id', $this->game->sport_event_id)->first();
    expect(fn () => app(SportEventIdentitySynchronizer::class)->sync('cfb', $this->game->fresh()))->toThrow(EloAdmissionRefused::class)
        ->and(($this->state)())->toBe($before)
        ->and((array) DB::table('sport_events')->where('id', $this->game->sport_event_id)->first())->toBe($eventBefore)
        ->and(DB::connection()->transactionLevel())->toBe(0);
})->with(['score', 'carrier', 'team', 'hash']);

it('rolls back a recovered Event projection changed by a final SQL callback', function (string $target): void {
    $gameId = (int) $this->game->id;
    $eventId = (int) $this->game->sport_event_id;
    DB::table('sport_events')->where('id', $eventId)->update(['starts_at' => '2026-08-31 11:00:00']);
    $patch = $target === 'game' ? "UPDATE cfb_games SET away_score = 7 WHERE id = {$gameId};"
        : "UPDATE sport_events SET starts_at = '2026-09-01 08:00:00' WHERE id = {$eventId};";
    DB::unprepared("CREATE TRIGGER change_recovered_projection AFTER UPDATE OF starts_at ON sport_events BEGIN {$patch} END");
    $before = ($this->state)();
    $eventBefore = (array) DB::table('sport_events')->where('id', $eventId)->first();
    try {
        $exception = $target === 'game' ? EloAdmissionRefused::class : SportEventIdentityConflict::class;
        expect(fn () => app(SportEventIdentitySynchronizer::class)->sync('cfb', $this->game->fresh()))->toThrow($exception)
            ->and(($this->state)())->toBe($before)
            ->and((array) DB::table('sport_events')->where('id', $eventId)->first())->toBe($eventBefore)
            ->and(DB::connection()->transactionLevel())->toBe(0);
    } finally {
        DB::unprepared('DROP TRIGGER change_recovered_projection');
    }
})->with(['game', 'event'])->group('sqlite-engine-only-contract');

it('refuses physical source drift after final Event hydration', function (string $target): void {
    $eventId = (int) $this->game->sport_event_id;
    $gameId = (int) $this->game->id;
    DB::table('sport_event_provider_mappings')->where('sport_event_id', $eventId)->delete();
    $eventBefore = (array) DB::table('sport_events')->where('id', $eventId)->first();
    $before = ($this->state)();
    $armed = false;
    $changed = false;
    SportEventProviderMapping::created(function (SportEventProviderMapping $mapping) use (&$armed, $eventId): void {
        $armed = (int) $mapping->sport_event_id === $eventId;
    });
    SportEvent::retrieved(function (SportEvent $event) use (&$armed, &$changed, $eventId, $gameId, $target): void {
        if (! $armed || (int) $event->id !== $eventId) {
            return;
        }
        // Provider mapping publication precedes the final Event hydration.
        $armed = false;
        $changed = true;
        if ($target === 'event') {
            DB::table('sport_events')->where('id', $eventId)->update(['starts_at' => '2026-09-01 08:00:00']);
        } elseif ($target === 'link') {
            DB::table('cfb_games')->where('id', $gameId)->update(['sport_event_id' => null]);
        } else {
            DB::table('cfb_games')->where('id', $gameId)->update(['away_score' => 7]);
        }
    });
    $exception = $target === 'game' ? EloAdmissionRefused::class : SportEventIdentityConflict::class;
    try {
        expect(fn () => app(SportEventIdentitySynchronizer::class)->sync('cfb', $this->game->fresh()))->toThrow($exception)
            ->and($changed)->toBeTrue()
            ->and(($this->state)())->toBe($before)
            ->and((array) DB::table('sport_events')->where('id', $eventId)->first())->toBe($eventBefore)
            ->and(DB::table('sport_event_provider_mappings')->where('sport_event_id', $eventId)->count())->toBe(0)
            ->and(DB::connection()->transactionLevel())->toBe(0);
    } finally {
        SportEvent::flushEventListeners();
        SportEventProviderMapping::flushEventListeners();
    }
})->with(['event', 'game', 'link']);
