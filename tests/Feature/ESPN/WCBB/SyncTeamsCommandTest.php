<?php

use App\Actions\ESPN\WCBB\SyncTeams;
use App\Models\WCBB\Team;
use App\Services\ESPN\WCBB\EspnService;
use Illuminate\Support\Facades\Http;

function wcbbSeasonGroupRef(string $id, int $season = 2027): string
{
    return "https://sports.core.api.espn.com/v2/sports/basketball/leagues/womens-college-basketball/seasons/{$season}/types/2/groups/{$id}";
}

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 12, 9));
    config(['wcbb.season.default' => 2027]);
    Http::preventStrayRequests();
    $this->teamPayload = ['id' => '235', 'location' => 'Memphis', 'name' => 'Tigers', 'abbreviation' => 'MEM',
        'groups' => ['id' => '50', 'name' => 'NCAA Division I', 'isConference' => false, 'parent' => ['id' => '52', 'name' => 'NCAA Basketball']]];
    $this->seasonPayload = ['id' => '235', 'groups' => ['$ref' => wcbbSeasonGroupRef('62')]];
    $this->conferencePayload = ['id' => '62', 'name' => 'American Conference', 'isConference' => true, 'parent' => ['$ref' => wcbbSeasonGroupRef('50')]];
});

function fakeWwcbbMembership(array $team, ?array $season, ?array $conference, ?array $parent): void
{
    Http::fake([
        '*site.api.espn.com/*/teams/235' => Http::response(['team' => $team]),
        '*seasons/2027/teams/235' => Http::response($season ?? [], $season === null ? 503 : 200),
        wcbbSeasonGroupRef('62') => Http::response($conference ?? [], $conference === null ? 503 : 200),
        wcbbSeasonGroupRef('50') => Http::response($parent ?? [], $parent === null ? 503 : 200),
        wcbbSeasonGroupRef('51') => Http::response(['id' => '51', 'name' => 'Non-NCAA Division I', 'isConference' => false]),
    ]);
}

it('persists the seasonal American conference instead of the generic site division', function (?int $configuredSeason) {
    config(['wcbb.season.default' => $configuredSeason]);
    $team = Team::factory()->create(['espn_id' => '235', 'abbreviation' => 'MEM', 'conference' => 'NCAA Division I', 'division' => 'NCAA Basketball', 'elo_rating' => 1512]);
    fakeWwcbbMembership($this->teamPayload, $this->seasonPayload, $this->conferencePayload, ['id' => '50', 'name' => 'NCAA Division I', 'isConference' => false]);

    $this->artisan('espn:sync-wcbb-teams', ['--espn-id' => '235'])->assertSuccessful();

    expect($team->fresh())->conference->toBe('American Conference')->division->toBe('NCAA Division I')->elo_rating->toEqual(1512);
})->with([2027, null]);

it('preserves stored classification when season evidence is incomplete or inconsistent', function (string $failure) {
    $team = Team::factory()->create(['espn_id' => '235', 'abbreviation' => 'MEM', 'conference' => 'American Conference', 'division' => 'NCAA Division I']);
    $season = $this->seasonPayload;
    $conference = $this->conferencePayload;
    $parent = ['id' => '50', 'name' => 'NCAA Division I', 'isConference' => false];
    match ($failure) {
        'unavailable' => $season = null,
        'wrong_team' => $season['id'] = '999',
        'wrong_season' => $season['groups']['$ref'] = wcbbSeasonGroupRef('62', 2026),
        'wrong_league' => $season['groups']['$ref'] = str_replace('womens-college-basketball', 'mens-college-basketball', wcbbSeasonGroupRef('62')),
        'missing_parent' => $parent = null,
        'generic_group' => $conference['isConference'] = false,
        'wrong_group' => $conference['id'] = '50',
    };
    fakeWwcbbMembership($this->teamPayload, $season, $conference, $parent);

    $this->artisan('espn:sync-wcbb-teams', ['--espn-id' => '235'])->assertSuccessful();

    expect($team->fresh())->conference->toBe('American Conference')->division->toBe('NCAA Division I');
})->with(['unavailable', 'wrong_team', 'wrong_season', 'wrong_league', 'missing_parent', 'generic_group', 'wrong_group']);

it('clears stale conference membership only from verified non-D1 season evidence', function () {
    $team = Team::factory()->create(['espn_id' => '235', 'abbreviation' => 'MEM', 'conference' => 'Northeast Conference', 'division' => 'NCAA Division I']);
    $season = $this->seasonPayload;
    $season['groups']['$ref'] = wcbbSeasonGroupRef('51');
    fakeWwcbbMembership($this->teamPayload, $season, null, null);

    $this->artisan('espn:sync-wcbb-teams', ['--espn-id' => '235'])->assertSuccessful();

    expect($team->fresh())->conference->toBeNull()->division->toBe('Non-NCAA Division I');
});

it('reuses verified season groups without persisting classifications', function () {
    fakeWwcbbMembership($this->teamPayload, $this->seasonPayload, $this->conferencePayload, ['id' => '50', 'name' => 'NCAA Division I', 'isConference' => false]);
    $action = new SyncTeams(app(EspnService::class));
    expect($action->classificationForSeason('235', 2027))->toBe(['conference' => 'American Conference', 'division' => 'NCAA Division I']);
    expect($action->classificationForSeason('235', 2027))->toBe(['conference' => 'American Conference', 'division' => 'NCAA Division I']);
    Http::assertSentCount(3);
    expect(Team::count())->toBe(0);
});
