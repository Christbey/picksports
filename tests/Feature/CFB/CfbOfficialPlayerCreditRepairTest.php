<?php

use App\Actions\ESPN\CFB\SyncPlayerStats;
use App\Models\CFB\GameDataCheck;
use App\Models\CFB\Player;
use App\Models\CFB\PlayerStat;
use App\Models\CFB\SourceAssessmentRevision;
use App\Models\CFB\Team;
use App\Models\ProviderSourceFile;
use App\Services\CFB\Data\CfbOfficialPlayerCreditRepair;
use App\Services\CFB\Data\CfbPlayerCreditAuthority;
use App\Services\CFB\Data\CfbSourceAssessmentRecorder;
use App\Services\CFB\Data\CfbSourceRevision;
use App\Services\CFB\Data\PlayerCredit\Inspection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../../Support/CfbPlayerCreditFixtures.php';

function effectiveCreditFixture(string $case): array
{
    expect(app()->environment())->toBe('testing');
    [$game, $proposal] = creditInspectionFixture($case);
    config(['cfb_player_credit_corrections.cases.'.$game->espn_event_id.'.official_sha256' => $proposal['official_sha256'],
        'cfb_player_credit_corrections.cases.'.$game->espn_event_id.'.packet_sha256' => $proposal['packet_sha256']]);
    $identity = Player::factory()->create(['team_id' => $game->away_team_id, 'espn_id' => '9000001']);
    PlayerStat::create(['game_id' => $game->id, 'player_id' => $identity->id, 'team_id' => $game->away_team_id]);
    $zero = Player::factory()->create(['team_id' => $game->home_team_id, 'espn_id' => '9000002']);
    PlayerStat::create(['game_id' => $game->id, 'player_id' => $zero->id, 'team_id' => $game->home_team_id, 'rushing_attempts' => 1, 'rushing_yards' => 0]);

    return [$game, $proposal, $identity, $zero];
}

it('atomically applies only enumerated fields while preserving identity-only rows legitimate zeroes and timestamps', function (string $case) {
    [$game, $proposal, $identity, $zero] = effectiveCreditFixture($case);
    $repair = app(CfbOfficialPlayerCreditRepair::class);
    $inspection = app(Inspection::class);
    $plan = $repair->inspect($game, $proposal);
    $before = $inspection->cohort($game);
    $rawBefore = GameDataCheck::where('component', 'boxscore')->get()->map->getRawOriginal()->all();
    expect(fn () => $repair->apply($game, $proposal, $plan['fingerprint']))->toThrow(RuntimeException::class, CfbOfficialPlayerCreditRepair::BLOCK);
    expect($repair->qualifySyntheticApply($game, $proposal, $plan['fingerprint'])['outcome'])->toBe('applied');
    expect($inspection->cohort($game))->toBe($plan['document']['inspection']['proposed_cohort'])
        ->and($inspection->cohort($game)[$identity->id])->toBe($before[$identity->id])
        ->and($inspection->cohort($game)[$zero->id])->toBe($before[$zero->id])
        ->and(GameDataCheck::where('component', 'boxscore')->get()->map->getRawOriginal()->all())->toBe($rawBefore);
    $proof = $repair->currentProof($game);
    expect($proof)->not->toBeNull();
    $rows = PlayerStat::where('game_id', $game->id)->get();
    $authority = app(CfbPlayerCreditAuthority::class)->forRows($rows);
    expect($authority[$rows->firstWhere('player_id', $identity->id)->id]['identity_only'])->toBeTrue()
        ->and($authority[$rows->firstWhere('player_id', $zero->id)->id]['fields']['rushing_yards']['value'])->toBe(0);
    foreach ($proposal['operations'] as $operation) {
        $state = $authority[$rows->firstWhere('player_id', $operation['player_id'])->id]['fields'][$operation['field']];
        expect($state['state'])->toBe($operation['operation'] === 'retire' ? 'retired' : 'corrected')
            ->and($state['admitted'])->toBeTrue()->and($state['value'])->toBe($operation['after']);
    }
})->with(['cfb856', 'cfb7045']);

