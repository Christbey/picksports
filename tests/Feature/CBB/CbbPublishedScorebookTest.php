<?php

use App\Actions\CBB\CalculateGamePlayEpa;
use App\Actions\ESPN\CBB\SyncGameDetails;
use App\Actions\ESPN\CBB\SyncPlayerStats;
use App\Actions\ESPN\CBB\SyncPlays;
use App\Actions\ESPN\CBB\SyncTeamStats;
use App\Models\CBB\Game;
use App\Models\CBB\Play;
use App\Models\CBB\Player;
use App\Models\CBB\PlayerStat;
use App\Models\ProviderImportManifest;
use App\Models\ProviderSourceFile;
use App\Services\CBB\Data\CbbOfficialPeriodCorrection;
use App\Services\CBB\Data\CbbPublishedScorebook;
use App\Services\ESPN\CBB\EspnService;
use App\Services\NBA\TrueEpaCalculator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../../Fixtures/cbb-period-fixture.php';
require_once __DIR__.'/../../Fixtures/cbb-scorebook-fixture.php';

beforeEach(function () {
    cbbPeriodSeedFixture($this);
    ($this->applyPeriod)();
    $this->school = cbbScorebookSyntheticHtml();
    config()->set('cbb_scorebooks.401928625.sha256', hash('sha256', $this->school));
    config()->set('cbb_scorebooks.401928625.bytes', strlen($this->school));
    $this->scorebook = app(CbbPublishedScorebook::class);
    $this->applyScorebook = function (): array {
        $plan = $this->scorebook->inspect($this->game->fresh(), $this->school, $this->pdf);

        return $this->scorebook->apply($this->game->fresh(), $this->school, $this->pdf, $plan['fingerprint'], 'cbb7959-published-scorebook-20261207');
    };
});

it('qualifies all published rows while preserving actual missing fields and unrelated state', function () {
    $before = $this->game->fresh()->getRawOriginal();
    $sourceCount = ProviderSourceFile::count();
    $plan = $this->scorebook->inspect($this->game->fresh(), $this->school, $this->pdf);
    expect(Play::count())->toBe(0)->and(ProviderSourceFile::count())->toBe($sourceCount)
        ->and($plan['document']['parsed']['missing_clocks'])->toBe(116);
    $result = ($this->applyScorebook)();
    expect($result['outcome'])->toBe('applied')->and($result['rows_written'])->toBe(542)
        ->and($result['capabilities'])->toBe(['published_ledger' => true, 'tracking' => false, 'possession' => false, 'epa' => false])
        ->and(Play::count())->toBe(542)->and(Play::whereNull('espn_play_id')->count())->toBe(542)
        ->and(Play::whereNull('clock')->count())->toBe(116)->and(Play::whereNotNull('home_score')->count())->toBe(80)
        ->and(Play::whereNotNull('possession_team_id')->count())->toBe(0)
        ->and(Play::whereNotNull('score_value')->count())->toBe(0)->and(Play::whereNotNull('epa_calculated_at')->count())->toBe(0)
        ->and($this->game->fresh()->getRawOriginal())->toBe($before)
        ->and($this->game->fresh()->details_status)->toBe('failed');
    Http::assertNothingSent();
});

it('reverifies source mapping on zero-write repeats and normal empty or nonempty ESPN attempts', function () {
    ($this->applyScorebook)();
    $objects = Storage::disk('cbb-period-test')->allFiles();
    DB::enableQueryLog();
    DB::flushQueryLog();
    $repeat = ($this->applyScorebook)();
    $espn = Mockery::mock(EspnService::class);
    $espn->shouldNotReceive('getPlays');
    $sync = new SyncPlays($espn);
    expect($sync->execute('401928625'))->toBe(0)
        ->and($sync->admission()['published_rows'])->toBe(542)->and($repeat['rows_written'])->toBe(0);
    $writes = collect(DB::getQueryLog())->filter(fn ($q) => preg_match('/\A\s*(insert|update|delete|replace)\b/i', $q['query']))->count();
    DB::disableQueryLog();
    expect($writes)->toBe(0)->and(Storage::disk('cbb-period-test')->allFiles())->toBe($objects);
    Http::assertNothingSent();
});

it('requires independently applied period and core qualification', function () {
    ProviderImportManifest::where('dataset', CbbOfficialPeriodCorrection::DATASET)->delete();
    expect(fn () => $this->scorebook->inspect($this->game->fresh(), $this->school, $this->pdf))->toThrow(RuntimeException::class)
        ->and(Play::count())->toBe(0);
});

