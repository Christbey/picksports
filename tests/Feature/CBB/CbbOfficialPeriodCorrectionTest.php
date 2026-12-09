<?php

use App\Actions\ESPN\CBB\SyncGameDetails;
use App\Actions\ESPN\CBB\SyncGamesFromScoreboard;
use App\Actions\ESPN\CBB\SyncPlayerStats;
use App\Actions\ESPN\CBB\SyncPlays;
use App\Actions\ESPN\CBB\SyncTeamStats;
use App\Actions\ESPN\Concerns\UpdatesGameFromSummary;
use App\Models\CBB\Game;
use App\Models\CBB\Player;
use App\Models\CBB\PlayerStat;
use App\Models\CBB\TeamStat;
use App\Models\ProviderImportManifest;
use App\Models\ProviderSourceFile;
use App\Services\CBB\Data\CbbOfficialPeriodCorrection;
use App\Services\CBB\Data\CbbOfficialTeamTotals;
use App\Services\ESPN\CBB\EspnService;
use App\Services\Predictions\CanonicalPayloadHasher;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../../Fixtures/cbb-period-fixture.php';

beforeEach(function () {
    cbbPeriodSeedFixture($this);
});

it('inspects without writes and atomically applies a separate displayValue correction with v2 proof', function () {
    $before = $this->game->fresh()->getRawOriginal();
    $v1 = $this->totals->qualifiedV1($this->game);
    $sources = ProviderSourceFile::count();
    $objects = Storage::disk('cbb-period-test')->allFiles();
    $plan = $this->correction->inspect($this->game, $this->html);
    expect($plan['outcome'])->toBe('inspect_only')->and($plan['plan']['original_observation']['html_season_observed'])->toBeNull()
        ->and(ProviderSourceFile::count())->toBe($sources)->and(Storage::disk('cbb-period-test')->allFiles())->toBe($objects);
    $result = ($this->applyPeriod)();
    $after = $this->game->fresh()->getRawOriginal();
    expect($result['outcome'])->toBe('applied')->and($result['generation'])->toBe(2)
        ->and($this->game->fresh()->away_linescores)->toBe([['displayValue' => '35'], ['displayValue' => '49']])
        ->and(array_diff_key($after, ['away_linescores' => true]))->toBe(array_diff_key($before, ['away_linescores' => true]))
        ->and($this->totals->qualified($this->game->fresh())['generation'])->toBe(2)
        ->and($this->totals->periodConflict($this->game->fresh())['resolved'])->toBeTrue()
        ->and(config('cbb_official_sources.team_totals.401928625.period_conflict.resolved'))->toBeFalse();
    expect(fn () => $this->totals->qualifiedV1($this->game->fresh()))->toThrow(RuntimeException::class, 'Retained period context changed');
    expect(ProviderSourceFile::where('sha256', $v1['qualification_sha256'])->count())->toBe(1);
    Http::assertNothingSent();
});

it('acknowledges an exact repeat without SQL mutation or new archive objects', function () {
    ($this->applyPeriod)();
    $objects = Storage::disk('cbb-period-test')->allFiles();
    DB::enableQueryLog();
    DB::flushQueryLog();
    $result = ($this->applyPeriod)();
    $writes = collect(DB::getQueryLog())->filter(fn ($q) => preg_match('/\A\s*(insert|update|delete|replace|alter)\b/i', $q['query']))->count();
    DB::disableQueryLog();
    expect($result['outcome'])->toBe('acknowledged_repeat')->and($result['rows_written'])->toBe(0)
        ->and($writes)->toBe(0)->and(Storage::disk('cbb-period-test')->allFiles())->toBe($objects);
});