it('reuses identical effective facts without object SQL timestamp or receipt churn and preserves the cohort on source recurrence', function (string $case) {
    [$game, $proposal] = effectiveCreditFixture($case);
    $repair = app(CfbOfficialPlayerCreditRepair::class);
    $plan = $repair->inspect($game, $proposal);
    $repair->qualifySyntheticApply($game, $proposal, $plan['fingerprint']);
    $before = app(Inspection::class)->cohort($game);
    $sources = ProviderSourceFile::all()->map->getRawOriginal()->all();
    $receipts = SourceAssessmentRevision::all()->map->getRawOriginal()->all();
    $objects = Storage::disk('credit-inspection')->allFiles();
    $raw = app(Inspection::class)->check($game, $proposal['raw_check_id'])['payload'];
    $this->travel(20)->minutes();
    expect($repair->qualifySyntheticApply($game, $proposal, $plan['fingerprint'])['outcome'])->toBe('qualified_retained');
    $sync = app(SyncPlayerStats::class);
    expect($sync->execute($raw, $game, recordSource: false))->toBe(0)->and($sync->effectiveAdmission()['outcome'])->toBe('qualified_retained')
        ->and($sync->effectiveAdmission()['raw_accepted'])->toBeFalse()
        ->and(app(Inspection::class)->cohort($game))->toBe($before)
        ->and(ProviderSourceFile::all()->map->getRawOriginal()->all())->toBe($sources)
        ->and(SourceAssessmentRevision::all()->map->getRawOriginal()->all())->toBe($receipts)
        ->and(Storage::disk('credit-inspection')->allFiles())->toBe($objects);
    $this->travelBack();
})->with(['cfb856', 'cfb7045']);

it('holds affected fields before admission and after proof tampering without masking untouched numeric zeroes', function (string $tamper) {
    [$game, $proposal, , $zero] = effectiveCreditFixture('cfb856');
    $authority = app(CfbPlayerCreditAuthority::class);
    $row = PlayerStat::where('player_id', 543)->firstOrFail();
    expect($authority->field($row, 'receiving_touchdowns')['readable'])->toBeFalse();
    $repair = app(CfbOfficialPlayerCreditRepair::class);
    $repair->qualifySyntheticApply($game, $proposal, $repair->inspect($game, $proposal)['fingerprint']);
    match ($tamper) {
        'receipt' => DB::table('cfb_source_assessment_revisions')->where('evidence_kind', 'acceptance_transition')->update(['receipt_hash' => str_repeat('0', 64)]),
        'body' => Storage::disk('credit-inspection')->put('primary.pdf', 'altered'),
        'cohort' => PlayerStat::where('player_id', $zero->id)->update(['rushing_yards' => 1]),
        'policy' => config(['cfb_player_credit_corrections.cases.'.$game->espn_event_id.'.packet_sha256' => str_repeat('b', 64)]),
    };
    expect($repair->currentProof($game))->toBeNull()->and($authority->field($row->fresh(), 'receptions')['state'])->toBe('unavailable');
})->with(['receipt', 'body', 'cohort', 'policy']);

it('rolls all fields and SQL provenance back if final effective acceptance fails', function () {
    [$game, $proposal] = effectiveCreditFixture('cfb856');
    $repair = app(CfbOfficialPlayerCreditRepair::class);
    $plan = $repair->inspect($game, $proposal);
    $before = app(Inspection::class)->cohort($game);
    $sources = ProviderSourceFile::count();
    $original = DB::connection()->getEventDispatcher();
    $dispatcher = clone $original;
    $dispatcher->listen(QueryExecuted::class, function ($event) {
        if (preg_match('/\Ainsert into [`"]cfb_source_assessment_revisions[`"]/i', $event->sql) === 1 && in_array('acceptance_transition', $event->bindings, true)) {
            throw new RuntimeException('Synthetic acceptance failure');
        }
    });
    DB::connection()->setEventDispatcher($dispatcher);
    try {
        expect(fn () => $repair->qualifySyntheticApply($game, $proposal, $plan['fingerprint']))->toThrow(RuntimeException::class, 'Synthetic acceptance failure');
    } finally {
        DB::connection()->setEventDispatcher($original);
    }
    expect(app(Inspection::class)->cohort($game))->toBe($before)->and(ProviderSourceFile::count())->toBe($sources)
        ->and(GameDataCheck::where('component', 'player_credit')->count())->toBe(0);
});

