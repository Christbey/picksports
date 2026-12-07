<?php

use App\Actions\ESPN\CFB\SyncGameDetails;
use App\Actions\ESPN\CFB\SyncPlayerStats;
use App\Actions\ESPN\CFB\SyncPlays;
use App\Actions\ESPN\CFB\SyncTeamStats;
use App\Models\CFB\Game;
use App\Models\CFB\GameDataCheck;
use App\Models\CFB\Team;
use App\Models\CFB\TeamStat;
use App\Models\ProviderSourceFile;
use App\Services\CFB\Data\CfbDataReadiness;
use App\Services\CFB\Data\CfbGameDataValidator;
use App\Services\CFB\Data\CfbOfficialPlayerCreditRepair;
use App\Services\CFB\Data\CfbPlayerCreditTeamAdmission;
use App\Services\CFB\Data\CfbSourceRevision;
use App\Services\CFB\Data\PlayerCredit\Inspection;
use App\Services\ESPN\CFB\EspnService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../../Support/CfbPlayerCreditFixtures.php';

it('requires separate effective player team and play admissions without promoting the raw boxscore', function () {
    [$game, $proposal] = creditInspectionFixture('cfb856');
    config(['cfb_player_credit_corrections.cases.'.$game->espn_event_id.'.official_sha256' => $proposal['official_sha256'],
        'cfb_player_credit_corrections.cases.'.$game->espn_event_id.'.packet_sha256' => $proposal['packet_sha256']]);
    $payload = app(Inspection::class)->check($game, $proposal['raw_check_id'])['payload'];
    foreach ([$game->homeTeam, $game->awayTeam] as $team) {
        $values = array_fill_keys(array_diff((new TeamStat)->getFillable(), ['game_id', 'team_id', 'team_type']), null);
        TeamStat::where('game_id', $game->id)->where('team_id', $team->id)->update([...$values, 'total_yards' => 100, 'passing_yards' => 60, 'rushing_yards' => 40]);
        $payload['boxscore']['teams'][] = ['team' => ['id' => (string) $team->espn_id], 'statistics' => [
            ['name' => 'totalYards', 'displayValue' => '100'], ['name' => 'netPassingYards', 'displayValue' => '60'], ['name' => 'rushingYards', 'displayValue' => '40']]];
    }
    $source = app(CfbSourceRevision::class);
    $raw = $source->record($game, 'boxscore', $payload, ['state' => 'complete', 'discrepancies' => [], 'evidence' => ['synthetic_raw_assessment' => true]]);
    $proposal['raw_check_id'] = $raw->id;
    $repair = app(CfbOfficialPlayerCreditRepair::class);
    $repair->qualifySyntheticApply($game, $proposal, $repair->inspect($game, $proposal)['fingerprint']);
    $readiness = app(CfbDataReadiness::class);
    expect($readiness->forGame($game)['ready'])->toBeFalse()->and($readiness->acceptedCheck($game, 'boxscore'))->toBeNull();
    $team = app(CfbPlayerCreditTeamAdmission::class);
    $teamPlan = $team->inspect($game, $raw->id);
    $team->qualifySyntheticApply($game, $raw->id, $teamPlan['fingerprint']);
    expect($readiness->coreBoxscoreReady($game))->toBeTrue()
        ->and($readiness->forGame($game)['ready'])->toBeFalse()
        ->and($readiness->forGame($game)['components']['boxscore']['accepted'])->toBeFalse()
        ->and($raw->fresh()->accepted_at)->toBeNull();
    // Explicit synthetic observed completeness, not inferred from effective player or team receipts.
    $plays = $source->record($game, 'plays', ['synthetic_final_plays' => 'separately_assessed'],
        ['state' => 'complete', 'discrepancies' => [], 'evidence' => ['synthetic_play_assessment' => true]]);
    expect($readiness->forGame($game)['ready'])->toBeFalse();
    $plays->update(['accepted_at' => now()]);
    expect($readiness->forGame($game)['ready'])->toBeTrue()->and($readiness->acceptedCheck($game, 'boxscore'))->toBeNull();
    $teamOriginal = Team::getEventDispatcher();
    $teamDispatcher = clone $teamOriginal;
    $teamChanged = false;
    $expectedEspn = (string) $game->homeTeam->espn_id;
    $teamDispatcher->listen('eloquent.retrieved: '.Team::class, function ($model) use ($game, &$teamChanged) {
        if (! $teamChanged && $model->id === $game->home_team_id) {
            $teamChanged = true;
            DB::table('cfb_teams')->where('id', $model->id)->update(['espn_id' => '9991234']);
        }
    });
    Team::setEventDispatcher($teamDispatcher);
    try {
        expect($team->currentProof($game))->toBeNull()->and($teamChanged)->toBeTrue();
    } finally {
        Team::setEventDispatcher($teamOriginal);
        DB::table('cfb_teams')->where('id', $game->home_team_id)->update(['espn_id' => $expectedEspn]);
    }
    expect($raw->fresh()->accepted_at)->toBeNull();
    TeamStat::where('game_id', $game->id)->where('team_id', $game->home_team_id)->update(['passing_yards' => 61]);
    expect($team->currentProof($game))->toBeNull()->and($readiness->forGame($game)['ready'])->toBeFalse();
});

