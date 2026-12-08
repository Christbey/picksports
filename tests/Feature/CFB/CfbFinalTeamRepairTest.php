<?php

use App\Models\CFB\GameDataCheck;
use App\Models\CFB\Team;
use App\Models\CFB\TeamStat;
use App\Models\ProviderSourceFile;
use App\Services\CFB\Data\CfbFinalTeamRepair;
use App\Services\CFB\Data\CfbPlayerCreditOperator;
use App\Services\CFB\Data\CfbPlayerCreditOperatorBoundary;
use App\Services\CFB\Data\CfbPlayerCreditTeamAdmission;
use App\Services\CFB\Data\CfbSourceRevision;
use App\Services\CFB\Data\PlayerCredit\Inspection;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../../Support/CfbTeamRepairFixtures.php';

function teamRepairReference(): string
{
    return config('cfb_team_repairs.401874049.review_reference');
}

it('inspects exactly the thirty public scalars without writes staging acceptance or downstream effects', function () {
    [$game, $raw] = teamRepairFixture();
    $service = app(CfbFinalTeamRepair::class);
    $objects = Storage::disk('credit-inspection')->allFiles();
    $sources = ProviderSourceFile::count();
    Queue::fake();
    DB::enableQueryLog();
    DB::flushQueryLog();
    $plan = $service->inspect($game, teamRepairReference());
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    $facts = json_decode(file_get_contents(__DIR__.'/../../Support/CfbTeamRepairPublicScalars.json'), true);
    expect($plan['delta'])->toBe($facts['operations'])->toHaveCount(30)
        ->and($plan['state'])->toBe('inspect_only')->and($plan['footprint']['team_fields_max'])->toBe(30)
        ->and(collect($queries)->contains(fn ($q) => preg_match('/\b(insert|update|delete|replace|for update)\b/i', $q['query'])))->toBeFalse()
        ->and(ProviderSourceFile::count())->toBe($sources)->and(Storage::disk('credit-inspection')->allFiles())->toBe($objects)
        ->and($raw->fresh()->accepted_at)->toBeNull()->and(strlen(json_encode($plan)))->toBeLessThan(32768);
    expect(fn () => app(CfbPlayerCreditTeamAdmission::class)->inspect($game, $raw->id))->toThrow(RuntimeException::class, 'matching raw');
    Http::assertNothingSent();
    Queue::assertNothingPushed();
});

it('atomically repairs only the exact thirty fields preserves full cohorts and is idempotent', function () {
    [$game, $raw] = teamRepairFixture();
    $service = app(CfbFinalTeamRepair::class);
    $plan = $service->inspect($game, teamRepairReference());
    $before = app(Inspection::class)->teamCohort($game);
    $players = app(Inspection::class)->cohort($game);
    $rawBefore = $raw->fresh()->getRawOriginal();
    $result = $service->applyForOperator($game, $plan, $plan['fingerprint']);
    $expected = $before;
    foreach ($expected as &$row) {
        foreach ($plan['delta'] as $op) {
            if ($op['team_id'] === $row['team_id']) {
                $row[$op['field']] = $op['after'];
            }
        }
    }
    unset($row);
    expect($result['outcome'])->toBe('applied')->and($result['fields_written'])->toBe(30)
        ->and(app(Inspection::class)->teamCohort($game))->toBe($expected)->and(app(Inspection::class)->cohort($game))->toBe($players)
        ->and($raw->fresh()->getRawOriginal())->toBe($rawBefore)->and($service->currentProof($game))->not->toBeNull();
    expect(app(CfbPlayerCreditTeamAdmission::class)->inspect($game, $raw->id))->toHaveKey('fingerprint');
    $objects = Storage::disk('credit-inspection')->allFiles();
    $sources = ProviderSourceFile::count();
    expect($service->applyForOperator($game, $plan, $plan['fingerprint'])['rows_written'])->toBe(0)
        ->and(Storage::disk('credit-inspection')->allFiles())->toBe($objects)->and(ProviderSourceFile::count())->toBe($sources);
});

