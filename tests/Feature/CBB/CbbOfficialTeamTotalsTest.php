<?php

use App\Actions\ESPN\CBB\SyncGameDetails;
use App\Actions\ESPN\CBB\SyncPlayerStats;
use App\Actions\ESPN\CBB\SyncPlays;
use App\Actions\ESPN\CBB\SyncTeamStats;
use App\Models\CBB\Game;
use App\Models\CBB\Team;
use App\Models\CBB\TeamStat;
use App\Models\ProviderImportManifest;
use App\Models\ProviderSourceFile;
use App\Services\CBB\Data\CbbOfficialTeamTotals;
use App\Services\ESPN\CBB\EspnService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('cbb-primary-test');
    config()->set('filesystems.disks.cbb-primary-test.visibility', 'private');
    config()->set('filesystems.disks.cbb-primary-test.driver', 'local');
    config()->set('cbb_official_sources.disk', 'cbb-primary-test');
    $this->primary = "%PDF-1.7\nreviewed synthetic primary totals fixture";
    config()->set('cbb_official_sources.team_totals.401928625.primary.sha256', hash('sha256', $this->primary));
    config()->set('cbb_official_sources.team_totals.401928625.primary.bytes', strlen($this->primary));
    Team::factory()->create(['id' => 176, 'espn_id' => '2623']);
    Team::factory()->create(['id' => 373, 'espn_id' => '2815']);
    $this->game = Game::factory()->create(['id' => 7959, 'espn_event_id' => '401928625', 'season' => 2027, 'home_team_id' => 176, 'away_team_id' => 373, 'game_date' => '2026-12-01', 'game_time' => '01:00:00', 'status' => 'STATUS_FINAL', 'neutral_site' => false, 'home_score' => 61, 'away_score' => 84, 'home_linescores' => [['value' => 30], ['value' => 31]], 'away_linescores' => [['value' => 33], ['value' => 51]], 'details_status' => 'failed']);
    $this->totals = app(CbbOfficialTeamTotals::class);
    $this->applyTotals = fn () => $this->totals->apply($this->game, $this->primary, $this->totals->inspect($this->game, $this->primary)['fingerprint'], 'cbb7959-primary-team-totals-20261207');
    Http::preventStrayRequests();
});

it('inspects without writes then applies a whole qualified pair idempotently without changing game fields', function () {
    $gameBefore = $this->game->fresh()->getRawOriginal();
    $this->totals->inspect($this->game, $this->primary);
    expect(TeamStat::count())->toBe(0)->and(ProviderSourceFile::count())->toBe(0);
    $result = ($this->applyTotals)();
    expect($result['outcome'])->toBe('applied')->and($result['rows_written'])->toBe(2)
        ->and($result['period_conflict']['resolved'])->toBeFalse()
        ->and($this->game->fresh()->getRawOriginal())->toBe($gameBefore);
    $before = TeamStat::orderBy('id')->get()->toArray();
    $sources = ProviderSourceFile::orderBy('id')->get()->toArray();
    $imports = ProviderImportManifest::get()->toArray();
    expect(TeamStat::where('team_id', 176)->first()->offensive_rebounds)->toBe(16)
        ->and(TeamStat::where('team_id', 373)->first()->turnovers)->toBe(13)
        ->and(TeamStat::whereNotNull('possessions')->count())->toBe(0)
        ->and(TeamStat::whereNotNull('biggest_lead')->count())->toBe(0);
    expect(($this->applyTotals)()['outcome'])->toBe('qualified_retained')
        ->and(TeamStat::orderBy('id')->get()->toArray())->toBe($before)
        ->and(ProviderSourceFile::orderBy('id')->get()->toArray())->toBe($sources)
        ->and(ProviderImportManifest::get()->toArray())->toBe($imports);
    Http::assertNothingSent();
});