it('refuses drift unknown recurrence and post-cutoff authority instead of manufacturing zero or changing raw acceptance', function () {
    [$game, $proposal] = effectiveCreditFixture('cfb7045');
    $repair = app(CfbOfficialPlayerCreditRepair::class);
    $plan = $repair->inspect($game, $proposal);
    $past = now()->subDay();
    $repair->qualifySyntheticApply($game, $proposal, $plan['fingerprint']);
    expect($repair->currentProof($game, $past))->toBeNull()
        ->and(fn () => $repair->retain($game, ['unknown' => 'new facts']))->toThrow(RuntimeException::class, 'unqualified');
});

it('refuses newly observed unsupported sources forged mutable acceptance and altered registration', function (string $change) {
    [$game, $proposal] = effectiveCreditFixture('cfb7045');
    $repair = app(CfbOfficialPlayerCreditRepair::class);
    $repair->qualifySyntheticApply($game, $proposal, $repair->inspect($game, $proposal)['fingerprint']);
    if ($change === 'new raw head') {
        app(CfbSourceRevision::class)->record($game, 'boxscore', ['unsupported' => true],
            ['state' => 'partial', 'discrepancies' => ['unknown'], 'evidence' => []], validatorVersion: 'unknown-family');
    } elseif ($change === 'registration') {
        DB::table('provider_source_files')->where('dataset', 'cfb_player_credit')->update(['object_key' => 'different.json']);
    } else {
        DB::table('cfb_game_data_checks')->where('component', 'player_credit')->update(['accepted_at' => now()->addMinute()]);
    }
    expect($repair->currentProof($game))->toBeNull();
})->with(['new raw head', 'registration', 'mutable acceptance']);

it('refuses an effective proof if a new global raw family is interposed while verifying retained evidence', function () {
    [$game, $proposal] = effectiveCreditFixture('cfb856');
    $repair = app(CfbOfficialPlayerCreditRepair::class);
    $repair->qualifySyntheticApply($game, $proposal, $repair->inspect($game, $proposal)['fingerprint']);
    $original = DB::connection()->getEventDispatcher();
    $dispatcher = clone $original;
    $interposed = false;
    $dispatcher->listen(QueryExecuted::class, function ($event) use ($game, &$interposed) {
        if (! $interposed && str_contains($event->sql, 'raw_validator_version')) {
            $interposed = true;
            app(CfbSourceRevision::class)->record($game, 'boxscore', ['unsupported' => true],
                ['state' => 'partial', 'discrepancies' => ['unknown'], 'evidence' => []], validatorVersion: 'unknown-family');
        }
    });
    DB::connection()->setEventDispatcher($dispatcher);
    try {
        expect($repair->currentProof($game))->toBeNull()->and($interposed)->toBeTrue();
    } finally {
        DB::connection()->setEventDispatcher($original);
    }
});

it('refuses extra proposed deltas even when the scalar and source locator are well formed', function () {
    [$game, $proposal] = effectiveCreditFixture('cfb856');
    foreach ($proposal['operations'] as &$operation) {
        if ($operation['player_id'] === 528 && $operation['field'] === 'receptions') {
            $operation['after'] = 7;
        }
    }
    unset($operation);
    expect(fn () => app(CfbOfficialPlayerCreditRepair::class)->inspect($game, $proposal))->toThrow(RuntimeException::class, 'field deltas differ');
});

