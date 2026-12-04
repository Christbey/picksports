<?php

use App\Models\CFB\FpiRating;
use App\Models\CFB\Team;
use App\Models\CfbdTeamMapping;
use App\Services\CollegeFootballData\CollegeFootballDataService;
use Illuminate\Support\Facades\Artisan;

it('preserves existing rating bytes when required source admission fails', function (array $rows, string $requirement) {
    $team = Team::factory()->create(['school' => 'Known College', 'division' => 'FBS']);
    $rating = FpiRating::factory()->create(['team_id' => $team->id, 'season' => 2026, 'week' => 3, 'fpi' => 5])->fresh();
    $before = $rating->getRawOriginal();
    $this->mock(CollegeFootballDataService::class)->shouldReceive('getFpiRatings')->once()->with(2026)->andReturn($rows);
    $this->artisan('cfb:import-fpi', ['--season' => 2026, '--week' => 3, $requirement => true])->assertFailed();
    expect($rating->fresh()->getRawOriginal())->toBe($before);
})->with([
    'unmatched partial batch' => [[['team' => 'Known College', 'fpi' => 10], ['team' => 'Missing College', 'fpi' => 12]], '--require-complete'],
    'duplicate team batch' => [[['team' => 'Known College', 'fpi' => 10], ['team' => 'Known College', 'fpi' => 20]], '--require-complete'],
    'unusable required row' => [[['team' => 'Known College']], '--require-data'],
]);

it('does not persist inferred identity bindings from a rejected complete batch', function () {
    $team = Team::factory()->create(['school' => 'Existing College', 'division' => 'FBS', 'cfbd_team_id' => null]);
    CfbdTeamMapping::query()->create(['cfbd_team_id' => 99, 'cfbd_team_name' => 'Provider College', 'espn_team_name' => 'Existing College', 'sport' => 'cfb']);
    $this->mock(CollegeFootballDataService::class)->shouldReceive('getFpiRatings')->once()->with(2026)->andReturn([
        ['team' => 'Provider College', 'fpi' => 10], ['team' => 'Missing College', 'fpi' => 12],
    ]);
    $this->artisan('cfb:import-fpi', ['--season' => 2026, '--week' => 3, '--require-complete' => true])->assertFailed();
    expect($team->fresh()->cfbd_team_id)->toBeNull()->and(FpiRating::query()->count())->toBe(0);
});

it('rolls back earlier rating writes when a later source row throws', function () {
    $team = Team::factory()->create(['school' => 'Known College', 'division' => 'FBS']);
    $rating = FpiRating::factory()->create(['team_id' => $team->id, 'season' => 2026, 'week' => 3, 'fpi' => 5])->fresh();
    $before = $rating->getRawOriginal();
    $this->mock(CollegeFootballDataService::class)->shouldReceive('getFpiRatings')->once()->with(2026)->andReturn([
        ['team' => 'Known College', 'fpi' => 10], 'invalid source row',
    ]);
    expect(fn () => Artisan::call('cfb:import-fpi', ['--season' => 2026, '--week' => 3, '--require-complete' => true]))->toThrow(TypeError::class);
    expect($rating->fresh()->getRawOriginal())->toBe($before);
});

it('uses only the two supported football mapping scopes', function (string $scope, int $exitCode) {
    $team = Team::factory()->create(['school' => 'Existing College', 'division' => 'FBS', 'cfbd_team_id' => null]);
    CfbdTeamMapping::query()->create(['cfbd_team_id' => 99, 'cfbd_team_name' => 'Provider College', 'espn_team_name' => 'Existing College', 'sport' => $scope]);
    $this->mock(CollegeFootballDataService::class)->shouldReceive('getFpiRatings')->once()->with(2026)->andReturn([
        ['team' => 'Provider College', 'fpi' => 10],
    ]);
    $this->artisan('cfb:import-fpi', ['--season' => 2026, '--week' => 3, '--require-complete' => true])->assertExitCode($exitCode);
    expect($team->fresh()->cfbd_team_id)->toBe($exitCode === 0 ? 99 : null)
        ->and(FpiRating::query()->count())->toBe($exitCode === 0 ? 1 : 0);
})->with([
    ['cfb', 0], ['americanfootball_ncaaf', 0], ['cbb', 1],
]);
