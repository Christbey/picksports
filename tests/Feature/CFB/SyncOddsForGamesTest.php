<?php

use App\Actions\OddsApi\CFB\SyncOddsForGames;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Models\GameOddsSnapshot;
use App\Models\MarketQuote;
use App\Models\OddsApiTeamMapping;
use App\Models\SportEvent;
use App\Models\SportEventProviderMapping;
use App\Services\OddsApi\OddsApiService;
use App\Support\CFB\CfbGameStart;
use App\Support\SportsViewCache;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Mockery as m;

uses()->group('cfb', 'odds');

afterEach(function () {
    m::close();
});

it('orients reversed neutral site markets to the stored teams without swapping team prices or spreads', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-08T17:00:00-06:00'));
    $start = CarbonImmutable::parse('2026-12-16T02:00:00Z');
    $game = neutralCfbOddsGame($start);
    $event = cfbOddsEvent('neutral-reversed', 'Buffalo Bulls', 'North Texas Mean Green', $start);
    $event['bookmakers'][0]['markets'][] = ['key' => 'spreads', 'outcomes' => [
        ['name' => 'Buffalo Bulls', 'price' => -105, 'point' => 3.5],
        ['name' => 'North Texas Mean Green', 'price' => -115, 'point' => -3.5],
    ]];
    $event['bookmakers'][0]['markets'][] = ['key' => 'totals', 'outcomes' => [
        ['name' => 'Over', 'price' => -110, 'point' => 48.5],
        ['name' => 'Under', 'price' => -110, 'point' => 48.5],
    ]];
    $service = m::mock(OddsApiService::class)->makePartial();
    $service->shouldReceive('getOdds')->once()->andReturn([$event]);
    $action = new SyncOddsForGames($service, app(SportsViewCache::class));

    expect($action->execute(7))->toBe(1)
        ->and($action->diagnostics(7)['matched_events'])->toBe(1);
    $data = $game->fresh()->odds_data;
    expect($data['home_team'])->toBe('North Texas Mean Green')
        ->and($data['away_team'])->toBe('Buffalo Bulls')
        ->and(array_column($data['bookmakers'][0]['markets'], 'outcomes'))->toEqual(array_column($event['bookmakers'][0]['markets'], 'outcomes'));
    $quotes = MarketQuote::where('game_id', $game->id)->where('sport', 'cfb')->get();
    expect($quotes->firstWhere('side', 'home')->price)->toBe(100)
        ->and($quotes->firstWhere('side', 'away')->price)->toBe(-120)
        ->and((float) $quotes->where('market_key', 'spreads')->firstWhere('side', 'home')->line)->toBe(-3.5)
        ->and((float) $quotes->where('market_key', 'spreads')->firstWhere('side', 'away')->line)->toBe(3.5)
        ->and((float) $quotes->where('market_key', 'totals')->firstWhere('side', 'over')->line)->toBe(48.5)
        ->and((float) $quotes->where('market_key', 'totals')->firstWhere('side', 'under')->line)->toBe(48.5);
});

it('refuses unsafe reversed neutral site matches', function (string $problem) {
    $start = now('UTC')->addDay()->setTime(20, 0);
    $game = neutralCfbOddsGame($start);
    $event = cfbOddsEvent('neutral-reversed', 'Buffalo Bulls', 'North Texas Mean Green', $start);
    match ($problem) {
        'not neutral' => $game->update(['neutral_site' => false]),
        'unknown kickoff' => $game->update(['kickoff_observation' => null]),
        'time mismatch' => $event['commence_time'] = $start->copy()->addHours(7)->toIso8601String(),
        'wrong opponent' => $event['away_team'] = 'Texas Longhorns',
        'ambiguous' => neutralCfbOddsGame($start, $game->home_team_id, $game->away_team_id),
        'canonical conflict' => SportEventProviderMapping::factory()->create([
            'provider' => 'odds_api', 'provider_event_id' => $event['id'],
            'sport_event_id' => SportEvent::factory()->create()->id,
        ]),
    };
    $service = m::mock(OddsApiService::class)->makePartial();
    $service->shouldReceive('getOdds')->once()->andReturn([$event]);

    expect((new SyncOddsForGames($service, app(SportsViewCache::class)))->execute(7))->toBe(0)
        ->and($game->fresh()->odds_updated_at)->toBeNull()
        ->and(GameOddsSnapshot::count())->toBe(0)
        ->and(MarketQuote::count())->toBe(0);
})->with(['not neutral', 'unknown kickoff', 'time mismatch', 'wrong opponent', 'ambiguous', 'canonical conflict']);