it('refuses missing direct raw team facts instead of deriving them from players or stored rows', function () {
    [$game,$proposal] = creditInspectionFixture('cfb7045');
    expect(fn () => app(CfbPlayerCreditTeamAdmission::class)->inspect($game, $proposal['raw_check_id']))
        ->toThrow(RuntimeException::class, 'Two observed team sections required');
});

it('admits repeated player and team stages as retained zero writes without raw acceptance or timestamp churn', function () {
    [$game,$proposal] = creditInspectionFixture('cfb856');
    config(['cfb_player_credit_corrections.cases.'.$game->espn_event_id.'.official_sha256' => $proposal['official_sha256'],
        'cfb_player_credit_corrections.cases.'.$game->espn_event_id.'.packet_sha256' => $proposal['packet_sha256']]);
    $payload = app(Inspection::class)->check($game, $proposal['raw_check_id'])['payload'];
    foreach ([$game->homeTeam, $game->awayTeam] as $team) {
        $values = array_fill_keys(array_diff((new TeamStat)->getFillable(), ['game_id', 'team_id', 'team_type']), null);
        TeamStat::where('game_id', $game->id)->where('team_id', $team->id)->update([...$values, 'total_yards' => 100, 'passing_yards' => 60, 'rushing_yards' => 40]);
        $payload['boxscore']['teams'][] = ['team' => ['id' => (string) $team->espn_id], 'statistics' => [['name' => 'totalYards', 'displayValue' => '100'], ['name' => 'netPassingYards', 'displayValue' => '60'], ['name' => 'rushingYards', 'displayValue' => '40']]];
    }
    $validation = ['state' => 'complete', 'discrepancies' => [], 'evidence' => ['synthetic_raw_assessment' => true]];
    $check = app(CfbSourceRevision::class)->record($game, 'boxscore', $payload, $validation);
    $proposal['raw_check_id'] = $check->id;
    $repair = app(CfbOfficialPlayerCreditRepair::class);
    $plan = $repair->inspect($game, $proposal);
    $repair->qualifySyntheticApply($game, $proposal, $plan['fingerprint']);
    // The player decision exists first. Independent team admission is a distinct next operation.
    expect($repair->currentProof($game))->not->toBeNull()->and(app(CfbPlayerCreditTeamAdmission::class)->currentProof($game))->toBeNull();
    $team = app(CfbPlayerCreditTeamAdmission::class);
    $teamPlan = $team->inspect($game, $check->id);
    $team->qualifySyntheticApply($game, $check->id, $teamPlan['fingerprint']);
    $beforePlayers = app(Inspection::class)->cohort($game);
    $beforeTeams = app(Inspection::class)->teamCohort($game);
    $this->travel(20)->minutes();
    DB::table('cfb_games')->where('id', $game->id)->update(['updated_at' => now()]);
    $game->refresh();
    $this->mock(CfbGameDataValidator::class)->shouldReceive('boxscore')->andReturn($validation);
    $teamWriter = Mockery::mock(SyncTeamStats::class);
    $teamWriter->shouldNotReceive('execute');
    $stage = new class(Mockery::mock(EspnService::class), app(SyncPlayerStats::class), $teamWriter, Mockery::mock(SyncPlays::class)) extends SyncGameDetails
    {
        public function stage(array $payload, Game $game, GameDataCheck $check): array
        {
            return $this->admitBoxscoreProjection($payload, $game, $check);
        }
    };
    $result = DB::transaction(fn () => $stage->stage($payload, $game, $check));
    expect($result['player_stats'])->toBe(0)->and($result['team_stats'])->toBe(0)
        ->and($result['player_admission']['outcome'])->toBe('qualified_retained')->and($result['team_admission']['outcome'])->toBe('qualified_retained')
        ->and($check->fresh()->accepted_at)->toBeNull()->and(app(Inspection::class)->cohort($game))->toBe($beforePlayers)
        ->and(app(Inspection::class)->teamCohort($game))->toBe($beforeTeams)->and($repair->currentProof($game))->not->toBeNull();
    $this->travelBack();
});

