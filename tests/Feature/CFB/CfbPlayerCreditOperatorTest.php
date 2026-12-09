<?php

use App\Models\CFB\GameDataCheck;
use App\Models\CFB\PlayerStat;
use App\Models\CFB\SourceAssessmentRevision;
use App\Models\CFB\TeamStat;
use App\Models\ProviderSourceFile;
use App\Services\CFB\Data\CfbOfficialPlayerCreditRepair;
use App\Services\CFB\Data\CfbPlayerCreditOperator;
use App\Services\CFB\Data\CfbPlayerCreditOperatorBoundary;
use App\Services\CFB\Data\CfbPlayerCreditTeamAdmission;
use App\Services\CFB\Data\CfbSourceRevision;
use App\Services\CFB\Data\PlayerCredit\Inspection;
use App\Services\Predictions\CanonicalPayloadHasher;
use Illuminate\Container\Container;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../../Support/CfbPlayerCreditFixtures.php';

function creditOperatorFixture(string $case): array
{
    [$game,$proposal] = creditInspectionFixture($case);
    config(['cfb_player_credit_corrections.cases.'.$game->espn_event_id.'.official_sha256' => $proposal['official_sha256'],
        'cfb_player_credit_corrections.cases.'.$game->espn_event_id.'.packet_sha256' => $proposal['packet_sha256'],
        'cfb_player_credit_source_admission.cases.'.$game->espn_event_id.'.official_sha256' => $proposal['official_sha256'],
        'cfb_player_credit_source_admission.cases.'.$game->espn_event_id.'.packet_sha256' => $proposal['packet_sha256']]);
    $payload = app(Inspection::class)->check($game, $proposal['raw_check_id'])['payload'];
    foreach ([$game->homeTeam, $game->awayTeam] as $team) {
        $values = array_fill_keys(array_diff((new TeamStat)->getFillable(), ['game_id', 'team_id', 'team_type']), null);
        TeamStat::where('game_id', $game->id)->where('team_id', $team->id)->update([...$values, 'total_yards' => 100, 'passing_yards' => 60, 'rushing_yards' => 40]);
        $payload['boxscore']['teams'][] = ['team' => ['id' => (string) $team->espn_id], 'statistics' => [['name' => 'totalYards', 'displayValue' => '100'], ['name' => 'netPassingYards', 'displayValue' => '60'], ['name' => 'rushingYards', 'displayValue' => '40']]];
    }
    $raw = app(CfbSourceRevision::class)->record($game, 'boxscore', $payload, ['state' => 'complete', 'discrepancies' => [], 'evidence' => ['synthetic_operator_fixture' => true]]);
    $proposal['raw_check_id'] = $raw->id;
    $directory = storage_path('framework/testing/cfb-credit-operator/'.bin2hex(random_bytes(8)));
    File::makeDirectory($directory, 0700, true);
    file_put_contents($directory.'/proposal.json', json_encode($proposal, JSON_THROW_ON_ERROR));

    return [$game, $proposal, $directory];
}

it('defaults to bounded read-only inspection without registrations object writes DML or downstream effects', function (string $case) {
    [$game,$proposal,$directory] = creditOperatorFixture($case);
    Queue::fake();
    $objects = Storage::disk('credit-inspection')->allFiles();
    $sources = ProviderSourceFile::count();
    $players = app(Inspection::class)->cohort($game);
    $teams = app(Inspection::class)->teamCohort($game);
    DB::enableQueryLog();
    DB::flushQueryLog();
    $status = Artisan::call('cfb:repair-player-credits', ['game' => $game->id, '--proposal' => $directory.'/proposal.json',
        '--review-reference' => app(CfbPlayerCreditOperatorBoundary::class)->reviewReference($game)]);
    $output = Artisan::output();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    $plan = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    expect($status)->toBe(0)->and($plan['state'])->toBe('inspect_only')->and(strlen($output))->toBeLessThanOrEqual(32768)
        ->and($plan['delta'])->toHaveCount(5)->and($plan['execution_target'])->toHaveKey('account_sha256')->not->toHaveKey('account')
        ->and($output)->not->toContain('object_key', 'before_cohort', 'source_path', 'primary.pdf')
        ->and(collect($queries)->contains(fn ($q) => preg_match('/\b(insert|update|delete|replace|for update)\b/i', $q['query'])))->toBeFalse()
        ->and(ProviderSourceFile::count())->toBe($sources)->and(Storage::disk('credit-inspection')->allFiles())->toBe($objects)
        ->and(app(Inspection::class)->cohort($game))->toBe($players)->and(app(Inspection::class)->teamCohort($game))->toBe($teams);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
    File::deleteDirectory($directory);
})->with(['cfb856', 'cfb7045']);