it('refuses actual HTML identity changes even when a new fixture body hash is pinned', function (array $change) {
    $body = cbbPeriodSyntheticHtml($change);
    config()->set('cbb_period_corrections.401928625.original_observation.sha256', hash('sha256', $body));
    config()->set('cbb_period_corrections.401928625.original_observation.bytes', strlen($body));
    expect(fn () => $this->correction->inspect($this->game, $body))->toThrow(RuntimeException::class);
    expect($this->game->fresh()->away_linescores)->toBe([['displayValue' => '33'], ['displayValue' => '51']]);
})->with([
    'wrong event' => [['gid' => '999']],
    'wrong UID' => [['uid' => 's:40~l:41~e:999']],
    'wrong date' => [['dt' => '2026-12-02T01:00Z']],
    'wrong final' => [['tms' => [['score' => '85']]]],
    'wrong team' => [['tms' => [['id' => '999']]]],
    'wrong allocation' => [['tms' => [['linescores' => [['displayValue' => '34'], ['displayValue' => '50']]]]]],
]);

it('never turns a config flag or orphan corrected projection into applied authority', function () {
    config()->set('cbb_official_sources.team_totals.401928625.period_conflict.resolved', true);
    expect($this->totals->periodConflict($this->game)['resolved'])->toBeFalse();
    $this->game->update(['away_linescores' => [['displayValue' => '35'], ['displayValue' => '49']]]);
    expect(fn () => $this->correction->inspect($this->game->fresh(), $this->html))->toThrow(RuntimeException::class, 'Unacknowledged');
});

it('rolls back the period row and both application linkages if the second manifest fails', function () {
    ProviderImportManifest::creating(function (ProviderImportManifest $manifest): void {
        if ($manifest->dataset === CbbOfficialPeriodCorrection::CURRENT) {
            throw new RuntimeException('Synthetic v2 linkage refusal.');
        }
    });
    try {
        expect(fn () => ($this->applyPeriod)())->toThrow(RuntimeException::class, 'Synthetic v2 linkage refusal')
            ->and($this->game->fresh()->away_linescores)->toBe([['displayValue' => '33'], ['displayValue' => '51']])
            ->and(ProviderSourceFile::whereIn('dataset', [CbbOfficialPeriodCorrection::DATASET, CbbOfficialPeriodCorrection::CURRENT])->count())->toBe(0);
    } finally {
        ProviderImportManifest::flushEventListeners();
    }
});

function cbbPeriodIncoming(array $away = [33, 51], array $home = [30, 31]): array
{
    return ['header' => ['id' => '401928625', 'season' => ['year' => 2027], 'competitions' => [[
        'id' => '401928625', 'date' => '2026-12-01T01:00Z', 'neutralSite' => false,
        'competitors' => [
            ['homeAway' => 'home', 'team' => ['id' => '2623'], 'score' => '61', 'linescores' => array_map(fn ($v) => ['displayValue' => (string) $v], $home)],
            ['homeAway' => 'away', 'team' => ['id' => '2815'], 'score' => '84', 'linescores' => array_map(fn ($v) => ['displayValue' => (string) $v], $away)],
        ], 'status' => ['type' => ['name' => 'STATUS_FINAL'], 'period' => 2, 'displayClock' => '0:00'],
    ]]], 'gameInfo' => ['venue' => ['fullName' => 'Great Southern Bank Arena', 'address' => ['city' => 'Springfield', 'state' => 'MO']], 'attendance' => 2267], 'boxscore' => ['teams' => [['team' => ['id' => '2623'], 'statistics' => []], ['team' => ['id' => '2815'], 'statistics' => []]]]];
}

function cbbPeriodDetailAction(array $data, int $plays = 1, int $players = 1): SyncGameDetails
{
    $espn = Mockery::mock(EspnService::class);
    $espn->shouldReceive('getGame')->once()->with('401928625')->andReturn($data);
    $playSync = Mockery::mock(SyncPlays::class);
    $playSync->shouldReceive('execute')->atMost()->once()->andReturn($plays);
    $playerSync = Mockery::mock(SyncPlayerStats::class);
    $playerSync->shouldReceive('execute')->atMost()->once()->andReturn($players);

    return new SyncGameDetails($espn, $playerSync, app(SyncTeamStats::class), $playSync);
}

