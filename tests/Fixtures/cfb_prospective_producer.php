<?php

use App\Actions\ESPN\CFB\SyncGameDetails;
use App\Actions\ESPN\CFB\SyncPlayerStats;
use App\Actions\ESPN\CFB\SyncPlays;
use App\Actions\ESPN\CFB\SyncTeamStats;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Models\SportEvent;
use App\Services\CFB\Elo\CfbFinalStartObservation;
use App\Services\CFB\Predictions\CfbCalculationReleaseRegistrar;
use App\Services\ESPN\CFB\EspnService;
use App\Support\CFB\CfbGameStart;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

function detailsReceiptFixture(bool $prospective = true): array
{
    $release = $prospective ? app(CfbCalculationReleaseRegistrar::class)->register('1.11.2', true,
        'synthetic-producer-owner', 'Synthetic prospective producer control.', publicId: strtolower((string) Str::ulid())) : null;
    $home = Team::factory()->create(['espn_id' => '101']);
    $away = Team::factory()->create(['espn_id' => '102']);
    $event = SportEvent::factory()->create(['sport' => 'cfb', 'season' => 2026, 'status' => 'STATUS_FINAL', 'starts_at' => null]);
    $game = Game::factory()->create(['sport_event_id' => $event->id, 'espn_event_id' => '901', 'season' => 2026,
        'home_team_id' => $home->id, 'away_team_id' => $away->id, 'home_score' => 27, 'away_score' => 20,
        'status' => 'STATUS_FINAL', 'game_date' => '2026-09-01', 'game_time' => '18:00:00', 'kickoff_observation' => null]);
    $payload = ['header' => ['id' => '901', 'season' => ['year' => 2026], 'competitions' => [[
        'date' => '2026-09-01T18:00:00Z', 'dateValid' => true, 'timeValid' => true,
        'status' => ['type' => ['name' => 'STATUS_FINAL', 'completed' => true], 'period' => 4, 'displayClock' => '0:00'],
        'competitors' => [['homeAway' => 'home', 'team' => ['id' => '101'], 'score' => '27'],
            ['homeAway' => 'away', 'team' => ['id' => '102'], 'score' => '20']],
    ]]]];
    $source = [...$game->fresh()->getAttributes(), 'home_provider_team_id' => '101', 'away_provider_team_id' => '102'];
    $receipt = $prospective ? app(CfbFinalStartObservation::class)->propose($source, $payload)
        : CfbGameStart::observation($payload['header']['competitions'][0]['date'], $payload['header']['competitions'][0], 'espn_verified_summary', '901');
    $game->forceFill(['kickoff_observation' => $receipt])->saveQuietly();

    return [$game->fresh(), $event, $payload, $receipt, $release];
}

function detailsReceiptAction(array $payload, ?Closure $duringFetch = null, ?int &$fetches = null): SyncGameDetails
{
    $espn = Mockery::mock(EspnService::class);
    $espn->shouldReceive('getGame')->with('901')->andReturnUsing(function () use ($payload, $duringFetch, &$fetches): array {
        $fetches++;
        expect(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
        $duringFetch?->__invoke();

        return $payload;
    });
    $players = Mockery::mock(SyncPlayerStats::class);
    $players->shouldNotReceive('execute');
    $teams = Mockery::mock(SyncTeamStats::class);
    $teams->shouldNotReceive('execute');
    Storage::fake('cfb-producer-observation-test');
    config(['cfb.data.source_disk' => 'cfb-producer-observation-test']);
    $espn->shouldReceive('getPlays')->with('901', '901')->zeroOrMoreTimes()->andReturn(['items' => [], 'count' => 0]);
    $plays = new SyncPlays($espn);

    return new SyncGameDetails($espn, $players, $teams, $plays);
}