it('executes two explicit separately inspected stages and idempotent readback without raw acceptance', function (string $case) {
    [$game,$proposal,$directory] = creditOperatorFixture($case);
    $operator = app(CfbPlayerCreditOperator::class);
    $reference = app(CfbPlayerCreditOperatorBoundary::class)->reviewReference($game);
    expect(fn () => $operator->inspect($game, 'team', $reference))->toThrow(RuntimeException::class, 'Player stage');
    $plan = $operator->inspect($game, 'player', $reference, $proposal);
    file_put_contents($directory.'/plan.json', json_encode($plan, JSON_THROW_ON_ERROR));
    $arguments = ['game' => $game->id, '--stage' => 'player', '--proposal' => $directory.'/proposal.json', '--review-reference' => $reference,
        '--target-plan' => $directory.'/plan.json', '--fingerprint' => $plan['fingerprint'], '--apply' => true];
    expect(Artisan::call('cfb:repair-player-credits', $arguments))->toBe(0);
    $applied = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($applied['outcome'])->toBe('applied')->and($applied['rows_written'])->toBe($case === 'cfb856' ? 2 : 1)
        ->and($applied['readback'])->toBe('committed_stage_verified')->and(app(CfbPlayerCreditTeamAdmission::class)->currentProof($game))->toBeNull();
    $before = app(Inspection::class)->cohort($game);
    $objects = Storage::disk('credit-inspection')->allFiles();
    $sources = ProviderSourceFile::all()->map->getRawOriginal()->all();
    expect(Artisan::call('cfb:repair-player-credits', $arguments))->toBe(0)->and(json_decode(Artisan::output(), true)['outcome'])->toBe('qualified_retained')
        ->and(app(Inspection::class)->cohort($game))->toBe($before)->and(Storage::disk('credit-inspection')->allFiles())->toBe($objects)
        ->and(ProviderSourceFile::all()->map->getRawOriginal()->all())->toBe($sources);
    $readback = $operator->inspect($game, 'player', $reference, $proposal);
    expect($readback['state'])->toBe('already_applied')->and($readback['fingerprint'])->toBe($plan['fingerprint']);
    // A real interruption is represented here: no team receipt exists until a distinct fresh plan and call.
    $teamPlan = $operator->inspect($game, 'team', $reference);
    file_put_contents($directory.'/team.json', json_encode($teamPlan, JSON_THROW_ON_ERROR));
    $teamArguments = ['game' => $game->id, '--stage' => 'team', '--review-reference' => $reference, '--target-plan' => $directory.'/team.json', '--fingerprint' => $teamPlan['fingerprint'], '--apply' => true];
    expect(Artisan::call('cfb:repair-player-credits', $teamArguments))->toBe(0)->and(app(CfbPlayerCreditTeamAdmission::class)->currentProof($game))->not->toBeNull()
        ->and(GameDataCheck::where('component', 'boxscore')->whereNotNull('accepted_at')->count())->toBe(0)
        ->and(Artisan::call('cfb:repair-player-credits', $teamArguments))->toBe(0)->and(json_decode(Artisan::output(), true)['outcome'])->toBe('qualified_retained');
    expect(fn () => app(CfbOfficialPlayerCreditRepair::class)->apply($game, $proposal, $plan['fingerprint']))->toThrow(RuntimeException::class, CfbOfficialPlayerCreditRepair::BLOCK);
    File::deleteDirectory($directory);
})->with(['cfb856', 'cfb7045']);

