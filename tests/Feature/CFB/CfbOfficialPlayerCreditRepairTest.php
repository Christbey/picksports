<?php

use App\Actions\ESPN\CFB\SyncGameDetails;
use App\Actions\ESPN\CFB\SyncPlayerStats;
use App\Models\CFB\Game;
use App\Models\CFB\GameDataCheck;
use App\Models\CFB\Player;
use App\Models\CFB\PlayerStat;
use App\Models\CFB\SourceAssessmentRevision;
use App\Models\CFB\Team;
use App\Models\CFB\TeamStat;
use App\Models\ProviderSourceFile;
use App\Services\CFB\Data\CfbGameDataValidator;
use App\Services\CFB\Data\CfbOfficialPlayerCreditRepair;
use App\Services\CFB\Data\CfbPlayerCreditAuthority;
use App\Services\CFB\Data\CfbPlayerCreditTeamAdmission;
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

function editorialCreditFixture(): array
{
    [$game, $proposal] = effectiveCreditFixture('cfb7045');
    config(['cfb_player_credit_continuity.enabled' => true]);
    $payload = app(Inspection::class)->check($game, $proposal['raw_check_id'])['payload'];
    $payload['typed_observation'] = 1;
    $payload['typed_empty_object'] = (object) [];
    $payload['typed_numeric_object'] = (object) ['0' => 'a', '1' => 'b'];
    $payload['typed_float'] = 1.25;
    $payload['typed_signed_zero'] = -0.0;
    foreach ([$game->homeTeam, $game->awayTeam] as $team) {
        $values = array_fill_keys(array_diff((new TeamStat)->getFillable(), ['game_id', 'team_id', 'team_type']), null);
        TeamStat::where('game_id', $game->id)->where('team_id', $team->id)->update([...$values, 'total_yards' => 100, 'passing_yards' => 60, 'rushing_yards' => 40]);
        $payload['boxscore']['teams'][] = ['team' => ['id' => (string) $team->espn_id], 'statistics' => [
            ['name' => 'totalYards', 'displayValue' => '100'], ['name' => 'netPassingYards', 'displayValue' => '60'], ['name' => 'rushingYards', 'displayValue' => '40']]];
    }
    $validation = ['state' => 'complete', 'discrepancies' => [], 'evidence' => ['editorial_fixture' => true]];
    $raw = app(CfbSourceRevision::class)->record($game, 'boxscore', $payload, $validation);
    $proposal['raw_check_id'] = $raw->id;
    $repair = app(CfbOfficialPlayerCreditRepair::class);
    $plan = $repair->inspect($game, $proposal);
    $repair->qualifySyntheticApply($game, $proposal, $plan['fingerprint']);
    $teams = app(CfbPlayerCreditTeamAdmission::class);
    $teamPlan = $teams->inspect($game, $raw->id);
    $teams->qualifySyntheticApply($game, $raw->id, $teamPlan['fingerprint']);

    return [$game, $proposal, $payload, $validation, $plan];
}

