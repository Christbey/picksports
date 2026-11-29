<?php

use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\Team;
use App\Models\CFB\TeamSeasonAffiliation;
use App\Services\CollegeFootballData\CollegeFootballDataService;
use App\Support\CfbSeasonAffiliationResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

it('refuses acknowledged affiliation synchronization when a persistence callback changes its result', function (string $fault) {
    $this->travelTo(now()->setDate(2026, 9, 19));
    $team = Team::factory()->create(['cfbd_team_id' => 77]);
    if (! in_array($fault, ['create-veto', 'positive'], true)) {
        TeamSeasonAffiliation::query()->create(['team_id' => $team->id, 'season' => 2025, 'subdivision' => 'FBS', 'conference' => 'Old Conference', 'division' => null, 'source' => 'cfbd_fbs_membership']);
    }
    $this->mock(CollegeFootballDataService::class)->shouldReceive('getFbsTeams')->once()->with(2025)->andReturn([
        ['id' => 77, 'school' => $team->school, 'conference' => 'Sun Belt', 'division' => 'East', 'classification' => 'fbs'],
    ]);
    $teamBefore = (array) DB::table('cfb_teams')->where('id', $team->id)->first();
    $before = DB::table('cfb_team_season_affiliations')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    $original = Model::getEventDispatcher();
    $owned = clone $original;
    $hits = 0;
    $event = in_array($fault, ['create-veto', 'positive'], true) ? 'creating' : 'updating';
    $owned->listen('eloquent.'.$event.': '.TeamSeasonAffiliation::class, function (TeamSeasonAffiliation $row) use (&$hits, $fault, $team) {
        if ((int) $row->team_id !== (int) $team->id || (int) $row->season !== 2025) {
            return null;
        }
        $hits++;
        if (str_starts_with($fault, 'positive')) {
            return null;
        }
        if ($fault === 'true-rewrite') {
            $row->conference = 'Unexpected Conference';

            return null;
        }

        return false;
    });
    Model::setEventDispatcher($owned);
    $normal = false;
    $exit = null;
    $refusal = null;
    try {
        try {
            $exit = Artisan::call('cfb:sync-season-affiliations', ['--season' => 2025, '--minimum-teams' => 1]);
            $normal = true;
        } catch (EloAdmissionRefused $exception) {
            $refusal = $exception->reason;
        }
        $after = DB::table('cfb_team_season_affiliations')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $evidence = ['fault' => $fault, 'hits' => $hits, 'normal_return' => $normal, 'exit' => $exit, 'refusal' => $refusal, 'team_before' => $teamBefore, 'team_after' => (array) DB::table('cfb_teams')->where('id', $team->id)->first(), 'before' => $before, 'after' => $after];
        if ($trace = getenv('PICKSPORTS_AFFILIATION_ACK_TRACE')) {
            file_put_contents($trace, json_encode($evidence, JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
        }
        expect($hits)->toBe(1);
        if (str_starts_with($fault, 'positive')) {
            expect($normal)->toBeTrue()->and($exit)->toBe(0)->and($refusal)->toBeNull();
            $stored = TeamSeasonAffiliation::query()->where('team_id', $team->id)->where('season', 2025)->sole();
            expect($stored->conference)->toBe('Sun Belt')->and($stored->source)->toBe('cfbd_fbs_membership')
                ->and((int) $stored->team_id)->toBe((int) $team->id)->and((int) $stored->season)->toBe(2025);
        } else {
            expect($refusal)->toBe($fault === 'true-rewrite' ? 'cfb_affiliation_persistence_value_changed' : 'cfb_affiliation_persistence_canceled');
            expect($normal && $exit === 0)->toBeFalse()->and($after)->toBe($before)
                ->and((array) DB::table('cfb_teams')->where('id', $team->id)->first())->toBe($teamBefore);
        }
    } finally {
        Model::setEventDispatcher($original);
    }
})->with(['create-veto', 'update-veto', 'true-rewrite', 'positive', 'positive-update']);

it('rolls back the complete membership cohort when a later callback corrupts an earlier acknowledged row', function (string $target) {
    $this->travelTo(now()->setDate(2026, 9, 19));
    $first = Team::factory()->create(['cfbd_team_id' => null, 'school' => 'First Synthetic School']);
    $second = Team::factory()->create(['cfbd_team_id' => 88, 'school' => 'Second Synthetic School']);
    $this->mock(CollegeFootballDataService::class)->shouldReceive('getFbsTeams')->once()->with(2025)->andReturn([
        ['id' => 77, 'school' => $first->school, 'conference' => 'Sun Belt', 'classification' => 'fbs'],
        ['id' => 88, 'school' => $second->school, 'conference' => 'Sun Belt', 'classification' => 'fbs'],
    ]);
    $snapshot = fn () => [
        'teams' => DB::table('cfb_teams')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        'affiliations' => DB::table('cfb_team_season_affiliations')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
    ];
    $before = $snapshot();
    $original = Model::getEventDispatcher();
    $owned = clone $original;
    $hits = 0;
    $owned->listen('eloquent.creating: '.TeamSeasonAffiliation::class, function (TeamSeasonAffiliation $row) use (&$hits, $target, $first, $second) {
        if ((int) $row->team_id !== (int) $second->id) {
            return null;
        }
        $hits++;
        if ($target === 'mapping') {
            DB::table('cfb_teams')->where('id', $first->id)->update(['cfbd_team_id' => 999]);
        } else {
            DB::table('cfb_team_season_affiliations')->where('team_id', $first->id)->where('season', 2025)->update(['conference' => 'Unexpected Conference']);
        }

        return null;
    });
    Model::setEventDispatcher($owned);
    $normal = false;
    $exit = null;
    $refusal = null;
    try {
        try {
            $exit = Artisan::call('cfb:sync-season-affiliations', ['--season' => 2025, '--minimum-teams' => 2]);
            $normal = true;
        } catch (EloAdmissionRefused $exception) {
            $refusal = $exception->reason;
        }
        $after = $snapshot();
        if ($trace = getenv('PICKSPORTS_AFFILIATION_ACK_TRACE')) {
            file_put_contents($trace, json_encode(['fault' => 'later-'.$target, 'hits' => $hits, 'normal_return' => $normal, 'exit' => $exit, 'refusal' => $refusal, 'before' => $before, 'after' => $after], JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
        }
        expect($hits)->toBe(1)->and($normal)->toBeFalse()
            ->and($refusal)->toBe('cfb_affiliation_persistence_value_changed')->and($after)->toBe($before);
    } finally {
        Model::setEventDispatcher($original);
    }
})->with(['mapping', 'affiliation']);

it('refuses direct affiliation identity overrides without touching either team membership', function (string $key) {
    $team = Team::factory()->create();
    $other = Team::factory()->create();
    $before = DB::table('cfb_team_season_affiliations')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    $attributes = ['subdivision' => 'FBS', 'conference' => 'Sun Belt', 'division' => null, 'source' => 'synthetic_direct', $key => $key === 'season' ? 2024 : $other->id];
    expect(fn () => app(CfbSeasonAffiliationResolver::class)->ensureForSeason($team, 2025, $attributes))
        ->toThrow(EloAdmissionRefused::class, 'cfb_affiliation_persistence_attributes_invalid');
    expect(DB::table('cfb_team_season_affiliations')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all())->toBe($before);
})->with(['team_id', 'season', 'id']);

it('acknowledges direct explicit affiliation creation and update with the original team and season', function () {
    $team = Team::factory()->create();
    $resolver = app(CfbSeasonAffiliationResolver::class);
    $attributes = ['subdivision' => 'FBS', 'conference' => 'Sun Belt', 'division' => null, 'source' => 'synthetic_direct'];
    $first = $resolver->ensureForSeason($team, 2025, $attributes);
    $second = $resolver->ensureForSeason($team, 2025, [...$attributes, 'conference' => 'Conference USA']);
    $stored = DB::table('cfb_team_season_affiliations')->where('id', $first->id)->sole();
    expect($second->id)->toBe($first->id)->and((int) $stored->team_id)->toBe((int) $team->id)
        ->and((int) $stored->season)->toBe(2025)->and($stored->conference)->toBe('Conference USA')
        ->and($stored->source)->toBe('synthetic_direct');
});