it('refuses unknown target keys case stage reference provenance and fingerprints before candidate staging', function (string $change) {
    [$game,$proposal,$directory] = creditOperatorFixture('cfb7045');
    $operator = app(CfbPlayerCreditOperator::class);
    $ref = app(CfbPlayerCreditOperatorBoundary::class)->reviewReference($game);
    $plan = $operator->inspect($game, 'player', $ref, $proposal);
    match ($change) {
        'unknown key' => $plan['accept_everything'] = true,'case' => $plan['game_id'] = 856,'stage' => $plan['stage'] = 'other',
        'reference' => $plan['review_reference'] = 'unreviewed','target' => $plan['execution_target']['database'] = 'production',
        'target extra' => $plan['execution_target']['unexpected'] = true,'code' => $plan['execution_target']['code_revision'] = 'different',
        'fingerprint' => $plan['fingerprint'] = str_repeat('0', 64),'delta' => $plan['delta'][0][3] = 0,'counts' => $plan['counts']['player_rows'] = 499,
    };
    file_put_contents($directory.'/bad.json', json_encode($plan, JSON_THROW_ON_ERROR));
    $objects = Storage::disk('credit-inspection')->allFiles();
    $before = app(Inspection::class)->cohort($game);
    expect(Artisan::call('cfb:repair-player-credits', ['game' => $game->id, '--proposal' => $directory.'/does-not-exist.json', '--primary' => $directory.'/does-not-exist.pdf',
        '--review-reference' => $ref, '--target-plan' => $directory.'/bad.json', '--fingerprint' => $plan['fingerprint'], '--apply' => true]))->toBe(1)
        ->and(json_decode(Artisan::output(), true)['next'])->toBe('inspect_readback_before_any_retry')
        ->and(Storage::disk('credit-inspection')->allFiles())->toBe($objects)->and(app(Inspection::class)->cohort($game))->toBe($before);
    File::deleteDirectory($directory);
})->with(['unknown key', 'case', 'stage', 'reference', 'target', 'target extra', 'code', 'fingerprint', 'delta', 'counts']);

it('refuses unknown duplicate or cross-case proposal inputs before reading primary bytes', function (string $change) {
    [$game,$proposal,$directory] = creditOperatorFixture('cfb7045');
    match ($change) {
        'unknown' => $proposal['force'] = true,'duplicate' => $proposal['operations'][1] = $proposal['operations'][0],'case' => $proposal['case'] = 'cfb856'
    };
    file_put_contents($directory.'/bad.json', json_encode($proposal, JSON_THROW_ON_ERROR));
    expect(Artisan::call('cfb:repair-player-credits', ['game' => $game->id, '--proposal' => $directory.'/bad.json', '--primary' => $directory.'/missing.pdf',
        '--review-reference' => app(CfbPlayerCreditOperatorBoundary::class)->reviewReference($game)]))->toBe(1)
        ->and(GameDataCheck::where('component', 'player_credit')->count())->toBe(0);
    File::deleteDirectory($directory);
})->with(['unknown', 'duplicate', 'case']);

it('reports uncertain postcommit failure and requires readback instead of blind repeated writes', function () {
    [$game,$proposal,$directory] = creditOperatorFixture('cfb7045');
    $operator = app(CfbPlayerCreditOperator::class);
    $ref = app(CfbPlayerCreditOperatorBoundary::class)->reviewReference($game);
    $plan = $operator->inspect($game, 'player', $ref, $proposal);
    file_put_contents($directory.'/plan.json', json_encode($plan, JSON_THROW_ON_ERROR));
    $args = ['game' => $game->id, '--proposal' => $directory.'/proposal.json', '--review-reference' => $ref, '--target-plan' => $directory.'/plan.json', '--fingerprint' => $plan['fingerprint'], '--apply' => true];
    $original = DB::connection()->getEventDispatcher();
    $dispatcher = clone $original;
    $lost = false;
    $dispatcher->listen(TransactionCommitted::class, function ($event) use (&$lost) {
        if (! $lost && $event->connection->transactionLevel() === 0 && GameDataCheck::where('component', 'player_credit')->whereNotNull('accepted_at')->exists()) {
            $lost = true;
            throw new RuntimeException('Synthetic lost response after physical commit');
        }
    });
    DB::connection()->setEventDispatcher($dispatcher);
    try {
        expect(Artisan::call('cfb:repair-player-credits', $args))->toBe(1)->and(json_decode(Artisan::output(), true)['next'])->toBe('inspect_readback_before_any_retry');
    } finally {
        DB::connection()->setEventDispatcher($original);
    }
    expect($lost)->toBeTrue()->and(PlayerStat::where('game_id', $game->id)->value('passing_yards'))->toBeNull();
    $readback = $operator->inspect($game->fresh(), 'player', $ref, $proposal);
    expect($readback['state'])->toBe('already_applied')->and($readback['footprint']['player_stat_rows_max'])->toBe(0)
        ->and($readback['footprint']['provenance_sources_max'])->toBe(0)->and($readback['fingerprint'])->toBe($plan['fingerprint'])
        ->and(Artisan::call('cfb:repair-player-credits', $args))->toBe(0)->and(json_decode(Artisan::output(), true)['outcome'])->toBe('qualified_retained');
    File::deleteDirectory($directory);
});