it('refuses changed source scalar optional field preimage wrong review and source size without staging', function (string $kind) {
    [$game] = teamRepairFixture();
    $service = app(CfbFinalTeamRepair::class);
    $objects = Storage::disk('credit-inspection')->allFiles();
    if ($kind === 'optional') {
        TeamStat::where('game_id', 7045)->where('team_id', 114)->update(['fumbles' => 0]);
    } elseif ($kind === 'preimage') {
        TeamStat::where('game_id', 7045)->where('team_id', 114)->update(['total_yards' => 133]);
    } elseif ($kind === 'size') {
        config(['cfb_team_repairs.401874049.source_bytes' => 1]);
    } elseif ($kind === 'source') {
        config(['cfb_team_repairs.401874049.source_sha256' => str_repeat('a', 64)]);
    }
    expect(fn () => $service->inspect($game, $kind === 'review' ? 'unknown' : teamRepairReference()))->toThrow(RuntimeException::class)
        ->and(Storage::disk('credit-inspection')->allFiles())->toBe($objects)
        ->and(GameDataCheck::where('component', 'team_repair')->count())->toBe(0);
})->with(['optional', 'preimage', 'size', 'source', 'review']);

it('refuses a player decision before team prerequisite and a changed approved plan before writes', function () {
    [$game, $raw] = teamRepairFixture();
    $service = app(CfbFinalTeamRepair::class);
    $plan = $service->inspect($game, teamRepairReference());
    $plan['footprint']['team_rows_max'] = 3;
    expect(fn () => $service->applyForOperator($game, $plan, $plan['fingerprint']))->toThrow(RuntimeException::class, 'plan differs');
    GameDataCheck::create(['game_id' => 7045, 'component' => 'player_credit', 'source_hash' => str_repeat('d', 64), 'source_path' => 'synthetic', 'validator_version' => 'synthetic', 'state' => 'partial', 'discrepancies' => [], 'evidence' => []]);
    expect(fn () => $service->inspect($game, teamRepairReference()))->toThrow(RuntimeException::class, 'precede');
});

it('uses default inspect and explicit bounded CLI apply with sanitized refusals', function () {
    [$game] = teamRepairFixture();
    expect(Artisan::call('cfb:repair-final-team-stats', ['game' => 7045, '--review-reference' => teamRepairReference()]))->toBe(0);
    $plan = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($plan['state'])->toBe('inspect_only')->and(Artisan::output())->not->toContain('object_key', 'before_team_cohort', 'preserved', 'account":"');
    $path = tempnam(sys_get_temp_dir(), 'cfb-team-plan-');
    try {
        file_put_contents($path, json_encode($plan, JSON_THROW_ON_ERROR));
        expect(Artisan::call('cfb:repair-final-team-stats', ['game' => 7045, '--review-reference' => teamRepairReference(), '--apply' => true, '--target-plan' => $path, '--fingerprint' => $plan['fingerprint']]))->toBe(0);
        expect(json_decode(Artisan::output(), true)['outcome'])->toBe('applied');
        file_put_contents($path, str_repeat('x', 32769));
        expect(Artisan::call('cfb:repair-final-team-stats', ['game' => 7045, '--review-reference' => teamRepairReference(), '--apply' => true, '--target-plan' => $path, '--fingerprint' => $plan['fingerprint']]))->toBe(1);
        expect(strlen(Artisan::output()))->toBeLessThan(1024)->and(Artisan::output())->not->toContain($path);
    } finally {
        unlink($path);
    }
});