it('retains anchored player and independent team decisions across only editorial observations without writes or approval reattachment', function () {
    [$game, $proposal, $payload, $validation, $plan] = editorialCreditFixture();
    $repair = app(CfbOfficialPlayerCreditRepair::class);
    $original = $repair->currentProof($game);
    $cutoff = now()->toImmutable();
    $this->travel(1)->minutes();
    $payload['news'] = [['headline' => 'Changed editorial content']];
    $payload['article'] = ['body' => 'Another article'];
    $payload = array_reverse($payload, true); // Root JSON object order is not semantic.
    $payload['header']['competitions'][0]['competitors'][0] = array_reverse($payload['header']['competitions'][0]['competitors'][0], true);
    $raw = app(CfbSourceRevision::class)->record($game, 'boxscore', $payload, $validation);
    $before = [app(Inspection::class)->cohort($game), app(Inspection::class)->teamCohort($game), SourceAssessmentRevision::all()->map->getRawOriginal()->all(), ProviderSourceFile::all()->map->getRawOriginal()->all(), Storage::disk('credit-inspection')->allFiles()];
    $proof = $repair->currentProof($game);
    expect($proof)->not->toBeNull()->and($proof['fingerprint'])->toBe($original['fingerprint'])
        ->and($proof['execution_fingerprint'])->toBe($original['execution_fingerprint'])
        ->and($proof['raw_source_sha256'])->toBe($raw->source_hash)
        ->and($proof['source_continuity']['anchor']['source_sha256'])->toBe($original['raw_source_sha256'])
        ->and($repair->currentProof($game, $cutoff))->toBeNull()
        ->and($repair->currentProof($game, allowContinuity: false))->toBeNull()
        ->and(app(CfbPlayerCreditTeamAdmission::class)->currentProof($game)['raw_source_sha256'])->toBe($raw->source_hash)
        ->and($repair->retain($game, $payload)['rows_written'])->toBe(0)
        ->and($raw->fresh()->accepted_at)->toBeNull();
    expect(fn () => $repair->qualifySyntheticApply($game, $proposal, $plan['fingerprint']))->toThrow(RuntimeException::class);
    expect([app(Inspection::class)->cohort($game), app(Inspection::class)->teamCohort($game), SourceAssessmentRevision::all()->map->getRawOriginal()->all(), ProviderSourceFile::all()->map->getRawOriginal()->all(), Storage::disk('credit-inspection')->allFiles()])->toBe($before);
    // Exercise the scheduled player's actual recording order, with validation isolated from this lifecycle contract.
    $validator = Mockery::mock(CfbGameDataValidator::class)->makePartial();
    $validator->shouldReceive('boxscore')->twice()->with($payload, Mockery::type(Game::class))->andReturn($validation);
    app()->instance(CfbGameDataValidator::class, $validator);
    $sync = app(SyncPlayerStats::class);
    expect($sync->execute($payload, $game))->toBe(0)->and($sync->effectiveAdmission()['outcome'])->toBe('qualified_retained')
        ->and(SourceAssessmentRevision::all()->map->getRawOriginal()->all())->toBe($before[2]);
    $details = app(SyncGameDetails::class);
    $method = new ReflectionMethod($details, 'admitBoxscoreProjection');
    $result = $game->getConnection()->transaction(fn () => $method->invoke($details, $payload, $game->fresh(), $raw->fresh()));
    expect($result['player_stats'])->toBe(0)->and($result['team_stats'])->toBe(0)
        ->and($result['player_admission']['outcome'])->toBe('qualified_retained')
        ->and($result['team_admission']['outcome'])->toBe('qualified_retained')
        ->and($raw->fresh()->accepted_at)->toBeNull()
        ->and(SourceAssessmentRevision::all()->map->getRawOriginal()->all())->toBe($before[2]);
    $this->travelBack();
});

it('refuses any unreviewed non-editorial type fact policy family or source change', function (string $change) {
    [$game, , $payload, $validation] = editorialCreditFixture();
    $payload['news'] = ['changed'];
    match ($change) {
        'integer to float' => $payload['typed_observation'] = 1.0,
        'integer to string' => $payload['typed_observation'] = '1',
        'object to list' => $payload['typed_empty_object'] = [],
        'numeric object to list' => $payload['typed_numeric_object'] = ['a', 'b'],
        'list order' => $payload['header']['competitions'][0]['competitors'] = array_reverse($payload['header']['competitions'][0]['competitors']),
        'float ULP' => $payload['typed_float'] = 1.2500000000000002,
        'signed zero' => $payload['typed_signed_zero'] = 0.0,
        'old policy version' => config(['cfb_player_credit_continuity.version' => 'editorial-continuity-v1']),
        'extra key' => $payload['unreviewed'] = null,
        'nested editorial key' => $payload['boxscore']['news'] = [],
        'final' => $payload['header']['competitions'][0]['competitors'][0]['score'] = '31',
        'policy' => config(['cfb_player_credit_continuity.excluded_top_level_keys' => ['news', 'article', 'header']]),
        'disabled' => config(['cfb_player_credit_continuity.enabled' => false]),
        'unknown family' => null,
    };
    app(CfbSourceRevision::class)->record($game, 'boxscore', $payload, $validation, validatorVersion: $change === 'unknown family' ? 'unknown-family' : '3');
    expect(app(CfbOfficialPlayerCreditRepair::class)->currentProof($game))->toBeNull()
        ->and(app(CfbPlayerCreditTeamAdmission::class)->currentProof($game))->toBeNull();
})->with(['integer to float', 'integer to string', 'object to list', 'numeric object to list', 'list order', 'float ULP', 'signed zero', 'old policy version', 'extra key', 'nested editorial key', 'final', 'policy', 'disabled', 'unknown family']);