it('rolls back both rows and source linkage when the second team save fails', function () {
    TeamStat::saving(function (TeamStat $stat): void {
        if ((int) $stat->team_id === 373) {
            throw new RuntimeException('Synthetic second-team refusal.');
        }
    });
    try {
        expect(fn () => ($this->applyTotals)())->toThrow(RuntimeException::class, 'Synthetic second-team refusal');
        expect(TeamStat::count())->toBe(0)->and(ProviderSourceFile::count())->toBe(0)->and(ProviderImportManifest::count())->toBe(0);
    } finally {
        TeamStat::flushEventListeners();
    }
});

it('preserves optional prior observations and refuses conflicting observed core facts', function () {
    TeamStat::create(['game_id' => 7959, 'team_id' => 176, 'team_type' => 'home', 'points' => 61, 'bench_points' => 10]);
    ($this->applyTotals)();
    expect(TeamStat::where('team_id', 176)->first()->bench_points)->toBe(10);
    TeamStat::where('team_id', 176)->update(['turnovers' => 100]);
    $before = TeamStat::get()->toArray();
    expect(fn () => ($this->applyTotals)())->toThrow(RuntimeException::class, 'conflict')
        ->and(TeamStat::get()->toArray())->toBe($before);
});

it('refuses altered PDF bytes, context and printed field sets', function (string $change) {
    if ($change === 'pdf') {
        expect(fn () => $this->totals->inspect($this->game, $this->primary.'tampered'))->toThrow(RuntimeException::class, 'PDF bytes');
    } elseif ($change === 'context') {
        $this->game->update(['away_score' => 85]);
        expect(fn () => $this->totals->inspect($this->game->fresh(), $this->primary))->toThrow(RuntimeException::class, 'final differs');
    } else {
        config()->set('cbb_official_sources.team_totals.401928625.home.totals.turnovers', null);
        expect(fn () => $this->totals->inspect($this->game, $this->primary))->toThrow(RuntimeException::class, 'observed nonnegative integers');
    }
    expect(TeamStat::count())->toBe(0)->and(ProviderSourceFile::count())->toBe(0);
})->with(['pdf', 'context', 'missing_observation']);

it('qualifies an owned empty ESPN retry without claiming another import', function () {
    ($this->applyTotals)();
    $before = TeamStat::get()->toArray();
    $sync = app(SyncTeamStats::class);
    $empty = ['header' => ['id' => '401928625', 'season' => ['year' => 2027]], 'boxscore' => ['teams' => [['team' => ['id' => '2623'], 'statistics' => []], ['team' => ['id' => '2815'], 'statistics' => []]]]];
    expect($sync->execute($empty, $this->game))->toBe(0)
        ->and($sync->admission()['outcome'])->toBe('qualified_retained')
        ->and($sync->admission()['provider'])->toBe('school_official')
        ->and(TeamStat::get()->toArray())->toBe($before);
    $empty['header']['id'] = '999';
    expect($sync->execute($empty, $this->game))->toBe(0)->and($sync->admission()['outcome'])->toBe('refused');
});

it('does not use manifest status as authority and refuses proof tampering', function (string $change) {
    ($this->applyTotals)();
    if ($change === 'status_only') {
        ProviderImportManifest::query()->update(['status' => 'failed']);
        expect($this->totals->qualified($this->game)['outcome'])->toBe('qualified_retained');

        return;
    }
    if ($change === 'pdf') {
        $source = ProviderSourceFile::where('content_type', 'application/pdf')->first();
        Storage::disk('cbb-primary-test')->put($source->object_key, str_repeat('x', $source->size_bytes));
    } elseif ($change === 'document') {
        $source = ProviderSourceFile::where('dataset', CbbOfficialTeamTotals::DATASET)->first();
        Storage::disk('cbb-primary-test')->put($source->object_key, str_repeat('x', $source->size_bytes));
    } elseif ($change === 'link') {
        ProviderImportManifest::query()->update(['options' => json_encode(['forged' => true]), 'status' => 'completed']);
    } elseif ($change === 'registration') {
        ProviderSourceFile::where('content_type', 'application/pdf')->update(['object_key' => 'different.pdf']);
    } else {
        TeamStat::where('team_id', 176)->update(['offensive_rebounds' => 17]);
    }
    expect(fn () => $this->totals->qualified($this->game))->toThrow(RuntimeException::class);
})->with(['status_only', 'pdf', 'document', 'link', 'registration', 'core_pair']);