function neutralCfbOddsGame(CarbonInterface $start, ?int $home = null, ?int $away = null): Game
{
    $eventId = (string) random_int(100000000, 999999999);

    return Game::factory()->create([
        'espn_event_id' => $eventId,
        'home_team_id' => $home ?? Team::factory()->create(['school' => 'North Texas', 'mascot' => 'Mean Green'])->id,
        'away_team_id' => $away ?? Team::factory()->create(['school' => 'Buffalo', 'mascot' => 'Bulls'])->id,
        'neutral_site' => true, 'status' => 'STATUS_SCHEDULED',
        'odds_data' => null, 'odds_api_event_id' => null, 'odds_updated_at' => null,
        ...CfbGameStart::attributes($start->toIso8601String(), [], 'espn_scoreboard', $eventId),
    ]);
}

it('matches cfb odds using school and full school mascot names', function () {
    $homeTeam = Team::factory()->create([
        'school' => 'Alabama',
        'mascot' => 'Crimson Tide',
        'abbreviation' => 'ALA',
    ]);
    $awayTeam = Team::factory()->create([
        'school' => 'East Carolina',
        'mascot' => 'Pirates',
        'abbreviation' => 'ECU',
    ]);
    $start = now('UTC')->addDay()->setTime(16, 0);

    $game = Game::factory()->create([
        'season' => 2026,
        'week' => 1,
        'game_date' => $start->toDateString(),
        'game_time' => $start->format('H:i:s'),
        'status' => 'STATUS_SCHEDULED',
        'home_team_id' => $homeTeam->id,
        'away_team_id' => $awayTeam->id,
        'odds_api_event_id' => null,
        'odds_data' => null,
        'odds_updated_at' => null,
    ]);

    $oddsService = m::mock(OddsApiService::class)->makePartial();
    $oddsService->shouldReceive('getOdds')
        ->once()
        ->with('americanfootball_ncaaf')
        ->andReturn([
            cfbOddsEvent(
                id: 'cfb-alabama-ecu',
                home: 'Alabama Crimson Tide',
                away: 'East Carolina Pirates',
                startsAt: $start,
            ),
        ]);

    $updated = (new SyncOddsForGames($oddsService, app(SportsViewCache::class)))->execute(7);

    $game->refresh();

    expect($updated)->toBe(1)
        ->and($game->odds_api_event_id)->toBe('cfb-alabama-ecu')
        ->and(data_get($game->odds_data, 'home_team'))->toBe('Alabama Crimson Tide')
        ->and($game->odds_updated_at)->not->toBeNull();
});

it('treats stored cfb game times as utc when enforcing match tolerance', function () {
    config()->set('app.timezone', 'America/Chicago');

    $homeTeam = Team::factory()->create([
        'school' => 'Alabama',
        'mascot' => 'Crimson Tide',
        'abbreviation' => 'ALA',
    ]);
    $awayTeam = Team::factory()->create([
        'school' => 'East Carolina',
        'mascot' => 'Pirates',
        'abbreviation' => 'ECU',
    ]);
    $gameStart = now('UTC')->addDays(2)->startOfDay()->addHours(20);
    $providerStart = $gameStart->copy()->addHours(10);

    $game = Game::factory()->create([
        'game_date' => $gameStart->toDateString(),
        'game_time' => $gameStart->format('H:i:s'),
        'status' => 'STATUS_SCHEDULED',
        'home_team_id' => $homeTeam->id,
        'away_team_id' => $awayTeam->id,
        'odds_api_event_id' => null,
        'odds_data' => null,
        'odds_updated_at' => null,
    ]);

    $oddsService = m::mock(OddsApiService::class)->makePartial();
    $oddsService->shouldReceive('getOdds')
        ->once()
        ->with('americanfootball_ncaaf')
        ->andReturn([
            cfbOddsEvent(
                id: 'cfb-outside-tolerance',
                home: 'Alabama Crimson Tide',
                away: 'East Carolina Pirates',
                startsAt: $providerStart,
            ),
        ]);

    $updated = (new SyncOddsForGames($oddsService, app(SportsViewCache::class)))->execute(7);

    expect($updated)->toBe(0)
        ->and($game->fresh()->odds_api_event_id)->toBeNull();
});