it('seals current editorial evidence after late player callbacks before issuing any proof', function (string $change) {
    [$game, , $payload, $validation] = editorialCreditFixture();
    $payload['news'] = ['changed'];
    $raw = app(CfbSourceRevision::class)->record($game, 'boxscore', $payload, $validation);
    $dispatcher = Player::getEventDispatcher();
    $copy = clone $dispatcher;
    $reads = 0;
    $copy->listen('eloquent.retrieved: '.Player::class, function () use (&$reads, $raw, $change, $game, $payload, $validation) {
        if (++$reads === 6) {
            if ($change === 'metadata') {
                DB::table('cfb_game_data_checks')->where('id', $raw->id)->update(['state' => 'partial']);
            } elseif ($change === 'head') {
                $payload['news'] = ['newer head during proof'];
                app(CfbSourceRevision::class)->record($game, 'boxscore', $payload, $validation);
            } elseif ($change === 'policy') {
                config(['cfb_player_credit_continuity.enabled' => false]);
            } else {
                $file = ProviderSourceFile::where('sha256', $raw->source_hash)->firstOrFail();
                Storage::disk($file->disk)->put($file->object_key, 'changed after source verification');
            }
        }
    });
    Player::setEventDispatcher($copy);
    try {
        expect(app(CfbOfficialPlayerCreditRepair::class)->currentProof($game))->toBeNull()->and($reads)->toBeGreaterThanOrEqual(6);
    } finally {
        Player::setEventDispatcher($dispatcher);
    }
})->with(['metadata', 'bytes', 'head', 'policy']);

it('does not extend the reviewed7045 editorial policy to856', function () {
    [$game, $proposal] = effectiveCreditFixture('cfb856');
    config(['cfb_player_credit_continuity.enabled' => true]);
    $repair = app(CfbOfficialPlayerCreditRepair::class);
    $repair->qualifySyntheticApply($game, $proposal, $repair->inspect($game, $proposal)['fingerprint']);
    $raw = app(Inspection::class)->check($game, $proposal['raw_check_id'])['payload'];
    $raw['news'] = ['new editorial content'];
    app(CfbSourceRevision::class)->record($game, 'boxscore', $raw, ['state' => 'complete', 'discrepancies' => [], 'evidence' => ['synthetic' => true]]);
    expect($repair->currentProof($game))->toBeNull();
});

it('does not issue continuity authority when later body IO revokes an already verified effective receipt', function () {
    [$game, , $payload, $validation] = editorialCreditFixture();
    $repair = app(CfbOfficialPlayerCreditRepair::class);
    $effective = $repair->currentProof($game);
    $payload['news'] = ['editorial observation'];
    $raw = app(CfbSourceRevision::class)->record($game, 'boxscore', $payload, $validation);
    $disk = Storage::disk('credit-inspection');
    $reads = 0;
    $proxy = Mockery::mock($disk)->makePartial();
    $proxy->shouldReceive('get')->andReturnUsing(function ($path) use ($disk, $raw, $effective, &$reads) {
        $body = $disk->get($path);
        if ($path === $raw->source_path && ++$reads === 4) {
            DB::table('cfb_game_data_checks')->where('id', $effective['effective_check_id'])->update(['accepted_at' => null]);
        }

        return $body;
    });
    Storage::shouldReceive('disk')->with('credit-inspection')->andReturn($proxy);
    expect($repair->currentProof($game))->toBeNull()->and($reads)->toBeGreaterThanOrEqual(4)
        ->and(GameDataCheck::findOrFail($effective['effective_check_id'])->accepted_at)->toBeNull();
});