it('rolls back the pair when provenance linkage cannot be inserted', function () {
    ProviderImportManifest::creating(fn () => throw new RuntimeException('Synthetic linkage refusal.'));
    try {
        expect(fn () => ($this->applyTotals)())->toThrow(RuntimeException::class, 'Synthetic linkage refusal')
            ->and(TeamStat::count())->toBe(0)->and(ProviderSourceFile::count())->toBe(0)
            ->and($this->totals->qualified($this->game))->toBeNull();
    } finally {
        ProviderImportManifest::flushEventListeners();
    }
});

function cbbReviewedEspnCandidate(): array
{
    $mapping = ['field_goals_made' => 'fieldGoalsMade', 'field_goals_attempted' => 'fieldGoalsAttempted', 'three_point_made' => 'threePointFieldGoalsMade', 'three_point_attempted' => 'threePointFieldGoalsAttempted', 'free_throws_made' => 'freeThrowsMade', 'free_throws_attempted' => 'freeThrowsAttempted', 'rebounds' => 'totalRebounds', 'offensive_rebounds' => 'offensiveRebounds', 'defensive_rebounds' => 'defensiveRebounds', 'assists' => 'assists', 'turnovers' => 'turnovers', 'steals' => 'steals', 'blocks' => 'blocks', 'fouls' => 'fouls', 'points' => 'points'];
    $data = ['header' => ['id' => '401928625', 'season' => ['year' => 2027]], 'boxscore' => ['teams' => []]];
    foreach (['home', 'away'] as $side) {
        $spec = config('cbb_official_sources.team_totals.401928625.'.$side);
        $stats = [];
        foreach ($mapping as $field => $name) {
            $stats[] = ['name' => $name, 'displayValue' => (string) $spec['totals'][$field]];
        }
        $data['boxscore']['teams'][] = ['team' => ['id' => $spec['espn_id']], 'statistics' => $stats];
    }

    return $data;
}

it('preserves the ordinary valid ESPN path and refuses loss of an optional observed field', function () {
    $sync = app(SyncTeamStats::class);
    expect($sync->execute(cbbReviewedEspnCandidate(), $this->game))->toBe(2)
        ->and($sync->admission()['provider'])->toBe('espn')->and(ProviderSourceFile::count())->toBe(0);
    TeamStat::where('team_id', 176)->update(['bench_points' => 10]);
    $before = TeamStat::orderBy('id')->get()->toArray();
    expect(fn () => $sync->execute(cbbReviewedEspnCandidate(), $this->game))->toThrow(RuntimeException::class, 'observed fields would be lost')
        ->and(TeamStat::orderBy('id')->get()->toArray())->toBe($before);
});

it('refuses a conflicting ESPN observation without erasing the qualified pair', function () {
    ($this->applyTotals)();
    $data = cbbReviewedEspnCandidate();
    foreach ($data['boxscore']['teams'][0]['statistics'] as &$stat) {
        if ($stat['name'] === 'turnovers') {
            $stat['displayValue'] = '99';
        }
    }
    unset($stat);
    $before = TeamStat::orderBy('id')->get()->toArray();
    expect(fn () => app(SyncTeamStats::class)->execute($data, $this->game))->toThrow(RuntimeException::class, 'conflict')
        ->and(TeamStat::orderBy('id')->get()->toArray())->toBe($before);
});