/**
 * @return array<string, mixed>
 */
function cfbOddsEvent(string $id, string $home, string $away, CarbonInterface $startsAt): array
{
    return [
        'id' => $id,
        'home_team' => $home,
        'away_team' => $away,
        'commence_time' => $startsAt->toIso8601String(),
        'bookmakers' => [
            [
                'key' => 'draftkings',
                'title' => 'DraftKings',
                'markets' => [
                    [
                        'key' => 'h2h',
                        'outcomes' => [
                            ['name' => $home, 'price' => -120],
                            ['name' => $away, 'price' => 100],
                        ],
                    ],
                ],
            ],
        ],
    ];
}

it('does not assign another school matchup based on mascot or abbreviation fragments', function (
    string $homeSchool, string $homeMascot, string $homeAbbreviation,
    string $awaySchool, string $awayMascot, string $awayAbbreviation,
    string $providerHome, string $providerAway,
) {
    $start = now('UTC')->addDay()->setTime(17, 0);
    $game = Game::factory()->create([
        'home_team_id' => Team::factory()->create(['school' => $homeSchool, 'mascot' => $homeMascot, 'abbreviation' => $homeAbbreviation])->id,
        'away_team_id' => Team::factory()->create(['school' => $awaySchool, 'mascot' => $awayMascot, 'abbreviation' => $awayAbbreviation])->id,
        'game_date' => $start->toDateString(), 'game_time' => $start->format('H:i:s'),
        'status' => 'STATUS_SCHEDULED', 'odds_api_event_id' => null, 'odds_data' => null,
    ]);
    $service = m::mock(OddsApiService::class)->makePartial();
    $service->shouldReceive('getOdds')->once()->with('americanfootball_ncaaf')
        ->andReturn([cfbOddsEvent('unrelated-event', $providerHome, $providerAway, $start)]);
    expect((new SyncOddsForGames($service, app(SportsViewCache::class)))->execute(7))->toBe(0)
        ->and($game->fresh()->odds_api_event_id)->toBeNull()
        ->and(GameOddsSnapshot::query()->count())->toBe(0);
})->with([
    'shared mascot and mascot substring' => ['New Hampshire', 'Wildcats', 'UNH', 'Monmouth', 'Hawks', 'MONM', 'Kansas State Wildcats', 'Kansas Jayhawks'],
    'missing school identity' => ['', 'Wildcats', 'UNH', '', 'Hawks', 'MONM', 'Kansas State Wildcats', 'Kansas Jayhawks'],
    'abbreviation substring' => ['Texas', 'Longhorns', 'UT', 'Oklahoma', 'Sooners', 'OU', 'Utah Utes', 'Houston Cougars'],
]);

it('selects the correct cfb schools even when a mascot collision is scanned first', function (bool $manualMappings) {
    $start = now('UTC')->addDay()->setTime(17, 0);
    $wrong = Game::factory()->create([
        'home_team_id' => Team::factory()->create(['school' => 'New Hampshire', 'mascot' => 'Wildcats', 'abbreviation' => 'UNH'])->id,
        'away_team_id' => Team::factory()->create(['school' => 'Monmouth', 'mascot' => 'Hawks', 'abbreviation' => 'MONM'])->id,
        'game_date' => $start->toDateString(), 'game_time' => $start->format('H:i:s'),
        'status' => 'STATUS_SCHEDULED', 'odds_api_event_id' => null, 'odds_data' => null,
    ]);
    $correct = Game::factory()->create([
        'home_team_id' => Team::factory()->create(['school' => 'Kansas State', 'mascot' => 'Wildcats', 'abbreviation' => 'KSU'])->id,
        'away_team_id' => Team::factory()->create(['school' => 'Kansas', 'mascot' => 'Jayhawks', 'abbreviation' => 'KU'])->id,
        'game_date' => $start->toDateString(), 'game_time' => $start->format('H:i:s'),
        'status' => 'STATUS_SCHEDULED', 'odds_api_event_id' => null, 'odds_data' => null,
    ]);
    if ($manualMappings) {
        foreach (['Kansas State Wildcats', 'Kansas Jayhawks'] as $name) {
            OddsApiTeamMapping::query()->create([
                'sport' => 'americanfootball_ncaaf', 'odds_api_team_name' => $name, 'espn_team_name' => $name,
            ]);
        }
    }
    $service = m::mock(OddsApiService::class)->makePartial();
    $service->shouldReceive('getOdds')->once()->with('americanfootball_ncaaf')
        ->andReturn([cfbOddsEvent('kansas-rivalry', 'Kansas State Wildcats', 'Kansas Jayhawks', $start)]);
    expect((new SyncOddsForGames($service, app(SportsViewCache::class)))->execute(7))->toBe(1)
        ->and($wrong->fresh()->odds_api_event_id)->toBeNull()
        ->and($correct->fresh()->odds_api_event_id)->toBe('kansas-rivalry')
        ->and(GameOddsSnapshot::query()->value('game_id'))->toBe($correct->id);
})->with(['fuzzy matching' => false, 'explicit provider aliases' => true]);