it('rolls back both team rows and SQL provenance after a late player callback mutates an unowned field', function () {
    [$game, $raw] = teamRepairFixture();
    $service = app(CfbFinalTeamRepair::class);
    $plan = $service->inspect($game, teamRepairReference());
    $before = app(Inspection::class)->teamCohort($game);
    $players = app(Inspection::class)->cohort($game);
    // Recording effective check is late in the outer transaction; its real model callback mutates an unowned player.
    $armed = true;
    GameDataCheck::created(function ($check) use (&$armed) {
        if ($armed && $check->component === 'team_repair') {
            $armed = false;
            DB::table('cfb_player_stats')->where('game_id', 7045)->update(['passing_yards' => 88]);
        }
    });
    try {
        expect(fn () => $service->applyForOperator($game, $plan, $plan['fingerprint']))->toThrow(RuntimeException::class)
            ->and(app(Inspection::class)->teamCohort($game))->toBe($before)->and(app(Inspection::class)->cohort($game))->toBe($players)
            ->and(GameDataCheck::where('component', 'team_repair')->count())->toBe(0);
    } finally {
        GameDataCheck::flushEventListeners();
        GameDataCheck::clearBootedModels();
    }
});

it('seals late team identity and receipt revocation and ignores only ordinary Game updated bookkeeping', function (string $kind) {
    [$game] = teamRepairFixture();
    $service = app(CfbFinalTeamRepair::class);
    $plan = $service->inspect($game, teamRepairReference());
    $service->applyForOperator($game, $plan, $plan['fingerprint']);
    if ($kind === 'bookkeeping') {
        DB::table('cfb_games')->where('id', 7045)->update(['updated_at' => '2026-12-09 00:00:00']);
        expect($service->currentProof($game->fresh()))->not->toBeNull();
        // Intended subsequent player-credit changes do not invalidate independent repaired team facts.
        DB::table('cfb_player_stats')->where('game_id', 7045)->update(['passing_yards' => null]);
        expect($service->currentProof($game->fresh()))->not->toBeNull();

        return;
    }
    $armed = true;
    Team::retrieved(function ($team) use (&$armed, $kind) {
        if ($armed && $team->id === 114) {
            $armed = false;
            if ($kind === 'identity') {
                DB::table('cfb_teams')->where('id', 114)->update(['espn_id' => 'wrong']);
            } else {
                DB::table('cfb_game_data_checks')->where('component', 'team_repair')->update(['accepted_at' => null]);
            }
        }
    });
    try {
        expect($service->currentProof($game))->toBeNull();
    } finally {
        Team::flushEventListeners();
        Team::clearBootedModels();
    }
})->with(['identity', 'revoke', 'bookkeeping']);

it('preserves a preexisting immutable raw acceptance and survives an uncertain commit by readback without reapplying', function () {
    [$game, $raw] = teamRepairFixture();
    $raw->update(['accepted_at' => now()]);
    $before = $raw->fresh()->getRawOriginal();
    $service = app(CfbFinalTeamRepair::class);
    $plan = $service->inspect($game, teamRepairReference());
    $armed = true;
    Event::listen(TransactionCommitted::class, function ($event) use (&$armed) {
        if ($armed && $event->connection->transactionLevel() === 0 && GameDataCheck::where('component', 'team_repair')->exists()) {
            $armed = false;
            throw new RuntimeException('synthetic lost commit acknowledgement');
        }
    });
    try {
        expect(fn () => $service->applyForOperator($game, $plan, $plan['fingerprint']))->toThrow(RuntimeException::class, 'lost commit acknowledgement');
        expect($service->currentProof($game))->not->toBeNull()->and($raw->fresh()->getRawOriginal())->toBe($before);
        expect($service->applyForOperator($game, $plan, $plan['fingerprint'])['rows_written'])->toBe(0)
            ->and(GameDataCheck::where('component', 'team_repair')->count())->toBe(1);
    } finally {
        Event::forget(TransactionCommitted::class);
    }
});