it('never clears a detail refusal or period hold merely because primary team rows qualify', function (int $plays, int $players, string $message) {
    ($this->applyTotals)();
    $before = TeamStat::orderBy('id')->get()->toArray();
    $data = cbbReviewedEspnCandidate();
    foreach ($data['boxscore']['teams'] as &$team) {
        $team['statistics'] = [];
    }
    unset($team);
    $data['header']['competitions'] = [['neutralSite' => false, 'competitors' => [
        ['homeAway' => 'home', 'team' => ['id' => '2623'], 'score' => '61', 'linescores' => [['value' => 30], ['value' => 31]]],
        ['homeAway' => 'away', 'team' => ['id' => '2815'], 'score' => '84', 'linescores' => [['value' => 33], ['value' => 51]]],
    ], 'status' => ['type' => ['name' => 'STATUS_FINAL'], 'period' => 2, 'displayClock' => '0:00']]];
    $espn = Mockery::mock(EspnService::class);
    $espn->shouldReceive('getGame')->once()->with('401928625')->andReturn($data);
    $playSync = Mockery::mock(SyncPlays::class);
    $playSync->shouldReceive('execute')->once()->andReturn($plays);
    $playerSync = Mockery::mock(SyncPlayerStats::class);
    $playerSync->shouldReceive('execute')->once()->andReturn($players);
    $details = new SyncGameDetails($espn, $playerSync, app(SyncTeamStats::class), $playSync);
    expect(fn () => $details->execute('401928625'))->toThrow(RuntimeException::class, $message)
        ->and($this->game->fresh()->details_status)->toBe('failed')
        ->and(TeamStat::orderBy('id')->get()->toArray())->toBe($before)
        ->and($this->game->fresh()->away_linescores)->toBe([['value' => 33], ['value' => 51]]);
})->with([
    'plays refused' => [0, 1, 'detail stage refused'],
    'players refused' => [1, 0, 'detail stage refused'],
    'period held' => [1, 1, 'period allocation remains held'],
]);

it('keeps manual inspection read-only and requires explicit apply fingerprints', function () {
    $path = tempnam(sys_get_temp_dir(), 'cbb-primary-synthetic-');
    file_put_contents($path, $this->primary);
    try {
        $this->artisan('cbb:recover-official-team-totals', ['game' => 7959, '--primary-file' => $path])->assertSuccessful();
        expect(TeamStat::count())->toBe(0)->and(ProviderSourceFile::count())->toBe(0)
            ->and(Storage::disk('cbb-primary-test')->allFiles())->toBe([]);
        $this->artisan('cbb:recover-official-team-totals', ['game' => 7959, '--primary-file' => $path, '--apply' => true, '--fingerprint' => str_repeat('0', 64), '--review-reference' => 'unreviewed'])
            ->expectsOutputToContain('refused')->assertFailed();
        expect(TeamStat::count())->toBe(0)->and(ProviderImportManifest::count())->toBe(0)
            ->and(Storage::disk('cbb-primary-test')->allFiles())->toBe([]);
    } finally {
        unlink($path);
    }
});

it('retains the unresolved period conflict after a complete agreeing ESPN replacement', function () {
    ($this->applyTotals)();
    $sync = app(SyncTeamStats::class);
    expect($sync->execute(cbbReviewedEspnCandidate(), $this->game))->toBe(2)
        ->and($sync->admission()['outcome'])->toBe('applied')
        ->and($sync->admission()['period_conflict']['resolved'])->toBeFalse();
});

it('refuses malformed candidate admission before replacement and preserves optional observations', function (string $failure) {
    $sync = app(SyncTeamStats::class);
    $sync->execute(cbbReviewedEspnCandidate(), $this->game);
    TeamStat::where('team_id', 176)->update(['bench_points' => 10]);
    $before = TeamStat::orderBy('id')->get()->toArray();
    $data = cbbReviewedEspnCandidate();
    if ($failure === 'malformed') {
        $data['boxscore']['teams'][1]['statistics'][0]['displayValue'] = 'not-a-count';
    } elseif ($failure === 'duplicate') {
        $data['boxscore']['teams'][1]['team']['id'] = '2623';
    } elseif ($failure === 'unknown_team') {
        $data['boxscore']['teams'][1]['team']['id'] = '999999';
    } else {
        $data['boxscore']['teams'][1]['statistics'] = [];
    }
    expect(fn () => $sync->execute($data, $this->game))->toThrow(RuntimeException::class, 'malformed or partial candidate')
        ->and($sync->admission()['outcome'])->toBe('refused')
        ->and($sync->admission()['reason'])->toBe('malformed_or_partial_candidate')
        ->and(TeamStat::orderBy('id')->get()->toArray())->toBe($before);
})->with(['malformed', 'duplicate', 'unknown_team', 'empty_second_team']);