it('retains the admitted projection on real original-feed retries and honest convergence without modifying raw input', function (array $away, string $disposition) {
    ($this->applyPeriod)();
    $player = Player::factory()->create(['team_id' => 176, 'espn_id' => 'synthetic-period-player', 'first_name' => 'Synthetic', 'last_name' => 'Player', 'full_name' => 'Synthetic Player']);
    PlayerStat::factory()->create(['game_id' => 7959, 'team_id' => 176, 'player_id' => $player->id]);
    $data = cbbPeriodIncoming($away);
    $hash = app(CanonicalPayloadHasher::class)->hash($data);
    $result = cbbPeriodDetailAction($data)->execute('401928625');
    expect($result['team_totals_admission']['generation'])->toBe(2)
        ->and($this->game->fresh()->away_linescores)->toBe([['displayValue' => '35'], ['displayValue' => '49']])
        ->and(app(CanonicalPayloadHasher::class)->hash($data))->toBe($hash)
        ->and(ProviderImportManifest::where('dataset', CbbOfficialPeriodCorrection::INCOMING)->sole()->options['disposition'])->toBe($disposition);
    $source = ProviderSourceFile::where('dataset', CbbOfficialPeriodCorrection::INCOMING)->sole();
    $observed = json_decode(Storage::disk('cbb-period-test')->get($source->object_key), true, flags: JSON_THROW_ON_ERROR);
    expect($observed['header'])->toBe(app(CanonicalPayloadHasher::class)->encode($data['header']) !== '' ? json_decode(app(CanonicalPayloadHasher::class)->encode($data['header']), true) : null)
        ->and($observed['semantics'])->toBe('canonical_actual_decoded_header_not_raw_wire');
})->with([
    'retained original' => [[33, 51], 'acknowledged_original_conflict_retained'],
    'provider convergence' => [[35, 49], 'observed_convergence_retained'],
]);

it('refuses a third allocation or missing period before any summary period overwrite', function (array $away) {
    ($this->applyPeriod)();
    $before = $this->game->fresh()->away_linescores;
    expect(fn () => cbbPeriodDetailAction(cbbPeriodIncoming($away))->execute('401928625'))->toThrow(RuntimeException::class)
        ->and($this->game->fresh()->away_linescores)->toBe($before)
        ->and($this->game->fresh()->details_status)->toBe('failed')
        ->and(ProviderSourceFile::where('dataset', CbbOfficialPeriodCorrection::INCOMING)->count())->toBe(0);
})->with(['third allocation' => [[34, 50]], 'missing period' => [[84]], 'extra period' => [[33, 50, 1]]]);

it('keeps current stage admission holds after the period-only correction', function (int $plays, int $players) {
    ($this->applyPeriod)();
    expect(fn () => cbbPeriodDetailAction(cbbPeriodIncoming(), $plays, $players)->execute('401928625'))->toThrow(RuntimeException::class, 'detail stage refused')
        ->and($this->game->fresh()->details_status)->toBe('failed')
        ->and($this->game->fresh()->away_linescores)->toBe([['displayValue' => '35'], ['displayValue' => '49']]);
})->with(['plays unavailable' => [0, 1], 'players refused' => [1, 0]]);

it('refuses altered predecessor, declaration, current proof, linkage, PDF or core rows', function (string $tamper) {
    ($this->applyPeriod)();
    if ($tamper === 'core') {
        TeamStat::where('team_id', 176)->update(['turnovers' => 100]);
    } elseif ($tamper === 'link') {
        ProviderImportManifest::where('dataset', CbbOfficialPeriodCorrection::CURRENT)->update(['options' => json_encode(['forged' => true]), 'status' => 'completed']);
    } else {
        $dataset = match ($tamper) {
            'predecessor' => CbbOfficialTeamTotals::DATASET,
            'declaration' => CbbOfficialPeriodCorrection::DATASET,
            'current' => CbbOfficialPeriodCorrection::CURRENT,
            default => 'cbb_official_team_totals_pdf',
        };
        $source = ProviderSourceFile::where('dataset', $dataset)->sole();
        Storage::disk('cbb-period-test')->put($source->object_key, str_repeat('x', $source->size_bytes));
    }
    expect(fn () => $this->correction->current($this->game->fresh()))->toThrow(RuntimeException::class);
})->with(['predecessor', 'declaration', 'current', 'link', 'pdf', 'core']);

