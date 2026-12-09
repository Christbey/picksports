<?php

use App\Actions\ESPN\WCBB\SyncGameDetails;
use App\Actions\ESPN\WCBB\SyncGamesFromSchedule;
use App\Actions\ESPN\WCBB\SyncPlayerStats;
use App\Actions\ESPN\WCBB\SyncPlays;
use App\Actions\ESPN\WCBB\SyncTeamStats;
use App\Models\WCBB\Game;
use App\Models\WCBB\Team;
use App\Services\ESPN\WCBB\EspnService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    $this->home = Team::factory()->create(['espn_id' => '99101']);
    $this->away = Team::factory()->create(['espn_id' => '99102']);
    $this->game = Game::factory()->create(['espn_event_id' => '409995201', 'home_team_id' => $this->home->id,
        'away_team_id' => $this->away->id, 'season' => 2027, 'status' => 'STATUS_FINAL', 'home_score' => 70, 'away_score' => 60]);
});

function wcbbScorePayload(mixed $home, mixed $away, string $status = 'STATUS_FINAL'): array
{
    $competitors = [['homeAway' => 'home', 'team' => ['id' => '99101']], ['homeAway' => 'away', 'team' => ['id' => '99102']]];
    foreach ([$home, $away] as $index => $score) {
        if ($score !== 'omitted') {
            $competitors[$index]['score'] = $score;
        }
    }
    $state = ['type' => ['name' => $status], 'period' => 2, 'displayClock' => '0:00'];

    return ['id' => '409995201', 'date' => '2026-12-01T01:00:00Z', 'season' => ['year' => 2027, 'type' => 2],
        'status' => $state, 'competitions' => [['id' => '409995201', 'date' => '2026-12-01T01:00:00Z',
            'status' => $state, 'competitors' => $competitors]]];
}

function wcbbScoreDetails(array $payload, ?Closure $onFetch = null): array
{
    $provider = Mockery::mock(EspnService::class);
    $provider->shouldReceive('getGame')->once()->with('409995201')->andReturnUsing(function () use ($payload, $onFetch) {
        $onFetch?->__invoke();

        return ['header' => $payload];
    });
    $players = Mockery::mock(SyncPlayerStats::class);
    $teams = Mockery::mock(SyncTeamStats::class);
    $plays = Mockery::mock(SyncPlays::class);
    foreach ([$players, $teams, $plays] as $child) {
        $child->shouldReceive('execute')->atMost()->once()->andReturn(0);
    }

    return (new SyncGameDetails($provider, $players, $teams, $plays))->execute('409995201');
}

it('retains an existing final score pair on missing or NULL summary observations without mixing a partial correction', function (mixed $home, mixed $away) {
    wcbbScoreDetails(wcbbScorePayload($home, $away));
    expect($this->game->fresh()->home_score)->toBe(70)->and($this->game->fresh()->away_score)->toBe(60);
    Http::assertNothingSent();
})->with([['omitted', 'omitted'], [null, null], ['71', null], [null, '0']]);

it('preserves observed zeroes and complete final corrections from summaries', function (mixed $home, mixed $away, int $expectedHome, int $expectedAway) {
    wcbbScoreDetails(wcbbScorePayload($home, $away));
    expect($this->game->fresh()->home_score)->toBe($expectedHome)->and($this->game->fresh()->away_score)->toBe($expectedAway);
})->with([['0', '0', 0, 0], ['71', '61', 71, 61], ['71.0', '61.0', 71, 61]]);

it('retains unavailable final and live scores without manufacturing a result pair', function (string $status, ?int $home, ?int $away) {
    $this->game->update(['status' => $status, 'home_score' => $home, 'away_score' => $away]);
    wcbbScoreDetails(wcbbScorePayload(null, null, $status));
    expect($this->game->fresh()->home_score)->toBe($status === 'STATUS_FINAL' ? $home : null)
        ->and($this->game->fresh()->away_score)->toBeNull();
})->with([['STATUS_FINAL', null, null], ['STATUS_FINAL', 70, null], ['STATUS_IN_PROGRESS', 10, 9]]);