it('refuses post-apply provider identity drift duplicates and stale loaded team relations while preserving historical team ownership', function (string $change) {
    [$game, $proposal] = effectiveCreditFixture('cfb7045');
    $repair = app(CfbOfficialPlayerCreditRepair::class);
    $repair->qualifySyntheticApply($game, $proposal, $repair->inspect($game, $proposal)['fingerprint']);
    $game->load(['homeTeam', 'awayTeam']);
    if ($change === 'duplicate') {
        expect(fn () => Player::factory()->create(['team_id' => $game->away_team_id, 'espn_id' => '5146726']))->toThrow(UniqueConstraintViolationException::class);
        expect($repair->currentProof($game))->not->toBeNull();

        return;
    }
    match ($change) {
        'player id' => Player::whereKey(12842)->update(['espn_id' => '9991234']),
        'stale team' => Team::whereKey($game->home_team_id)->update(['espn_id' => '9991234']),
        'current roster' => Player::whereKey(12842)->update(['team_id' => $game->away_team_id]),
    };
    if ($change === 'current roster') {
        expect($repair->currentProof($game))->not->toBeNull();
    } else {
        expect($repair->currentProof($game))->toBeNull();
    }
})->with(['player id', 'duplicate', 'stale team', 'current roster']);

it('rolls back late postproof ORM callback drift using a final event-free raw cohort barrier', function () {
    [$game, $proposal] = effectiveCreditFixture('cfb7045');
    $repair = app(CfbOfficialPlayerCreditRepair::class);
    $plan = $repair->inspect($game, $proposal);
    $before = app(Inspection::class)->cohort($game);
    $original = Player::getEventDispatcher();
    $dispatcher = clone $original;
    $drifted = false;
    $reads = 0;
    $dispatcher->listen('eloquent.retrieved: '.Player::class, function ($player) use ($game, &$drifted, &$reads) {
        if (! $drifted && $player->id === 12842 && GameDataCheck::where('component', 'player_credit')->whereNotNull('accepted_at')->exists()) {
            if (++$reads <= 5) {
                return;
            }
            $drifted = true;
            DB::table('cfb_player_stats')->where('game_id', $game->id)->update(['rushing_yards' => 99]);
        }
    });
    Player::setEventDispatcher($dispatcher);
    try {
        expect(fn () => $repair->qualifySyntheticApply($game, $proposal, $plan['fingerprint']))->toThrow(RuntimeException::class, 'Atomic effective receipt did not qualify');
    } finally {
        Player::setEventDispatcher($original);
    }
    expect($drifted)->toBeTrue()->and(app(Inspection::class)->cohort($game))->toBe($before)
        ->and(GameDataCheck::where('component', 'player_credit')->count())->toBe(0);
});

it('verifies reviewed historical v2 positive evidence without promoting imported unknown history to observed or accepted', function () {
    [$game,$proposal] = effectiveCreditFixture('cfb856');
    $original = GameDataCheck::findOrFail($proposal['operations'][0]['superseded_check_id']);
    $legacy = GameDataCheck::create([...$original->only(['game_id', 'component', 'source_hash', 'source_path', 'state', 'discrepancies', 'evidence']), 'validator_version' => '2']);
    DB::transaction(fn () => app(CfbSourceAssessmentRecorder::class)->baseline($legacy));
    config(['cfb_player_credit_corrections.cases.'.$game->espn_event_id.'.historical_sources.'.$legacy->source_hash => ['validator_version' => '2', 'history_kind' => 'imported_unknown_baseline']]);
    foreach ($proposal['operations'] as &$operation) {
        $operation['superseded_check_id'] = $legacy->id;
    } unset($operation);
    $evidence = app(Inspection::class)->originalCheck($game, $legacy->id);
    expect($evidence['historical_history_kind'])->toBe('imported_unknown_baseline')
        ->and($evidence['historical_writer_identity'])->toBe('unknown_not_promoted')
        ->and($evidence['raw_acceptance_recorded'])->toBeFalse();
    $repair = app(CfbOfficialPlayerCreditRepair::class);
    $plan = $repair->inspect($game, $proposal);
    expect($repair->qualifySyntheticApply($game, $proposal, $plan['fingerprint'])['outcome'])->toBe('applied')
        ->and($legacy->fresh()->accepted_at)->toBeNull()
        ->and(SourceAssessmentRevision::where('game_data_check_id', $legacy->id)->pluck('evidence_kind')->all())->toBe(['imported_unknown_baseline']);
    config(['cfb_player_credit_corrections.cases.'.$game->espn_event_id.'.historical_sources' => []]);
    expect($repair->currentProof($game))->toBeNull();
});