it('supports team prerequisite then freshly planned player repair then independent team admission without invalidating repaired team proof', function () {
    [$game, $raw, $payload, $proposal] = teamRepairFixture();
    foreach (['cfb_player_credit_corrections.cases.', 'cfb_player_credit_source_admission.cases.'] as $prefix) {
        config([$prefix.$game->espn_event_id.'.official_sha256' => $proposal['official_sha256'], $prefix.$game->espn_event_id.'.packet_sha256' => $proposal['packet_sha256']]);
    }
    $repair = app(CfbFinalTeamRepair::class);
    $plan = $repair->inspect($game, teamRepairReference());
    $repair->applyForOperator($game, $plan, $plan['fingerprint']);
    $operator = app(CfbPlayerCreditOperator::class);
    $reference = app(CfbPlayerCreditOperatorBoundary::class)->reviewReference($game);
    $player = $operator->inspect($game, 'player', $reference, $proposal);
    expect($operator->apply($game, $player, $player['fingerprint'], $proposal)['outcome'])->toBe('applied');
    $team = $operator->inspect($game, 'team', $reference);
    expect($operator->apply($game, $team, $team['fingerprint'])['outcome'])->toBe('applied');
    $rows = app(Inspection::class)->teamCohort($game);
    $sources = ProviderSourceFile::count();
    $objects = Storage::disk('credit-inspection')->allFiles();
    DB::enableQueryLog();
    DB::flushQueryLog();
    expect($repair->currentProof($game))->not->toBeNull()->and($repair->inspect($game, teamRepairReference())['state'])->toBe('already_applied');
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    expect(collect($queries)->contains(fn ($q) => preg_match('/\b(insert|update|delete|replace|for update)\b/i', $q['query'])))->toBeFalse()
        ->and(app(Inspection::class)->teamCohort($game))->toBe($rows)->and(ProviderSourceFile::count())->toBe($sources)
        ->and(Storage::disk('credit-inspection')->allFiles())->toBe($objects);
    expect($repair->applyForOperator($game, $plan, $plan['fingerprint'])['rows_written'])->toBe(0);
});

it('refuses target provenance changes and later unknown raw source families rather than reuse the old reviewed head', function () {
    [$game] = teamRepairFixture();
    $repair = app(CfbFinalTeamRepair::class);
    $plan = $repair->inspect($game, teamRepairReference());
    $saved = config('app.code_version');
    config(['app.code_version' => str_repeat('e', 40)]);
    expect(fn () => $repair->applyForOperator($game, $plan, $plan['fingerprint']))->toThrow(RuntimeException::class, 'target/code');
    config(['app.code_version' => $saved]);
    app(CfbSourceRevision::class)->record($game, 'boxscore', ['unsupported' => true], ['state' => 'partial', 'discrepancies' => ['unsupported'], 'evidence' => []], validatorVersion: 'future-family');
    expect(fn () => $repair->inspect($game, teamRepairReference()))->toThrow(RuntimeException::class, 'Supported current');
});

function teamEquivalentObservation($game, array $payload, string $marker, array $validation = []): GameDataCheck
{
    $payload['unrelated_provider_observation'] = $marker;

    return app(CfbSourceRevision::class)->record($game, 'boxscore', $payload,
        ['state' => 'complete', 'discrepancies' => [], 'evidence' => ['synthetic_equivalent_team_source' => true], ...$validation]);
}

it('uses authenticated reference and independent equivalent current bytes for only the exact thirty team changes', function () {
    [$game, $anchor, $payload] = teamRepairFixture();
    $reference = config('cfb_team_repairs.401874049.reviewed_reference');
    $current = teamEquivalentObservation($game, $payload, 'different nonteam bytes');
    $repair = app(CfbFinalTeamRepair::class);
    $plan = $repair->inspect($game, teamRepairReference());
    expect($plan['source_pins']['reviewed_reference']['receipt_id'])->toBe($reference['receipt_id'])
        ->and($plan['source_pins']['executed_observation']['check_id'])->toBe($current->id)
        ->and($plan['source_pins']['executed_observation']['sha256'])->not->toBe($anchor->source_hash)
        ->and($plan['current_readback'])->toBeNull();
    $players = app(Inspection::class)->cohort($game);
    expect($repair->applyForOperator($game, $plan, $plan['fingerprint'])['fields_written'])->toBe(30)
        ->and(app(Inspection::class)->cohort($game))->toBe($players)
        ->and($anchor->fresh()->accepted_at)->toBeNull()->and($current->fresh()->accepted_at)->toBeNull()
        ->and(app(CfbPlayerCreditTeamAdmission::class)->currentProof($game))->toBeNull();
});