it('refuses unknown source action or duplicate accessibility content before any import', function (string $mutation) {
    $html = $mutation === 'action' ? str_replace('GOOD JUMPER', 'UNKNOWN ACTION', $this->school) : preg_replace('/<td>GOOD 3PTR by SYNTHETIC<\/td>/', '<td>GOOD FT by SYNTHETIC</td>', $this->school, 1);
    config()->set('cbb_scorebooks.401928625.sha256', hash('sha256', $html));
    config()->set('cbb_scorebooks.401928625.bytes', strlen($html));
    $before = ProviderSourceFile::count();
    expect(fn () => $this->scorebook->inspect($this->game->fresh(), $html, $this->pdf))->toThrow(RuntimeException::class)
        ->and(Play::count())->toBe(0)->and(ProviderSourceFile::count())->toBe($before);
})->with(['action', 'accessibility']);

it('refuses a nonempty initial cohort or a wrong fingerprint', function (bool $existing) {
    if ($existing) {
        Play::factory()->create(['game_id' => 7959]);
    }
    expect(fn () => $this->scorebook->apply($this->game->fresh(), $this->school, $this->pdf, str_repeat('0', 64), 'cbb7959-published-scorebook-20261207'))->toThrow(RuntimeException::class)
        ->and(Play::count())->toBe($existing ? 1 : 0);
})->with([true, false]);

it('rolls back every play and application linkage on a middle-row or manifest failure', function (string $failure) {
    $count = 0;
    if ($failure === 'row') {
        Play::creating(function () use (&$count) {
            if (++$count === 200) {
                throw new RuntimeException('Synthetic row failure.');
            }
        });
    } else {
        ProviderImportManifest::creating(function ($manifest) {
            if ($manifest->dataset === CbbPublishedScorebook::DATASET) {
                throw new RuntimeException('Synthetic linkage failure.');
            }
        });
    }
    try {
        expect(fn () => ($this->applyScorebook)())->toThrow(RuntimeException::class)
            ->and(Play::count())->toBe(0)->and(ProviderSourceFile::where('dataset', CbbPublishedScorebook::DATASET)->count())->toBe(0);
    } finally {
        Play::flushEventListeners();
        ProviderImportManifest::flushEventListeners();
    }
})->with(['row', 'manifest']);

it('refuses row, mapping, archive, source registration or context tampering', function (string $tamper) {
    ($this->applyScorebook)();
    if ($tamper === 'row') {
        Play::first()->update(['clock' => '01:00']);
    } elseif ($tamper === 'context') {
        $this->game->update(['venue_city' => 'Other']);
    } elseif ($tamper === 'mapping') {
        $manifest = ProviderImportManifest::where('dataset', CbbPublishedScorebook::DATASET)->sole();
        $options = $manifest->options;
        $options['mapping'][0]['source_key'] = str_repeat('0', 64);
        $manifest->update(['options' => $options]);
    } else {
        $file = ProviderSourceFile::where('dataset', CbbPublishedScorebook::HTML)->sole();
        if ($tamper === 'archive') {
            Storage::disk('cbb-period-test')->put($file->object_key, str_repeat('x', $file->size_bytes));
        } else {
            $file->update(['object_key' => 'different.html']);
        }
    }
    expect(fn () => $this->scorebook->qualified($this->game->fresh()))->toThrow(RuntimeException::class);
})->with(['row', 'mapping', 'archive', 'registration', 'context']);

it('blocks unacknowledged NULL-ID rows before normal provider work', function () {
    Play::factory()->create(['game_id' => 7959, 'espn_play_id' => null]);
    $espn = Mockery::mock(EspnService::class);
    $espn->shouldNotReceive('getPlays');
    expect(fn () => (new SyncPlays($espn))->execute('401928625'))->toThrow(RuntimeException::class, 'Unacknowledged');
});

it('refuses both scheduled EPA stamping and direct EPA for published or drifted ownership', function (bool $drift, string $requestedId) {
    ($this->applyScorebook)();
    if ($drift) {
        config()->set('cbb_scorebooks.401928625', null);
    }
    $before = Play::orderBy('id')->get()->toArray();
    $this->artisan('cbb:calculate-play-epa', ['--game_id' => $requestedId])->assertFailed();
    expect(fn () => app(CalculateGamePlayEpa::class)->execute($this->game->fresh()))->toThrow(RuntimeException::class, 'no admitted possession or EPA')
        ->and(Play::orderBy('id')->get()->toArray())->toBe($before)
        ->and(Play::whereNotNull('epa_calculated_at')->count())->toBe(0);
})->with([[true, '7959'], [false, '7959'], [true, '07959'], [false, '07959']]);