it('holds the reviewed period conflict on an agreeing ESPN pair before primary registration', function () {
    expect(ProviderSourceFile::count())->toBe(0);
    $plays = 1;
    $players = 1;
    $data = cbbReviewedEspnCandidate();
    $data['header']['competitions'] = [['neutralSite' => false, 'competitors' => [
        ['homeAway' => 'home', 'team' => ['id' => '2623'], 'score' => '61', 'linescores' => [['value' => 30], ['value' => 31]]],
        ['homeAway' => 'away', 'team' => ['id' => '2815'], 'score' => '84', 'linescores' => [['value' => 33], ['value' => 51]]],
    ], 'status' => ['type' => ['name' => 'STATUS_FINAL'], 'period' => 2, 'displayClock' => '0:00']]];
    $espn = Mockery::mock(EspnService::class);
    $espn->shouldReceive('getGame')->once()->with('401928625')->andReturn($data);
    $playSync = Mockery::mock(SyncPlays::class);
    $playSync->shouldReceive('execute')->once()->andReturn($plays);
    $playerSync = Mockery::mock(SyncPlayerStats::class);
    $playerSync->shouldReceive('execute')->once()->andReturn($players);
    $details = new SyncGameDetails($espn, $playerSync, app(SyncTeamStats::class), $playSync);
    expect(fn () => $details->execute('401928625'))->toThrow(RuntimeException::class, 'period allocation remains held')
        ->and($this->game->fresh()->details_status)->toBe('failed')
        ->and(TeamStat::count())->toBe(2)
        ->and(ProviderSourceFile::count())->toBe(0)
        ->and($this->game->fresh()->away_linescores)->toBe([['value' => 33], ['value' => 51]]);
});

it('refuses live observed-field loss with a zero import and unchanged stored observations', function () {
    $game = Game::factory()->create([
        'espn_event_id' => '409999002', 'home_team_id' => 176, 'away_team_id' => 373,
        'status' => 'STATUS_IN_PROGRESS',
    ]);
    TeamStat::create(['game_id' => $game->id, 'team_id' => 176, 'team_type' => 'home', 'points' => 61, 'bench_points' => 10]);
    $before = TeamStat::where('game_id', $game->id)->get()->toArray();
    $payload = cbbReviewedEspnCandidate();
    $payload['header']['id'] = $game->espn_event_id;
    $sync = app(SyncTeamStats::class);

    expect($sync->execute($payload, $game))->toBe(0)
        ->and($sync->admission()['outcome'])->toBe('refused')
        ->and($sync->admission()['reason'])->toBe('observed_fields_missing')
        ->and(TeamStat::where('game_id', $game->id)->get()->toArray())->toBe($before);
});