it('refuses stale preimages and rolls back component drift caused by application callbacks', function () {
    $plan = $this->correction->inspect($this->game, $this->html);
    $this->game->update(['details_status' => 'pending']);
    expect(fn () => $this->correction->apply($this->game->fresh(), $this->html, $plan['fingerprint'], config('cbb_period_corrections.401928625.review_reference')))->toThrow(RuntimeException::class, 'plan/reference');
    ProviderImportManifest::created(function (ProviderImportManifest $manifest): void {
        if ($manifest->dataset === CbbOfficialPeriodCorrection::CURRENT) {
            Game::where('id', 7959)->update(['away_score' => 99]);
        }
    });
    try {
        expect(fn () => ($this->applyPeriod)())->toThrow(RuntimeException::class)
            ->and($this->game->fresh()->away_score)->toBe(84)
            ->and($this->game->fresh()->away_linescores)->toBe([['displayValue' => '33'], ['displayValue' => '51']])
            ->and(ProviderSourceFile::where('dataset', CbbOfficialPeriodCorrection::DATASET)->count())->toBe(0);
    } finally {
        ProviderImportManifest::flushEventListeners();
    }
});

it('refuses the residual scoreboard-summary writer before DML when a decision is active', function () {
    ($this->applyPeriod)();
    $before = $this->game->fresh()->getRawOriginal();
    $class = new ReflectionClass(SyncGamesFromScoreboard::class);
    $action = $class->newInstanceWithoutConstructor();
    $method = $class->getMethod('updateGameFromSummary');
    expect(fn () => $method->invoke($action, cbbPeriodIncoming(), $this->game->fresh()))->toThrow(RuntimeException::class)
        ->and($this->game->fresh()->getRawOriginal())->toBe($before);
});

it('keeps the shared preparation and attribute filters inert for other sports', function (string $sport) {
    $class = new ReflectionClass('App\\Actions\\ESPN\\'.$sport.'\\SyncGameDetails');
    $action = $class->newInstanceWithoutConstructor();
    $modelClass = 'App\\Models\\'.$sport.'\\Game';
    $game = new $modelClass;
    $raw = ['header' => ['unrelated' => true]];
    $updates = ['home_score' => 11, 'away_linescores' => [['displayValue' => '7']]];
    expect($class->getMethod('prepareGameUpdate')->invoke($action, $raw, $game))->toBeNull();
    $filter = new class
    {
        use UpdatesGameFromSummary;

        public function passthrough(array $updates, array $raw, Model $game): array
        {
            return $this->filterSummaryAttributes($updates, $raw, $game);
        }
    };
    expect($filter->passthrough($updates, $raw, $game))->toBe($updates);
})->with(['NBA', 'NFL', 'CFB', 'MLB', 'WNBA']);

it('keeps unconfigured CBB preparation and filtering inert without source or SQL writes', function () {
    $game = Game::factory()->create(['espn_event_id' => 'synthetic-unconfigured']);
    $data = ['arbitrary' => 'unchanged'];
    $updates = ['away_linescores' => [1, 2]];
    $before = ProviderSourceFile::count();
    expect($this->correction->prepareSummary($game, $data))->toBeNull()
        ->and($this->correction->filterSummary($game, $data, $updates, null))->toBe($updates)
        ->and(ProviderSourceFile::count())->toBe($before);
});

it('rechecks an unregistered projection under the summary boundary after preparation', function () {
    $data = cbbPeriodIncoming();
    $prepared = $this->correction->prepareSummary($this->game, $data);
    $this->game->update(['away_linescores' => [['displayValue' => '35'], ['displayValue' => '49']]]);
    expect(fn () => $this->correction->filterSummary($this->game->fresh(), $data, ['away_linescores' => [33, 51]], $prepared))->toThrow(RuntimeException::class)
        ->and($this->game->fresh()->away_linescores)->toBe([['displayValue' => '35'], ['displayValue' => '49']]);
});