it('inspects exact unregistered primary bytes without source objects or SQL writes and binds generated registration only at application', function () {
    [$game,$proposal] = effectiveCreditFixture('cfb856');
    $repair = app(CfbOfficialPlayerCreditRepair::class);
    $registeredPlan = $repair->inspect($game, $proposal);
    $bytes = Storage::disk('credit-inspection')->get('primary.pdf');
    $url = 'https://school.example.test/retained-public-gamebook.pdf';
    config(['cfb_player_credit_corrections.cases.'.$game->espn_event_id.'.primary' => ['url' => $url, 'bytes' => strlen($bytes)]]);
    // Policy itself is fingerprinted; inspect both representations under this same candidate policy.
    $registeredPlan = $repair->inspect($game, $proposal);
    ProviderSourceFile::whereKey($proposal['official_source_file_id'])->delete();
    Storage::disk('credit-inspection')->delete('primary.pdf');
    $proposal['official_source_file_id'] = null;
    $sources = ProviderSourceFile::all()->map->getRawOriginal()->all();
    $objects = Storage::disk('credit-inspection')->allFiles();
    DB::enableQueryLog();
    DB::flushQueryLog();
    $candidate = ['bytes' => $bytes, 'url' => $url];
    $plan = $repair->inspect($game, $proposal, $candidate);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    expect($plan['primary_registration'])->toBe(['state' => 'none', 'source_file_id' => null])
        ->and($plan['fingerprint'])->toBe($registeredPlan['fingerprint'])
        ->and(ProviderSourceFile::all()->map->getRawOriginal()->all())->toBe($sources)
        ->and(Storage::disk('credit-inspection')->allFiles())->toBe($objects)
        ->and(collect($queries)->contains(fn ($q) => preg_match('/\b(insert|update|delete|replace|for update)\b/i', $q['query'])))->toBeFalse();
    expect(fn () => $repair->inspect($game, $proposal, ['bytes' => $bytes.'changed', 'url' => $url]))->toThrow(RuntimeException::class);
    expect($repair->qualifySyntheticApply($game, $proposal, $plan['fingerprint'], $candidate)['outcome'])->toBe('applied')
        ->and($repair->currentProof($game))->not->toBeNull();
});

it('withholds a read proof and rolls back application when a final player callback changes team provider identity', function (bool $duringApply) {
    [$game,$proposal] = effectiveCreditFixture('cfb7045');
    $repair = app(CfbOfficialPlayerCreditRepair::class);
    $plan = $repair->inspect($game, $proposal);
    if (! $duringApply) {
        $repair->qualifySyntheticApply($game, $proposal, $plan['fingerprint']);
    }
    $before = app(Inspection::class)->cohort($game);
    $original = Player::getEventDispatcher();
    $dispatcher = clone $original;
    $reads = 0;
    $drifted = false;
    $dispatcher->listen('eloquent.retrieved: '.Player::class, function ($player) use ($game, &$reads, &$drifted) {
        if (! $drifted && $player->id === 12842 && GameDataCheck::where('component', 'player_credit')->whereNotNull('accepted_at')->exists()) {
            if (++$reads <= 5) {
                return;
            }
            $drifted = true;
            DB::table('cfb_teams')->where('id', $game->home_team_id)->update(['espn_id' => '9991234']);
        }
    });
    Player::setEventDispatcher($dispatcher);
    try {
        if ($duringApply) {
            expect(fn () => $repair->qualifySyntheticApply($game, $proposal, $plan['fingerprint']))->toThrow(RuntimeException::class, 'Atomic effective receipt did not qualify');
        } else {
            expect($repair->currentProof($game))->toBeNull();
        }
    } finally {
        Player::setEventDispatcher($original);
    }
    expect($drifted)->toBeTrue()->and(app(Inspection::class)->cohort($game))->toBe($before);
    if ($duringApply) {
        expect(GameDataCheck::where('component', 'player_credit')->count())->toBe(0)->and(DB::table('cfb_teams')->where('id', $game->home_team_id)->value('espn_id'))->toBe('167');
    }
})->with([true, false]);