it('refuses a planned head after an equivalent source advance before staging and requires a fresh fingerprint', function () {
    [$game, $anchor, $payload] = teamRepairFixture();
    $repair = app(CfbFinalTeamRepair::class);
    $plan = $repair->inspect($game, teamRepairReference());
    teamEquivalentObservation($game, $payload, 'head advanced');
    $objects = Storage::disk('credit-inspection')->allFiles();
    $before = app(Inspection::class)->teamCohort($game);
    expect(fn () => $repair->applyForOperator($game, $plan, $plan['fingerprint']))->toThrow(RuntimeException::class)
        ->and(Storage::disk('credit-inspection')->allFiles())->toBe($objects)
        ->and(app(Inspection::class)->teamCohort($game))->toBe($before);
    expect($repair->inspect($game, teamRepairReference())['fingerprint'])->not->toBe($plan['fingerprint']);
});

it('keeps executed history immutable while new equivalent read evidence has its own binding and no authority to replay', function () {
    [$game, $anchor, $payload] = teamRepairFixture();
    $repair = app(CfbFinalTeamRepair::class);
    $plan = $repair->inspect($game, teamRepairReference());
    $repair->applyForOperator($game, $plan, $plan['fingerprint']);
    $original = $repair->currentProof($game);
    $oldReadback = $repair->inspect($game, teamRepairReference());
    $current = teamEquivalentObservation($game, $payload, 'later player or nonteam evidence');
    $files = ProviderSourceFile::count();
    $checks = GameDataCheck::count();
    $objects = Storage::disk('credit-inspection')->allFiles();
    DB::enableQueryLog();
    DB::flushQueryLog();
    $proof = $repair->currentProof($game);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    expect($proof)->not->toBeNull()->and($proof['execution_fingerprint'])->toBe($original['execution_fingerprint'])
        ->and($proof['receipt_id'])->toBe($original['receipt_id'])->and($proof['document'])->toBe($original['document'])
        ->and($proof['current_equivalence']['current_observation']['check_id'])->toBe($current->id)
        ->and($proof['document']['source']['raw']['check_id'])->toBe($anchor->id)
        ->and(collect($queries)->contains(fn ($q) => preg_match('/\b(insert|update|delete|replace|for update)\b/i', $q['query'])))->toBeFalse();
    expect(fn () => $repair->applyForOperator($game, $plan, $plan['fingerprint']))->toThrow(RuntimeException::class)
        ->and(fn () => $repair->applyForOperator($game, $oldReadback, $oldReadback['fingerprint']))->toThrow(RuntimeException::class);
    $fresh = $repair->inspect($game, teamRepairReference());
    expect($fresh['fingerprint'])->toBe($plan['fingerprint'])->and($fresh['footprint']['team_rows_max'])->toBe(0)
        ->and($fresh['source_pins']['executed_observation']['check_id'])->toBe($anchor->id)
        ->and($fresh['current_readback']['scope'])->toBe('ephemeral_read_only_not_execution_reattachment')
        ->and($fresh['current_readback']['binding_sha256'])->not->toBe($oldReadback['current_readback']['binding_sha256'])
        ->and($repair->applyForOperator($game, $fresh, $fresh['fingerprint'])['rows_written'])->toBe(0)
        ->and(ProviderSourceFile::count())->toBe($files)->and(GameDataCheck::count())->toBe($checks)
        ->and(Storage::disk('credit-inspection')->allFiles())->toBe($objects);
});