it('keeps default CLI inspection read-only and refuses apply without exact review acknowledgement', function () {
    $path = tempnam(sys_get_temp_dir(), 'cbb-period-fixture-');
    file_put_contents($path, $this->html);
    chmod($path, 0600);
    $objects = Storage::disk('cbb-period-test')->allFiles();
    $count = ProviderSourceFile::count();
    try {
        $this->artisan('cbb:correct-official-periods', ['game' => 7959, '--espn-observation-file' => $path])->assertSuccessful();
        $this->artisan('cbb:correct-official-periods', ['game' => 7959, '--espn-observation-file' => $path, '--apply' => true])->assertFailed();
        expect(ProviderSourceFile::count())->toBe($count)
            ->and(Storage::disk('cbb-period-test')->allFiles())->toBe($objects)
            ->and($this->game->fresh()->away_linescores)->toBe([['displayValue' => '33'], ['displayValue' => '51']]);
    } finally {
        unlink($path);
    }
});

it('reuses identical semantic observations across time while retaining genuinely changed decoded facts separately', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-07T06:00:00Z'));
    ($this->applyPeriod)();
    $player = Player::factory()->create(['team_id' => 176, 'espn_id' => 'synthetic-period-repeat', 'first_name' => 'Synthetic', 'last_name' => 'Player', 'full_name' => 'Synthetic Player']);
    PlayerStat::factory()->create(['game_id' => 7959, 'team_id' => 176, 'player_id' => $player->id]);
    $data = cbbPeriodIncoming();
    cbbPeriodDetailAction($data)->execute('401928625');
    $sources = ProviderSourceFile::orderBy('id')->get()->map(fn ($row) => $row->getRawOriginal())->all();
    $links = ProviderImportManifest::orderBy('id')->get()->map(fn ($row) => $row->getRawOriginal())->all();
    $objects = Storage::disk('cbb-period-test')->allFiles();
    $attempted = $this->game->fresh()->details_attempted_at;
    $this->travel(30)->minutes();
    cbbPeriodDetailAction($data)->execute('401928625');
    expect(ProviderSourceFile::orderBy('id')->get()->map(fn ($row) => $row->getRawOriginal())->all())->toBe($sources)
        ->and(ProviderImportManifest::orderBy('id')->get()->map(fn ($row) => $row->getRawOriginal())->all())->toBe($links)
        ->and(Storage::disk('cbb-period-test')->allFiles())->toBe($objects)
        ->and($this->game->fresh()->details_attempted_at->greaterThan($attempted))->toBeTrue()
        ->and($this->game->fresh()->away_linescores)->toBe([['displayValue' => '35'], ['displayValue' => '49']]);
    $source = ProviderSourceFile::where('dataset', CbbOfficialPeriodCorrection::INCOMING)->sole();
    $body = json_decode(Storage::disk('cbb-period-test')->get($source->object_key), true, flags: JSON_THROW_ON_ERROR);
    expect(array_key_exists('received_at_utc', $body))->toBeFalse();
    $data['header']['competitions'][0]['status']['displayClock'] = '00:00';
    cbbPeriodDetailAction($data)->execute('401928625');
    expect(ProviderSourceFile::where('dataset', CbbOfficialPeriodCorrection::INCOMING)->count())->toBe(2)
        ->and(ProviderImportManifest::where('dataset', CbbOfficialPeriodCorrection::INCOMING)->count())->toBe(2)
        ->and(count(Storage::disk('cbb-period-test')->allFiles()))->toBe(count($objects) + 1)
        ->and(ProviderSourceFile::findOrFail($source->id)->getRawOriginal())->toBe($source->getRawOriginal());
    $this->travelBack();
});