it('keeps a failed separate team stage from undoing the already committed player decision', function () {
    [$game,$proposal,$directory] = creditOperatorFixture('cfb856');
    $operator = app(CfbPlayerCreditOperator::class);
    $ref = app(CfbPlayerCreditOperatorBoundary::class)->reviewReference($game);
    $player = $operator->inspect($game, 'player', $ref, $proposal);
    $operator->apply($game, $player, $player['fingerprint'], $proposal);
    $team = $operator->inspect($game, 'team', $ref);
    TeamStat::where('game_id', $game->id)->where('team_id', $game->home_team_id)->update(['passing_yards' => 61]);
    expect(fn () => $operator->apply($game, $team, $team['fingerprint']))->toThrow(RuntimeException::class)
        ->and(PlayerStat::where('game_id', $game->id)->where('player_id', 528)->value('receiving_yards'))->toBe(52)
        ->and(GameDataCheck::where('component', 'team_projection')->count())->toBe(0);
    File::deleteDirectory($directory);
});

it('rejects nonconsole capability invocation before any source IO', function () {
    [$game,$proposal,$directory] = creditOperatorFixture('cfb7045');
    $operator = app(CfbPlayerCreditOperator::class);
    $ref = app(CfbPlayerCreditOperatorBoundary::class)->reviewReference($game);
    $plan = $operator->inspect($game, 'player', $ref, $proposal);
    $application = app();
    $web = Mockery::mock(Application::class);
    $web->shouldReceive('runningInConsole')->andReturn(false);
    Container::setInstance($web);
    try {
        expect(fn () => (new CfbPlayerCreditOperatorBoundary(new CanonicalPayloadHasher))->assert($game, 'player', $plan))->toThrow(RuntimeException::class, 'real console');
    } finally {
        Container::setInstance($application);
    }
    expect(GameDataCheck::where('component', 'player_credit')->count())->toBe(0);
    File::deleteDirectory($directory);
});

it('rejects unknown declaration history and forged zero-write state instead of reviving or mutating it', function () {
    [$game,$proposal,$directory] = creditOperatorFixture('cfb7045');
    $operator = app(CfbPlayerCreditOperator::class);
    $ref = app(CfbPlayerCreditOperatorBoundary::class)->reviewReference($game);
    $plan = $operator->inspect($game, 'player', $ref, $proposal);
    $forged = $plan;
    $forged['state'] = 'already_applied';
    $forged['footprint'] = app(CfbPlayerCreditOperatorBoundary::class)->footprint($game, 'player', 'already_applied');
    expect(fn () => $operator->apply($game, $forged, $forged['fingerprint'], $proposal))->toThrow(RuntimeException::class, 'Zero-write readback');
    GameDataCheck::create(['game_id' => $game->id, 'component' => 'player_credit', 'validator_version' => 'legacy', 'source_hash' => str_repeat('a', 64), 'source_path' => 'unobserved.json', 'state' => 'complete', 'discrepancies' => [], 'evidence' => []]);
    expect(fn () => $operator->inspect($game, 'player', $ref, $proposal))->toThrow(RuntimeException::class, 'Unqualified existing')
        ->and(fn () => $operator->apply($game, $plan, $plan['fingerprint'], $proposal))->toThrow(RuntimeException::class, 'Unqualified existing')
        ->and(PlayerStat::where('game_id', $game->id)->value('passing_yards'))->toBe(3);
    File::deleteDirectory($directory);
});