it('shares opponent defensive totals with the writer while admitting only matching retained team fields', function () {
    [$game,$proposal] = creditInspectionFixture('cfb7045');
    config(['cfb_player_credit_corrections.cases.'.$game->espn_event_id.'.official_sha256' => $proposal['official_sha256'],
        'cfb_player_credit_corrections.cases.'.$game->espn_event_id.'.packet_sha256' => $proposal['packet_sha256']]);
    $payload = app(Inspection::class)->check($game, $proposal['raw_check_id'])['payload'];
    foreach (['home', 'away'] as $side) {
        $team = $game->{$side.'Team'};
        $values = array_fill_keys(array_diff((new TeamStat)->getFillable(), ['game_id', 'team_id', 'team_type']), null);
        TeamStat::where('game_id', $game->id)->where('team_id', $team->id)->update([...$values, 'total_yards' => 100, 'passing_yards' => 60, 'rushing_yards' => 40,
            'sacks_allowed' => $side === 'home' ? 2 : 0]);
        $payload['boxscore']['teams'][] = ['team' => ['id' => (string) $team->espn_id], 'statistics' => [
            ['name' => 'totalYards', 'displayValue' => '100'], ['name' => 'netPassingYards', 'displayValue' => '60'], ['name' => 'rushingYards', 'displayValue' => '40']]];
        $payload['boxscore']['players'][] = ['team' => ['id' => (string) $team->espn_id], 'statistics' => [
            ['name' => 'defensive', 'keys' => ['tackles', 'sacks'], 'totals' => ['40', $side === 'home' ? '0' : '2']]]];
    }
    $writer = new class extends SyncTeamStats
    {
        public function projected(array $attributes, array $team, Game $game, array $payload): array
        {
            return $this->additionalTeamAttributes($attributes, $team, $game, $payload);
        }
    };
    expect($writer->projected(['team_id' => $game->home_team_id, 'sacks_allowed' => null], $payload['boxscore']['teams'][0], $game, $payload)['sacks_allowed'])->toBe(2);
    $raw = app(CfbSourceRevision::class)->record($game, 'boxscore', $payload, ['state' => 'complete', 'discrepancies' => [], 'evidence' => ['synthetic_raw_assessment' => true]]);
    $proposal['raw_check_id'] = $raw->id;
    $repair = app(CfbOfficialPlayerCreditRepair::class);
    $repair->qualifySyntheticApply($game, $proposal, $repair->inspect($game, $proposal)['fingerprint']);
    $admission = app(CfbPlayerCreditTeamAdmission::class);
    $plan = $admission->inspect($game, $raw->id);
    expect($plan['document']['projection'][$game->home_team_id]['sacks_allowed'])->toBe(2)
        ->and($plan['document']['projection'][$game->away_team_id]['sacks_allowed'])->toBe(0);
    $admission->qualifySyntheticApply($game, $raw->id, $plan['fingerprint']);
    expect($admission->currentProof($game))->not->toBeNull()->and($raw->fresh()->accepted_at)->toBeNull();
    $file = ProviderSourceFile::where('sha256', $raw->source_hash)->firstOrFail();
    $disk = Storage::disk($file->disk);
    $retainedBody = $disk->get($file->object_key);
    $disk->put($file->object_key, $retainedBody.' ');
    expect($admission->currentProof($game))->toBeNull();
    $disk->put($file->object_key, $retainedBody);
    expect($admission->currentProof($game))->not->toBeNull();
    TeamStat::where('game_id', $game->id)->where('team_id', $game->home_team_id)->update(['sacks_allowed' => 3]);
    expect($admission->currentProof($game))->toBeNull()
        ->and(fn () => $admission->inspect($game, $raw->id))->toThrow(RuntimeException::class, 'Stored team field');
});

it('refuses conflicting valid opponent aggregates before either team row is replaced', function () {
    [$game,$proposal] = creditInspectionFixture('cfb7045');
    $payload = ['boxscore' => ['teams' => [], 'players' => []]];
    foreach (['home', 'away'] as $side) {
        $team = $game->{$side.'Team'};
        $payload['boxscore']['teams'][] = ['team' => ['id' => (string) $team->espn_id], 'statistics' => [
            ['name' => 'totalYards', 'displayValue' => '100'], ['name' => 'netPassingYards', 'displayValue' => '60'], ['name' => 'rushingYards', 'displayValue' => '40']]];
    }
    // Home defensive totals are consumed by the second (away) team projection.
    $payload['boxscore']['players'][] = ['team' => ['id' => (string) $game->homeTeam->espn_id], 'statistics' => [
        ['name' => 'defensive', 'keys' => ['sacks'], 'totals' => ['2']], ['name' => 'defensive', 'keys' => ['sacks'], 'totals' => ['3']]]];
    // Isolate actual writer replacement atomicity from unrelated player-grade validation.
    $this->mock(CfbGameDataValidator::class)->shouldReceive('boxscore')->twice()->andReturn(['state' => 'complete', 'evidence' => ['team_attributed_stats' => []]]);
    $before = DB::table('cfb_team_stats')->where('game_id', $game->id)->orderBy('id')->get()->all();
    expect(app(SyncTeamStats::class)->execute($payload, $game))->toBe(0)
        ->and(DB::table('cfb_team_stats')->where('game_id', $game->id)->orderBy('id')->get()->all())->toEqual($before);
});