it('inspects the actual NULL preimage without writes and atomically admits derived period with the half correction', function () {
    $this->game->update(['period' => null]);
    $before = $this->game->fresh()->getRawOriginal();
    $objects = Storage::disk('cbb-period-test')->allFiles();
    $sources = ProviderSourceFile::count();
    DB::enableQueryLog();
    DB::flushQueryLog();
    $prepared = $this->correction->inspect($this->game->fresh(), $this->html);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    $change = $prepared['plan']['period_change'];
    expect($change['before'])->toBeNull()->and($change['after'])->toBe(2)->and($change['operation'])->toBe('admit_derived_final_period')
        ->and($change['authority']['basis'])->toBe('derived_from_reviewed_full_final_period_structure')
        ->and($change['authority']['primary_source_file_id'])->toBeInt()
        ->and($change['authority']['reviewed_printed_structure']['headers'])->toBe([1, 2, 'Total'])
        ->and($this->game->fresh()->period)->toBeNull()->and(ProviderSourceFile::count())->toBe($sources)
        ->and(Storage::disk('cbb-period-test')->allFiles())->toBe($objects)
        ->and(collect($queries)->contains(fn ($q) => preg_match('/\A\s*(insert|update|delete|replace|alter|create|drop|truncate)\b/i', $q['query'])))->toBeFalse();
    $result = $this->correction->apply($this->game->fresh(), $this->html, $prepared['fingerprint'], config('cbb_period_corrections.401928625.review_reference'));
    $after = $this->game->fresh()->getRawOriginal();
    expect($result['outcome'])->toBe('applied')->and($this->game->fresh()->period)->toBe(2)
        ->and($this->game->fresh()->away_linescores)->toBe([['displayValue' => '35'], ['displayValue' => '49']])
        ->and(array_diff_key($after, ['period' => true, 'away_linescores' => true]))->toBe(array_diff_key($before, ['period' => true, 'away_linescores' => true]));
    $again = $this->correction->inspect($this->game->fresh(), $this->html);
    expect($again['outcome'])->toBe('already_applied')->and($again['fingerprint'])->toBe($prepared['fingerprint'])
        ->and($again['plan']['period_change']['before'])->toBeNull()->and(($this->applyPeriod)()['rows_written'])->toBe(0);
});

it('refuses conflicting nonNULL terminal periods without staging evidence or changing halves', function (int $period) {
    $this->game->update(['period' => $period]);
    $objects = Storage::disk('cbb-period-test')->allFiles();
    expect(fn () => $this->correction->inspect($this->game->fresh(), $this->html))->toThrow(RuntimeException::class, 'no-overtime/venue')
        ->and($this->game->fresh()->period)->toBe($period)->and(Storage::disk('cbb-period-test')->allFiles())->toBe($objects);
})->with([0, 1, 3]);

it('rolls back both admitted fields and all new SQL history on a failed current linkage', function () {
    $this->game->update(['period' => null]);
    $before = $this->game->fresh()->getRawOriginal();
    $sourceCount = ProviderSourceFile::count();
    $linkCount = ProviderImportManifest::count();
    $original = ProviderImportManifest::getEventDispatcher();
    $dispatcher = clone $original;
    $dispatcher->listen('eloquent.created: '.ProviderImportManifest::class, function ($manifest) {
        if ($manifest->dataset === CbbOfficialPeriodCorrection::CURRENT) {
            throw new RuntimeException('Synthetic atomic derived-period linkage failure.');
        }
    });
    ProviderImportManifest::setEventDispatcher($dispatcher);
    try {
        expect(fn () => ($this->applyPeriod)())->toThrow(RuntimeException::class, 'atomic derived-period')
            ->and($this->game->fresh()->getRawOriginal())->toBe($before)
            ->and(ProviderSourceFile::count())->toBe($sourceCount)->and(ProviderImportManifest::count())->toBe($linkCount);
    } finally {
        ProviderImportManifest::setEventDispatcher($original);
    }
});

it('refuses unreviewed extra period structure or direct-provider authority labels', function (string $tamper) {
    $this->game->update(['period' => null]);
    if ($tamper === 'extra') {
        config(['cbb_period_corrections.401928625.final_period_authority.reviewed_printed_structure.extra_period_columns' => [3]]);
    } else {
        config(['cbb_period_corrections.401928625.final_period_authority.basis' => 'provider_observed_status.period']);
    }
    expect(fn () => $this->correction->inspect($this->game->fresh(), $this->html))->toThrow(RuntimeException::class)
        ->and($this->game->fresh()->period)->toBeNull();
})->with(['extra', 'label']);

