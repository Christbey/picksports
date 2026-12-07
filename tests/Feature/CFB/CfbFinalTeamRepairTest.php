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