it('preserves full school aliases without changing stored provider labels', function (string $school, string $mascot, string $providerHome) {
    $start = now('UTC')->addDay()->setTime(17, 0);
    $game = Game::factory()->create([
        'home_team_id' => Team::factory()->create(['school' => $school, 'mascot' => $mascot])->id,
        'away_team_id' => Team::factory()->create(['school' => 'New Mexico', 'mascot' => 'Lobos'])->id,
        'game_date' => $start->toDateString(), 'game_time' => $start->format('H:i:s'),
        'status' => 'STATUS_SCHEDULED', 'odds_api_event_id' => null, 'odds_data' => null,
    ]);
    $service = m::mock(OddsApiService::class)->makePartial();
    $service->shouldReceive('getOdds')->once()->with('americanfootball_ncaaf')
        ->andReturn([cfbOddsEvent('school-alias', $providerHome, 'New Mexico Lobos', $start)]);
    expect((new SyncOddsForGames($service, app(SportsViewCache::class)))->execute(7))->toBe(1)
        ->and($game->fresh()->odds_api_event_id)->toBe('school-alias')
        ->and(data_get($game->fresh()->odds_data, 'home_team'))->toBe($providerHome);
})->with([
    'App State' => ['App State', 'Mountaineers', 'Appalachian State Mountaineers'],
    'UMass' => ['Massachusetts', 'Minutemen', 'UMass Minutemen'],
    'Hawaii' => ["Hawai'i", 'Rainbow Warriors', 'Hawaii Rainbow Warriors'],
    'San Jose' => ['San José State', 'Spartans', 'San Jose State Spartans'],
]);

it('respects existing canonical ownership before accepting cfb odds', function (bool $sameOwner) {
    $event = SportEvent::factory()->create(['sport' => 'cfb']);
    $owner = $sameOwner ? $event : SportEvent::factory()->create(['sport' => 'cfb']);
    SportEventProviderMapping::factory()->for($owner)->create([
        'provider' => 'odds_api', 'provider_event_id' => 'owned-provider-id', 'provider_uid' => null,
    ]);
    $start = now('UTC')->addDay()->setTime(17, 0);
    $game = Game::factory()->create([
        'sport_event_id' => $event->id,
        'home_team_id' => Team::factory()->create(['school' => 'Kansas State', 'mascot' => 'Wildcats'])->id,
        'away_team_id' => Team::factory()->create(['school' => 'Kansas', 'mascot' => 'Jayhawks'])->id,
        'game_date' => $start->toDateString(), 'game_time' => $start->format('H:i:s'),
        'status' => 'STATUS_SCHEDULED', 'odds_api_event_id' => null, 'odds_data' => null,
    ]);
    $service = m::mock(OddsApiService::class)->makePartial();
    $service->shouldReceive('getOdds')->once()->with('americanfootball_ncaaf')
        ->andReturn([cfbOddsEvent('owned-provider-id', 'Kansas State Wildcats', 'Kansas Jayhawks', $start)]);
    expect((new SyncOddsForGames($service, app(SportsViewCache::class)))->execute(7))->toBe($sameOwner ? 1 : 0)
        ->and($game->fresh()->sport_event_id)->toBe($event->id)
        ->and($game->fresh()->odds_api_event_id)->toBe($sameOwner ? 'owned-provider-id' : null)
        ->and(GameOddsSnapshot::query()->count())->toBe($sameOwner ? 1 : 0)
        ->and(SportEventProviderMapping::query()->value('sport_event_id'))->toBe($owner->id);
})->with(['matching canonical owner' => true, 'conflicting canonical owner' => false]);