it('fails closed on legacy period registrations instead of silently reattaching an old declaration', function () {
    ProviderSourceFile::factory()->create(['provider' => 'school_official', 'dataset' => 'cbb_period_correction_v1', 'metadata' => ['game_id' => 7959]]);
    expect(fn () => $this->correction->inspect($this->game->fresh(), $this->html))->toThrow(RuntimeException::class, 'Exactly one acknowledged');
});

it('retains an admitted derived period through an actual missing provider period without relabeling the source', function (bool $explicitNull) {
    $this->game->update(['period' => null]);
    ($this->applyPeriod)();
    $player = Player::factory()->create(['team_id' => 176, 'espn_id' => 'synthetic-period-player', 'first_name' => 'Synthetic', 'last_name' => 'Player', 'full_name' => 'Synthetic Player']);
    PlayerStat::factory()->create(['game_id' => 7959, 'team_id' => 176, 'player_id' => $player->id]);
    $data = cbbPeriodIncoming();
    if ($explicitNull) {
        $data['header']['competitions'][0]['status']['period'] = null;
    } else {
        unset($data['header']['competitions'][0]['status']['period']);
    }
    $before = $data;
    cbbPeriodDetailAction($data)->execute('401928625');
    expect($data)->toBe($before)
        ->and($this->game->fresh()->period)->toBe(2)
        ->and($this->game->fresh()->away_linescores)->toBe([['displayValue' => '35'], ['displayValue' => '49']])
        ->and($this->game->fresh()->details_status)->toBe('complete');
    $source = ProviderSourceFile::where('dataset', CbbOfficialPeriodCorrection::INCOMING)->sole();
    $observed = json_decode(Storage::disk('cbb-period-test')->get($source->object_key), true, flags: JSON_THROW_ON_ERROR);
    expect(array_key_exists('period', $observed['header']['competitions'][0]['status']))->toBe($explicitNull)
        ->and(data_get($observed, 'header.competitions.0.status.period'))->toBeNull();
    $options = ProviderImportManifest::where('dataset', CbbOfficialPeriodCorrection::INCOMING)->sole()->options;
    expect($options['source_terminal_period'])->toBeNull()->and($options['retained_terminal_period'])->toBe(2)
        ->and($this->correction->current($this->game->fresh())['generation'])->toBe(2);
})->with([false, true]);

it('refuses a contradictory explicit terminal period without undoing its admitted correction', function () {
    $this->game->update(['period' => null]);
    ($this->applyPeriod)();
    $data = cbbPeriodIncoming();
    $data['header']['competitions'][0]['status']['period'] = 3;
    expect(fn () => cbbPeriodDetailAction($data)->execute('401928625'))->toThrow(RuntimeException::class)
        ->and($this->game->fresh()->period)->toBe(2)
        ->and($this->game->fresh()->away_linescores)->toBe([['displayValue' => '35'], ['displayValue' => '49']]);
    expect($this->correction->current($this->game->fresh())['generation'])->toBe(2);
});

it('refuses a late model callback reverting terminal period after current proof reads', function () {
    $this->game->update(['period' => null]);
    ($this->applyPeriod)();
    $armed = true;
    $original = ProviderImportManifest::getEventDispatcher();
    $dispatcher = clone $original;
    $dispatcher->listen('eloquent.retrieved: '.ProviderImportManifest::class, function ($manifest) use (&$armed) {
        if ($armed && $manifest->dataset === CbbOfficialPeriodCorrection::CURRENT) {
            $armed = false;
            DB::table('cbb_games')->where('id', 7959)->update(['period' => null]);
        }
    });
    ProviderImportManifest::setEventDispatcher($dispatcher);
    try {
        expect(fn () => $this->correction->current($this->game->fresh()))->toThrow(RuntimeException::class, 'current read context drift')
            ->and($armed)->toBeFalse();
    } finally {
        ProviderImportManifest::setEventDispatcher($original);
    }
});