it('rechecks operator admission after acquiring the Game fence before SQL effects', function () {
    [$game,$proposal,$directory] = creditOperatorFixture('cfb7045');
    $operator = app(CfbPlayerCreditOperator::class);
    $ref = app(CfbPlayerCreditOperatorBoundary::class)->reviewReference($game);
    $plan = $operator->inspect($game, 'player', $ref, $proposal);
    $original = DB::connection()->getEventDispatcher();
    $dispatcher = clone $original;
    $changed = false;
    $dispatcher->listen(QueryExecuted::class, function ($event) use ($game, &$changed) {
        if (! $changed && str_contains($event->sql, 'cfb_games') && (str_contains(strtolower($event->sql), 'for update') || DB::transactionLevel() > 0)) {
            $changed = true;
            GameDataCheck::create(['game_id' => $game->id, 'component' => 'player_credit', 'validator_version' => 'legacy', 'source_hash' => str_repeat('b', 64), 'source_path' => 'unobserved.json', 'state' => 'partial', 'discrepancies' => [], 'evidence' => []]);
        }
    });
    DB::connection()->setEventDispatcher($dispatcher);
    try {
        expect(fn () => $operator->apply($game, $plan, $plan['fingerprint'], $proposal))->toThrow(RuntimeException::class, 'Unqualified existing');
    } finally {
        DB::connection()->setEventDispatcher($original);
    }
    expect($changed)->toBeTrue()->and(GameDataCheck::where('component', 'player_credit')->count())->toBe(0)
        ->and(PlayerStat::where('game_id', $game->id)->value('passing_yards'))->toBe(3);
    File::deleteDirectory($directory);
});

it('bounds unknown stage error output without reading source inputs or writing SQL', function () {
    [$game,$proposal,$directory] = creditOperatorFixture('cfb7045');
    $objects = Storage::disk('credit-inspection')->allFiles();
    DB::enableQueryLog();
    DB::flushQueryLog();
    $status = Artisan::call('cfb:repair-player-credits', ['game' => $game->id, '--stage' => str_repeat('invalid', 15000), '--proposal' => $directory.'/missing.json', '--primary' => $directory.'/missing.pdf']);
    $output = Artisan::output();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    expect($status)->toBe(1)->and(strlen($output))->toBeLessThan(1024)->and(json_decode($output, true)['stage'])->toBe('unknown')
        ->and($queries)->toBe([])->and(Storage::disk('credit-inspection')->allFiles())->toBe($objects);
    File::deleteDirectory($directory);
});

it('accepts exact local primary bytes then refuses oversized or same-sized changed bytes without staging', function () {
    [$game,$proposal,$directory] = creditOperatorFixture('cfb7045');
    $body = Storage::disk('credit-inspection')->get('primary.pdf');
    config(['cfb_player_credit_corrections.cases.'.$game->espn_event_id.'.primary.bytes' => strlen($body)]);
    $proposal['official_source_file_id'] = null;
    file_put_contents($directory.'/candidate.json', json_encode($proposal, JSON_THROW_ON_ERROR));
    file_put_contents($directory.'/candidate.pdf', $body);
    $args = ['game' => $game->id, '--proposal' => $directory.'/candidate.json', '--primary' => $directory.'/candidate.pdf', '--review-reference' => app(CfbPlayerCreditOperatorBoundary::class)->reviewReference($game)];
    $objects = Storage::disk('credit-inspection')->allFiles();
    $sources = ProviderSourceFile::count();
    expect(Artisan::call('cfb:repair-player-credits', $args))->toBe(0);
    file_put_contents($directory.'/candidate.pdf', $body.'grows');
    expect(Artisan::call('cfb:repair-player-credits', $args))->toBe(1);
    file_put_contents($directory.'/candidate.pdf', substr($body, 0, -1).'X');
    expect(Artisan::call('cfb:repair-player-credits', $args))->toBe(1)
        ->and(ProviderSourceFile::count())->toBe($sources)->and(Storage::disk('credit-inspection')->allFiles())->toBe($objects)
        ->and(GameDataCheck::where('component', 'player_credit')->count())->toBe(0);
    File::deleteDirectory($directory);
});

