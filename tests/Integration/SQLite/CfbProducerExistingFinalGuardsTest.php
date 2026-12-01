<?php

use App\Actions\ESPN\CFB\SyncGameMetadata;
use App\Actions\ESPN\CFB\SyncGamesFromSchedule;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Services\CFB\Elo\CfbFinalStartObservation;
use App\Services\CFB\Elo\CfbGameProducerCoordinator;
use App\Services\ESPN\CFB\EspnService;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Sports\SportEventIdentitySynchronizer;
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
