<?php

use App\Actions\ESPN\CBB\SyncTeams;
use App\Models\CBB\Team;
use App\Services\ESPN\CBB\EspnService;
use Illuminate\Support\Facades\Http;

function cbbSeasonGroupRef(string $id, int $season = 2027): string
{
    return "https://sports.core.api.espn.com/v2/sports/basketball/leagues/mens-college-basketball/seasons/{$season}/types/2/groups/{$id}";
}

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 12, 9));
    config(['cbb.season.default' => 2027]);
    Http::preventStrayRequests();
    $this->teamPayload = ['id' => '235', 'location' => 'Memphis', 'name' => 'Tigers', 'abbreviation' => 'MEM',
        'groups' => ['id' => '50', 'name' => 'NCAA Division I', 'isConference' => false, 'parent' => ['id' => '52', 'name' => 'NCAA Basketball']]];
    $this->seasonPayload = ['id' => '235', 'groups' => ['$ref' => cbbSeasonGroupRef('62')]];
    $this->conferencePayload = ['id' => '62', 'name' => 'American Conference', 'isConference' => true, 'parent' => ['$ref' => cbbSeasonGroupRef('50')]];
});

function fakeCbbMembership(array $team, ?array $season, ?array $conference, ?array $parent): void
{
    Http::fake([
        '*site.api.espn.com/*/teams/235' => Http::response(['team' => $team]),
        '*seasons/2027/teams/235' => Http::response($season ?? [], $season === null ? 503 : 200),
        cbbSeasonGroupRef('62') => Http::response($conference ?? [], $conference === null ? 503 : 200),
        cbbSeasonGroupRef('50') => Http::response($parent ?? [], $parent === null ? 503 : 200),
        cbbSeasonGroupRef('51') => Http::response(['id' => '51', 'name' => 'Non-NCAA Division I', 'isConference' => false]),
    ]);
}

it('persists the seasonal American conference instead of the generic site division', function (?int $configuredSeason) {
    config(['cbb.season.default' => $configuredSeason]);
    $team = Team::factory()->create(['espn_id' => '235', 'abbreviation' => 'MEM', 'conference' => 'NCAA Division I', 'division' => 'NCAA Basketball', 'elo_rating' => 1512]);
    fakeCbbMembership($this->teamPayload, $this->seasonPayload, $this->conferencePayload, ['id' => '50', 'name' => 'NCAA Division I', 'isConference' => false]);

    $this->artisan('espn:sync-cbb-teams', ['--espn-id' => '235'])->assertSuccessful();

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
        'wrong_season' => $season['groups']['$ref'] = cbbSeasonGroupRef('62', 2026),
        'missing_parent' => $parent = null,
        'generic_group' => $conference['isConference'] = false,
        'wrong_group' => $conference['id'] = '50',
    };
    fakeCbbMembership($this->teamPayload, $season, $conference, $parent);

    $this->artisan('espn:sync-cbb-teams', ['--espn-id' => '235'])->assertSuccessful();

    expect($team->fresh())->conference->toBe('American Conference')->division->toBe('NCAA Division I');
})->with(['unavailable', 'wrong_team', 'wrong_season', 'missing_parent', 'generic_group', 'wrong_group']);

it('clears stale conference membership only from verified non-D1 season evidence', function () {
    $team = Team::factory()->create(['espn_id' => '235', 'abbreviation' => 'MEM', 'conference' => 'Northeast Conference', 'division' => 'NCAA Division I']);
    $season = $this->seasonPayload;
    $season['groups']['$ref'] = cbbSeasonGroupRef('51');
    fakeCbbMembership($this->teamPayload, $season, null, null);

    $this->artisan('espn:sync-cbb-teams', ['--espn-id' => '235'])->assertSuccessful();

    expect($team->fresh())->conference->toBeNull()->division->toBe('Non-NCAA Division I');
});

it('reuses verified season groups without persisting classifications', function () {
    fakeCbbMembership($this->teamPayload, $this->seasonPayload, $this->conferencePayload, ['id' => '50', 'name' => 'NCAA Division I', 'isConference' => false]);
    $action = new SyncTeams(app(EspnService::class));
    expect($action->classificationForSeason('235', 2027))->toBe(['conference' => 'American Conference', 'division' => 'NCAA Division I']);
    expect($action->classificationForSeason('235', 2027))->toBe(['conference' => 'American Conference', 'division' => 'NCAA Division I']);
    Http::assertSentCount(3);
    expect(Team::count())->toBe(0);
});

it('uses the agreed five power conferences', function () {
    expect(config('cbb.teams.power_conferences'))->toBe(['ACC', 'Big 12', 'Big East', 'Big Ten', 'SEC']);
});