it('uses fresh locked score and final status after summary acquisition', function (string $status, ?int $expectedHome, ?int $expectedAway) {
    wcbbScoreDetails(wcbbScorePayload(null, null, $status), function () use ($status) {
        DB::table('wcbb_games')->where('id', $this->game->id)->update(['status' => $status, 'home_score' => 77, 'away_score' => 66]);
    });
    expect($this->game->fresh()->home_score)->toBe($expectedHome)->and($this->game->fresh()->away_score)->toBe($expectedAway);
})->with([['STATUS_FINAL', 77, 66], ['STATUS_IN_PROGRESS', null, null]]);

it('does not preserve scores for a foreign summary event or invent a new participant binding', function () {
    $payload = wcbbScorePayload(null, null);
    $payload['id'] = '409995202';
    expect(wcbbScoreDetails($payload)['game_updated'])->toBeFalse();
    expect($this->game->fresh()->home_score)->toBe(70)->and($this->game->fresh()->away_score)->toBe(60)
        ->and($this->game->fresh()->home_team_id)->toBe($this->home->id)->and($this->game->fresh()->away_team_id)->toBe($this->away->id);
});

it('refuses malformed summary scores before changing the known final pair', function (mixed $score) {
    expect(fn () => wcbbScoreDetails(wcbbScorePayload($score, '61')))->toThrow(InvalidArgumentException::class);
    expect($this->game->fresh()->home_score)->toBe(70)->and($this->game->fresh()->away_score)->toBe(60);
})->with([['invalid'], [['value' => 71]], [-1], [1.5]]);

it('retains the existing skip for unidentified non-tournament schedule observations', function (string $status, ?int $expectedHome, ?int $expectedAway) {
    $this->game->update(['status' => $status]);
    $payload = wcbbScorePayload(null, null, $status);
    unset($payload['competitions'][0]['competitors'][1]['team']['id']);
    $provider = Mockery::mock(EspnService::class);
    $provider->shouldReceive('getSchedule')->once()->with('99101', 2027)->andReturn(['events' => [$payload]]);
    expect((new SyncGamesFromSchedule($provider))->execute('99101', 2027))->toBe(0);
    expect($this->game->fresh()->home_score)->toBe($expectedHome)->and($this->game->fresh()->away_score)->toBe($expectedAway)
        ->and($this->game->fresh()->home_team_id)->toBe($this->home->id)->and($this->game->fresh()->away_team_id)->toBe($this->away->id);
})->with([['STATUS_FINAL', 70, 60], ['STATUS_IN_PROGRESS', 70, 60]]);

it('protects both final-status schedule pairs while allowing complete observed zero corrections', function (string $status, mixed $home, mixed $away, int $expectedHome, int $expectedAway) {
    $this->game->update(['status' => $status]);
    $payload = wcbbScorePayload($home, $away, $status);
    $provider = Mockery::mock(EspnService::class);
    $provider->shouldReceive('getSchedule')->once()->with('99101', 2027)->andReturn(['events' => [$payload]]);
    expect((new SyncGamesFromSchedule($provider))->execute('99101', 2027))->toBe(1);
    expect($this->game->fresh()->home_score)->toBe($expectedHome)->and($this->game->fresh()->away_score)->toBe($expectedAway);
})->with([['STATUS_FINAL', '71', null, 70, 60], ['STATUS_FULL_TIME', '71', null, 70, 60], ['STATUS_FINAL', '0', '0', 0, 0], ['STATUS_FULL_TIME', '0', '0', 0, 0]]);

it('retains the known full-time pair when a summary omits the scores', function () {
    $this->game->update(['status' => 'STATUS_FULL_TIME']);
    wcbbScoreDetails(wcbbScorePayload(null, null, 'STATUS_FULL_TIME'));
    expect($this->game->fresh()->home_score)->toBe(70)->and($this->game->fresh()->away_score)->toBe(60);
});