it('retains qualified credits after an ordinary game update timestamp but refuses created history or semantic context drift', function (string $change) {
    [$game,$proposal] = effectiveCreditFixture('cfb7045');
    $repair = app(CfbOfficialPlayerCreditRepair::class);
    $plan = $repair->inspect($game, $proposal);
    $repair->qualifySyntheticApply($game, $proposal, $plan['fingerprint']);
    $before = app(Inspection::class)->cohort($game);
    $this->travel(20)->minutes();
    $values = match ($change) {
        'updated_at' => ['updated_at' => now()],'created_at' => ['created_at' => now()],'venue' => ['venue_city' => 'Changed']
    };
    DB::table('cfb_games')->where('id', $game->id)->update($values);
    if ($change === 'updated_at') {
        expect($repair->currentProof($game->fresh()))->not->toBeNull()
            ->and($repair->qualifySyntheticApply($game->fresh(), $proposal, $plan['fingerprint'])['outcome'])->toBe('qualified_retained')
            ->and(app(Inspection::class)->cohort($game))->toBe($before);
    } else {
        expect($repair->currentProof($game->fresh()))->toBeNull();
    }
    $this->travelBack();
})->with(['updated_at', 'created_at', 'venue']);

it('separates physical execution approval from stable read-only facts and refuses replay after target provenance changes', function () {
    [$game,$proposal] = effectiveCreditFixture('cfb7045');
    $repair = app(CfbOfficialPlayerCreditRepair::class);
    $plan = $repair->inspect($game, $proposal);
    $revision = config('app.code_version');
    config(['app.code_version' => 'different-reviewed-execution-revision']);
    $other = $repair->inspect($game, $proposal);
    expect($other['decision_fingerprint'])->toBe($plan['decision_fingerprint'])->and($other['fingerprint'])->not->toBe($plan['fingerprint']);
    expect(fn () => $repair->qualifySyntheticApply($game, $proposal, $plan['fingerprint']))->toThrow(RuntimeException::class, 'preimage differs');
    config(['app.code_version' => $revision]);
    $repair->qualifySyntheticApply($game, $proposal, $plan['fingerprint']);
    $facts = $repair->currentProof($game);
    config(['app.code_version' => 'different-reviewed-execution-revision']);
    $later = $repair->currentProof($game);
    expect($later['fingerprint'])->toBe($facts['fingerprint'])->and($later['execution_target_matches'])->toBeFalse()
        ->and(fn () => $repair->qualifySyntheticApply($game, $proposal, $plan['fingerprint']))->toThrow(RuntimeException::class, 'Retry decision differs');
    config(['app.code_version' => $revision]);
});

it('refuses late read-proof acceptance revocation source registration drift or body tampering after all prior verification', function (string $change) {
    [$game,$proposal] = effectiveCreditFixture('cfb7045');
    $repair = app(CfbOfficialPlayerCreditRepair::class);
    $repair->qualifySyntheticApply($game, $proposal, $repair->inspect($game, $proposal)['fingerprint']);
    $original = Player::getEventDispatcher();
    $dispatcher = clone $original;
    $reads = 0;
    $changed = false;
    $dispatcher->listen('eloquent.retrieved: '.Player::class, function ($player) use ($change, &$reads, &$changed) {
        if (! $changed && $player->id === 12842) {
            if (++$reads <= 5) {
                return;
            } $changed = true;
            match ($change) {
                'revocation' => DB::table('cfb_game_data_checks')->where('component', 'player_credit')->update(['accepted_at' => null]),
                'registration' => DB::table('provider_source_files')->where('provider', 'school_official')->update(['object_key' => 'changed.pdf']),
                'body' => Storage::disk('credit-inspection')->put('primary.pdf', 'changed'),
            };
        }
    });
    Player::setEventDispatcher($dispatcher);
    try {
        expect($repair->currentProof($game))->toBeNull()->and($changed)->toBeTrue();
    } finally {
        Player::setEventDispatcher($original);
    }
})->with(['revocation', 'registration', 'body']);