it('refuses loss of source configuration before any ESPN replacement', function () {
    ($this->applyScorebook)();
    config()->set('cbb_scorebooks.401928625', null);
    $espn = Mockery::mock(EspnService::class);
    $espn->shouldNotReceive('getPlays');
    expect(fn () => (new SyncPlays($espn))->execute('401928625'))->toThrow(RuntimeException::class, 'ownership/context changed')
        ->and(Play::count())->toBe(542);
});

it('recognizes reverified published retention with zero imports while preserving fresh player and team holds', function (int $players, int $teamRows) {
    ($this->applyScorebook)();
    $data = cbbScorebookIncoming();
    $espn = Mockery::mock(EspnService::class);
    $espn->shouldReceive('getGame')->once()->andReturn($data);
    $espn->shouldNotReceive('getPlays');
    $playerSync = Mockery::mock(SyncPlayerStats::class);
    $playerSync->shouldReceive('execute')->once()->andReturn($players);
    $teamSync = Mockery::mock(SyncTeamStats::class);
    $teamSync->shouldReceive('execute')->once()->andReturn($teamRows);
    $teamSync->shouldReceive('admission')->once()->andReturn(['outcome' => $teamRows ? 'qualified_retained' : 'refused', 'period_conflict' => ['resolved' => true]]);
    $details = new SyncGameDetails($espn, $playerSync, $teamSync, new SyncPlays($espn));
    // Stored player presence remains independently required even with a positive fresh outcome.
    PlayerStat::factory()->create(['game_id' => 7959, 'team_id' => 176, 'player_id' => Player::factory()->create(['team_id' => 176, 'espn_id' => 'synthetic-scorebook-player'])->id]);
    if ($players && $teamRows) {
        $result = $details->execute('401928625');
        expect($result['plays'])->toBe(0)->and($result['play_admission']['published_rows'])->toBe(542)
            ->and($this->game->fresh()->details_status)->toBe('complete');
    } else {
        expect(fn () => $details->execute('401928625'))->toThrow(RuntimeException::class, 'detail stage refused')
            ->and($this->game->fresh()->details_status)->toBe('failed');
    }
    expect(Play::whereNotNull('epa_calculated_at')->count())->toBe(0)->and(Play::count())->toBe(542);
})->with([[1, 0], [0, 1], [1, 1]]);

it('skips published rows in a bulk EPA run while maintaining unrelated eligible games', function () {
    ($this->applyScorebook)();
    $other = Game::factory()->create(['season' => 2027, 'home_team_id' => 176, 'away_team_id' => 373]);
    $play = Play::factory()->create(['game_id' => $other->id, 'espn_play_id' => 'synthetic-other', 'epa_calculated_at' => null]);
    $calculator = Mockery::mock(TrueEpaCalculator::class);
    $calculator->shouldReceive('calculateForGame')->once()->andReturnUsing(function ($plays) use ($play): array {
        expect($plays->pluck('id')->all())->toBe([$play->id]);

        return [$play->id => ['eligible' => true, 'ep_before' => 2.0, 'ep_after' => 3.0, 'epa' => 1.0]];
    });
    app()->instance(TrueEpaCalculator::class, $calculator);
    $before = Play::where('game_id', 7959)->orderBy('id')->get()->toArray();
    $this->artisan('cbb:calculate-play-epa', ['--season' => 2027, '--limit' => 1])->expectsOutputToContain('possession/EPA remains unavailable')->assertSuccessful();
    expect((float) $play->fresh()->true_epa)->toBe(1.0)
        ->and(Play::where('game_id', 7959)->orderBy('id')->get()->toArray())->toBe($before);
});

it('fences normal ESPN replacement when a school batch is admitted during provider work', function () {
    $espn = Mockery::mock(EspnService::class);
    $espn->shouldReceive('getGame')->once()->andReturn(['competitions' => [['id' => '401928625']]]);
    $espn->shouldReceive('getPlays')->once()->andReturnUsing(function (): array {
        ($this->applyScorebook)();

        return ['items' => [['id' => 'synthetic-espn', 'period' => ['number' => 2], 'clock' => ['displayValue' => '0:00'], 'homeScore' => 61, 'awayScore' => 84]], 'count' => 1];
    });
    expect(fn () => (new SyncPlays($espn))->execute('401928625'))->toThrow(RuntimeException::class, 'cannot overwrite')
        ->and(Play::count())->toBe(542)->and($this->scorebook->qualified($this->game->fresh())['published_rows'])->toBe(542);
});