it('preserves a preexisting raw acceptance marker and immutable head through both operator stages', function () {
    [$game,$proposal,$directory] = creditOperatorFixture('cfb7045');
    $raw = GameDataCheck::findOrFail($proposal['raw_check_id']);
    $raw->update(['accepted_at' => now()]);
    $before = $raw->fresh()->getRawOriginal();
    $head = SourceAssessmentRevision::where('game_data_check_id', $raw->id)->orderByDesc('id')->firstOrFail()->getRawOriginal();
    $operator = app(CfbPlayerCreditOperator::class);
    $ref = app(CfbPlayerCreditOperatorBoundary::class)->reviewReference($game);
    $player = $operator->inspect($game, 'player', $ref, $proposal);
    $result = $operator->apply($game, $player, $player['fingerprint'], $proposal);
    $team = $operator->inspect($game, 'team', $ref);
    $second = $operator->apply($game, $team, $team['fingerprint']);
    expect($result['raw_boxscore_acceptance_changed'])->toBeFalse()->and($second['raw_boxscore_acceptance_changed'])->toBeFalse()
        ->and($raw->fresh()->getRawOriginal())->toBe($before)
        ->and(SourceAssessmentRevision::where('game_data_check_id', $raw->id)->orderByDesc('id')->firstOrFail()->getRawOriginal())->toBe($head);
    File::deleteDirectory($directory);
});

it('never advertises or reapplies an old execution fingerprint through read-only editorial continuity', function () {
    [$game, $proposal] = creditOperatorFixture('cfb7045');
    config(['cfb_player_credit_continuity.enabled' => true]);
    $operator = app(CfbPlayerCreditOperator::class);
    $boundary = app(CfbPlayerCreditOperatorBoundary::class);
    $reference = $boundary->reviewReference($game);
    $plan = $operator->inspect($game, 'player', $reference, $proposal);
    expect($operator->apply($game, $plan, $plan['fingerprint'], $proposal)['outcome'])->toBe('applied');
    $team = $operator->inspect($game, 'team', $reference);
    expect($operator->apply($game, $team, $team['fingerprint'])['outcome'])->toBe('applied');
    expect($operator->inspect($game, 'player', $reference, $proposal)['state'])->toBe('already_applied');
    $target = app(CfbOfficialPlayerCreditRepair::class)->executionTarget($game);
    $payload = app(Inspection::class)->check($game, $proposal['raw_check_id'])['payload'];
    $payload['news'] = ['new editorial observation'];
    $raw = app(CfbSourceRevision::class)->record($game, 'boxscore', $payload,
        ['state' => 'complete', 'discrepancies' => [], 'evidence' => ['synthetic_operator_fixture' => true]]);
    expect(app(CfbOfficialPlayerCreditRepair::class)->currentProof($game))->not->toBeNull()
        ->and(app(CfbOfficialPlayerCreditRepair::class)->executionTarget($game))->toBe($target);
    $before = [ProviderSourceFile::count(), SourceAssessmentRevision::count(), app(Inspection::class)->cohort($game), Storage::disk('credit-inspection')->allFiles()];
    expect(fn () => $operator->inspect($game, 'player', $reference, $proposal))->toThrow(RuntimeException::class)
        ->and(fn () => $operator->inspect($game, 'team', $reference))->toThrow(RuntimeException::class)
        ->and(fn () => $operator->apply($game, $plan, $plan['fingerprint'], $proposal))->toThrow(RuntimeException::class)
        ->and(fn () => $operator->apply($game, $team, $team['fingerprint']))->toThrow(RuntimeException::class);
    // Even an attempted source-pin reattachment cannot turn the old decision into a write plan.
    $plan['source_pins']['raw_boxscore_sha256'] = $raw->source_hash;
    expect(fn () => $boundary->assert($game, 'player', $plan))->toThrow(RuntimeException::class)
        ->and([ProviderSourceFile::count(), SourceAssessmentRevision::count(), app(Inspection::class)->cohort($game), Storage::disk('credit-inspection')->allFiles()])->toBe($before);
});