it('authenticates the exact historical anchor even when its same check is later reobserved', function () {
    [$game, $anchor, $payload] = teamRepairFixture();
    $pinned = config('cfb_team_repairs.401874049.reviewed_reference.receipt_id');
    teamEquivalentObservation($game, $payload, 'intermediate head');
    $reused = app(CfbSourceRevision::class)->record($game, 'boxscore', $payload, ['state' => 'complete', 'discrepancies' => [], 'evidence' => ['later_reassessment' => true]]);
    $plan = app(CfbFinalTeamRepair::class)->inspect($game, teamRepairReference());
    expect($reused->id)->toBe($anchor->id)->and($plan['source_pins']['reviewed_reference']['receipt_id'])->toBe($pinned)
        ->and($plan['source_pins']['executed_observation']['receipt_id'])->not->toBe($pinned);
});

it('refuses team differences missing optional observations and invalid required yards without fallback', function (string $kind) {
    [$game, $anchor, $payload] = teamRepairFixture();
    if ($kind === 'null_zero') {
        $payload['boxscore']['teams'][0]['statistics'][] = ['name' => 'fumbles', 'displayValue' => '0'];
    } elseif ($kind === 'yards') {
        $payload['boxscore']['teams'][0]['statistics'][0]['displayValue'] = '999';
    } else {
        $payload['boxscore']['teams'][0]['statistics'][] = ['name' => 'rushingTouchdowns', 'displayValue' => '1'];
    }
    teamEquivalentObservation($game, $payload, $kind);
    expect(fn () => app(CfbFinalTeamRepair::class)->inspect($game, teamRepairReference()))->toThrow(RuntimeException::class);
})->with(['null_zero', 'yards', 'new_optional']);

it('refuses independently tampered reference or current provenance and unknown global families', function (string $kind) {
    [$game, $anchor, $payload] = teamRepairFixture();
    $current = teamEquivalentObservation($game, $payload, 'current observation');
    $reference = config('cfb_team_repairs.401874049.reviewed_reference');
    if ($kind === 'reference_receipt') {
        DB::table('cfb_source_assessment_revisions')->where('id', $reference['receipt_id'])->update(['receipt_hash' => str_repeat('a', 64)]);
    } elseif ($kind === 'reference_body' || $kind === 'current_body') {
        $check = $kind === 'reference_body' ? $anchor : $current;
        Storage::disk('credit-inspection')->put($check->source_path, 'changed retained body');
    } elseif ($kind === 'context') {
        DB::table('cfb_games')->where('id', $game->id)->update(['home_score' => 31]);
    } else {
        app(CfbSourceRevision::class)->record($game, 'boxscore', [...$payload, 'unknown_family' => true], ['state' => 'complete', 'discrepancies' => [], 'evidence' => []], validatorVersion: 'future_unknown');
    }
    expect(fn () => app(CfbFinalTeamRepair::class)->inspect($game, teamRepairReference()))->toThrow(RuntimeException::class);
})->with(['reference_receipt', 'reference_body', 'current_body', 'context', 'family']);

it('refuses an incomplete latest assessment and does not borrow future equivalent evidence for historical proof', function () {
    [$game, $anchor, $payload] = teamRepairFixture();
    $repair = app(CfbFinalTeamRepair::class);
    $plan = $repair->inspect($game, teamRepairReference());
    $repair->applyForOperator($game, $plan, $plan['fingerprint']);
    $asOf = now()->addSecond();
    $this->travel(2)->seconds();
    try {
        teamEquivalentObservation($game, $payload, 'later observed facts');
        expect($repair->currentProof($game))->not->toBeNull()->and($repair->currentProof($game, $asOf))->toBeNull();
        teamEquivalentObservation($game, $payload, 'partial latest', ['state' => 'partial', 'discrepancies' => ['synthetic_incomplete'], 'evidence' => []]);
        expect($repair->currentProof($game))->toBeNull()
            ->and(fn () => $repair->inspect($game, teamRepairReference()))->toThrow(RuntimeException::class);
    } finally {
        $this->travelBack();
    }
});