it('rechecks source capability after EPA selection without invoking the calculator', function () {
    Play::factory()->create(['game_id' => 7959, 'espn_play_id' => 'synthetic-prior', 'epa_calculated_at' => null]);
    $calculator = Mockery::mock(TrueEpaCalculator::class);
    $calculator->shouldNotReceive('calculateForGame');
    app()->instance(TrueEpaCalculator::class, $calculator);
    $fired = false;
    Game::retrieved(function ($game) use (&$fired): void {
        if (! $fired && (int) $game->id === 7959 && array_key_exists('home_team_id', $game->getAttributes()) && ! array_key_exists('espn_event_id', $game->getAttributes())) {
            $fired = true;
            Play::where('game_id', 7959)->delete();
            ($this->applyScorebook)();
        }
    });
    try {
        $this->artisan('cbb:calculate-play-epa', ['--game_id' => 7959])->assertFailed();
        expect($fired)->toBeTrue()->and(Play::count())->toBe(542)->and(Play::whereNotNull('epa_calculated_at')->count())->toBe(0);
    } finally {
        Game::flushEventListeners();
    }
});

it('preserves game and all prior components when a callback changes an unowned field', function () {
    $before = $this->game->fresh()->getRawOriginal();
    ProviderImportManifest::creating(function ($manifest): void {
        if ($manifest->dataset === CbbPublishedScorebook::DATASET) {
            DB::table('cbb_games')->where('id', 7959)->update(['details_status' => 'complete']);
        }
    });
    try {
        expect(fn () => ($this->applyScorebook)())->toThrow(RuntimeException::class, 'unowned')
            ->and(Play::count())->toBe(0)->and($this->game->fresh()->getRawOriginal())->toBe($before);
    } finally {
        ProviderImportManifest::flushEventListeners();
    }
});

it('rejects bad coverage, score order, source bytes, date and row shape without data loss', function (string $failure) {
    $html = $this->school;
    if ($failure === 'date') {
        $html = str_replace('Date11/30/26', 'Date12/01/26', $html);
    } elseif ($failure === 'shape') {
        $html = preg_replace('/<td>19:00<\/td>/', '<td>19:00</td><td>extra</td>', $html, 1);
    } elseif ($failure === 'clock') {
        $html = preg_replace('/<td>19:00<\/td>/', '<td>99:00</td>', $html, 1);
    } elseif ($failure === 'score') {
        $html = preg_replace('/<td>3<\/td>/', '<td>99</td>', $html, 1);
    } elseif ($failure === 'coverage') {
        config()->set('cbb_scorebooks.401928625.period_rows', [262, 279]);
    }
    if ($failure !== 'bytes') {
        config()->set('cbb_scorebooks.401928625.sha256', hash('sha256', $html));
        config()->set('cbb_scorebooks.401928625.bytes', strlen($html));
    } else {
        $html .= 'changed';
    }
    $objects = Storage::disk('cbb-period-test')->allFiles();
    expect(fn () => $this->scorebook->inspect($this->game->fresh(), $html, $this->pdf))->toThrow(RuntimeException::class)
        ->and(Play::count())->toBe(0)->and(Storage::disk('cbb-period-test')->allFiles())->toBe($objects);
})->with(['date', 'shape', 'clock', 'score', 'coverage', 'bytes']);

it('refuses extra mapping authority fields instead of treating mutable metadata as admission', function () {
    ($this->applyScorebook)();
    $manifest = ProviderImportManifest::where('dataset', CbbPublishedScorebook::DATASET)->sole();
    $options = $manifest->options;
    $options['mapping'][0]['approved'] = true;
    $manifest->update(['options' => $options]);
    expect(fn () => $this->scorebook->qualified($this->game->fresh()))->toThrow(RuntimeException::class, 'mapping field set');
});

it('refuses explicit EPA for an orphan source registration even after all play rows disappear', function () {
    ($this->applyScorebook)();
    Play::where('game_id', 7959)->delete();
    $this->artisan('cbb:calculate-play-epa', ['--game_id' => 7959])->expectsOutputToContain('possession/EPA remains unavailable')->assertFailed();
    expect(Play::count())->toBe(0);
});

it('keeps the SQL date carrier distinct from an invented UTC instant across application timezone changes', function () {
    $plan = $this->scorebook->inspect($this->game->fresh(), $this->school, $this->pdf);
    expect($plan['document']['context']['game_date'])->toBe($this->game->fresh()->getRawOriginal('game_date'));
    ($this->applyScorebook)();
    $zone = date_default_timezone_get();
    $configured = config('app.timezone');
    try {
        config()->set('app.timezone', 'Asia/Tokyo');
        date_default_timezone_set('Asia/Tokyo');
        expect($this->scorebook->qualified($this->game->fresh())['published_rows'])->toBe(542);
    } finally {
        config()->set('app.timezone', $configured);
        date_default_timezone_set($zone);
    }
});