it('applies and retains qualification idempotently with display-only retained production periods', function () {
    $home = [['displayValue' => '30'], ['displayValue' => '31']];
    $away = [['displayValue' => '33'], ['displayValue' => '51']];
    $this->game->update(['home_linescores' => $home, 'away_linescores' => $away]);
    $this->game->refresh();
    $gameBefore = $this->game->getRawOriginal();
    $inspection = $this->totals->inspect($this->game, $this->primary);
    expect($inspection['document']['context']['home_linescores'])->toBe($home)
        ->and($inspection['document']['context']['away_linescores'])->toBe($away);
    expect(($this->applyTotals)()['outcome'])->toBe('applied');
    $proof = $this->totals->qualified($this->game->fresh());
    expect($proof['outcome'])->toBe('qualified_retained')->and($proof['period_conflict']['resolved'])->toBeFalse();
    $registration = ProviderSourceFile::where('dataset', CbbOfficialTeamTotals::DATASET)->sole();
    $archived = Storage::disk('cbb-primary-test')->get($registration->object_key);
    $document = json_decode($archived, true, flags: JSON_THROW_ON_ERROR);
    expect($document['context']['home_linescores'])->toBe($home)
        ->and($document['context']['away_linescores'])->toBe($away);
    $rows = TeamStat::orderBy('id')->get()->toArray();
    $sources = ProviderSourceFile::orderBy('id')->get()->toArray();
    $imports = ProviderImportManifest::orderBy('id')->get()->toArray();
    expect(($this->applyTotals)()['outcome'])->toBe('qualified_retained')
        ->and(TeamStat::orderBy('id')->get()->toArray())->toBe($rows)
        ->and(ProviderSourceFile::orderBy('id')->get()->toArray())->toBe($sources)
        ->and(ProviderImportManifest::orderBy('id')->get()->toArray())->toBe($imports)
        ->and(Storage::disk('cbb-primary-test')->get($registration->object_key))->toBe($archived)
        ->and($this->game->fresh()->getRawOriginal())->toBe($gameBefore);
    Http::assertNothingSent();
});

it('accepts agreeing integer-equivalent period carriers without normalizing raw context', function (array $home) {
    $this->game->update(['home_linescores' => $home]);
    $document = $this->totals->inspect($this->game->fresh(), $this->primary)['document'];
    expect($document['context']['home_linescores'])->toBe($home);
})->with([
    'scalar integers' => [[30, 31]],
    'scalar digit strings' => [['30', '31']],
    'both agree across integer and string' => [[['value' => 30, 'displayValue' => '30'], ['value' => '31', 'displayValue' => 31]]],
    'leading zeros remain raw' => [[['value' => '030', 'displayValue' => '00030'], ['value' => 31, 'displayValue' => '031']]],
]);

it('refuses malformed or conflicting period carriers before qualification writes', function (mixed $period) {
    // Preserve explicit JSON floats so the fixture does not normalize malformed source types.
    $this->game->getConnection()->table('cbb_games')->where('id', $this->game->id)->update([
        'home_linescores' => json_encode([$period, ['displayValue' => '31']], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
    ]);
    $this->game->refresh();
    $before = $this->game->getRawOriginal();
    expect(fn () => ($this->applyTotals)())->toThrow(RuntimeException::class, 'Retained period observation')
        ->and(TeamStat::count())->toBe(0)
        ->and(ProviderSourceFile::count())->toBe(0)
        ->and(ProviderImportManifest::count())->toBe(0)
        ->and(Storage::disk('cbb-primary-test')->allFiles())->toBe([])
        ->and($this->game->fresh()->getRawOriginal())->toBe($before);
    Http::assertNothingSent();
})->with([
    'conflicting carriers' => [['value' => 30, 'displayValue' => '31']],
    'null value never falls back' => [['value' => null, 'displayValue' => '30']],
    'malformed value never falls back' => [['value' => '30 points', 'displayValue' => '30']],
    'float value never falls back' => [['value' => 30.0, 'displayValue' => '30']],
    'malformed display with valid value' => [['value' => 30, 'displayValue' => '30 points']],
    'null display with valid value' => [['value' => 30, 'displayValue' => null]],
    'float display only' => [['displayValue' => 30.0]],
    'boolean display only' => [['displayValue' => true]],
    'prose display only' => [['displayValue' => '30 points']],
    'negative scalar' => [-30],
    'float scalar' => [30.0],
    'overflow integer string' => [(string) PHP_INT_MAX.'0'],
    'unknown array carrier' => [['score' => 30]],
]);
