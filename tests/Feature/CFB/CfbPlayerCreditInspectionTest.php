<?php

use App\Models\CFB\Game;
use App\Models\CFB\GameDataCheck;
use App\Models\CFB\Player;
use App\Models\CFB\PlayerStat;
use App\Models\ProviderSourceFile;
use App\Services\CFB\Data\CfbOfficialPlayerCreditRepair;
use App\Services\CFB\Data\CfbSourceRevision;
use App\Services\CFB\Data\PlayerCredit\FieldAuthority;
use App\Services\CFB\Data\PlayerCredit\FieldState;
use App\Services\CFB\Data\PlayerCredit\Inspection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../../Support/CfbPlayerCreditFixtures.php';

it('inspects each separately bound full cohort without registration acceptance storage writes or DML', function (string $case) {
    [$game, $proposal] = creditInspectionFixture($case);
    $objects = Storage::disk('credit-inspection')->allFiles();
    DB::enableQueryLog();
    DB::flushQueryLog();
    $result = app(Inspection::class)->inspect($game, $proposal);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    expect($result['outcome'])->toBe('inspection_only')->and($result['admitted'])->toBeFalse()->and($result['apply_available'])->toBeFalse()
        ->and($result['plan']['fields'])->toHaveCount(5)
        ->and(Storage::disk('credit-inspection')->allFiles())->toBe($objects)
        ->and(collect($queries)->contains(fn ($query) => preg_match('/\b(insert|update|delete|replace|alter|create|drop|for update)\b/i', $query['query'])))->toBeFalse();
    foreach ($result['plan']['fields'] as $field) {
        expect($field['proposed_effective']['admitted'])->toBeFalse();
        if ($field['proposed_effective']['state'] === 'retired') {
            expect($field['proposed_effective']['value'])->toBeNull()->and($field['raw']['state'])->toBe('unavailable');
        }
    }
})->with(['cfb856', 'cfb7045']);

it('refuses unknown schema fields cross-game binding and invented zero retirements', function (string $change) {
    [$game, $proposal] = creditInspectionFixture('cfb856');
    match ($change) {
        'schema' => $proposal['schema'] = 'unknown',
        'extra key' => $proposal['accepted'] = true,
        'cross-game' => $proposal['case'] = 'cfb7045',
        'field' => $proposal['operations'][0]['field'] = 'made_up',
        'zero' => $proposal['operations'][0]['after'] = 0,
        'gap removed' => $proposal['source_gaps'] = [],
        'stale raw' => $proposal['raw_check_id'] = $proposal['operations'][0]['superseded_check_id'],
    };
    expect(fn () => app(Inspection::class)->inspect($game, $proposal))->toThrow(RuntimeException::class);
})->with(['schema', 'extra key', 'cross-game', 'field', 'zero', 'gap removed', 'stale raw']);

it('refuses forged mutable acceptance receipts altered archives and missing observed history', function (string $change) {
    [$game, $proposal] = creditInspectionFixture('cfb856');
    match ($change) {
        'accepted timestamp' => DB::table('cfb_game_data_checks')->where('id', $proposal['raw_check_id'])->update(['accepted_at' => now()]),
        'receipt hash' => DB::table('cfb_source_assessment_revisions')->where('game_data_check_id', $proposal['raw_check_id'])->update(['receipt_hash' => str_repeat('0', 64)]),
        'missing receipt' => DB::table('cfb_source_assessment_revisions')->where('game_data_check_id', $proposal['operations'][0]['superseded_check_id'])->delete(),
        'primary body' => Storage::disk('credit-inspection')->put('primary.pdf', 'tampered'),
    };
    expect(fn () => app(Inspection::class)->inspect($game, $proposal))->toThrow(RuntimeException::class);
})->with(['accepted timestamp', 'receipt hash', 'missing receipt', 'primary body']);

it('rejects contradictory typed states and preserves a genuine raw observed zero', function () {
    $zero = new FieldAuthority(FieldState::Observed, 0, 'raw', ['receipt_id' => 1]);
    expect($zero->toArray()['value'])->toBe(0)->and($zero->toArray()['admitted'])->toBeFalse();
    expect(fn () => new FieldAuthority(FieldState::Retired, 0, 'proposed_effective', ['receipt_id' => 1]))->toThrow(InvalidArgumentException::class);
    expect(fn () => new FieldAuthority(FieldState::Corrected, 1, 'raw', ['receipt_id' => 1]))->toThrow(InvalidArgumentException::class);
});

it('preserves identity-only rows unrelated values and real zero observations in the whole-cohort plan', function () {
    [$game, $proposal] = creditInspectionFixture('cfb856');
    $identity = Player::factory()->create(['team_id' => $game->away_team_id, 'espn_id' => '9000001']);
    PlayerStat::create(['player_id' => $identity->id, 'game_id' => $game->id, 'team_id' => $game->away_team_id]);
    $zero = Player::factory()->create(['team_id' => $game->home_team_id, 'espn_id' => '9000002']);
    PlayerStat::create(['player_id' => $zero->id, 'game_id' => $game->id, 'team_id' => $game->home_team_id, 'rushing_attempts' => 1, 'rushing_yards' => 0]);
    $plan = app(Inspection::class)->inspect($game, $proposal)['plan'];
    expect($plan['proposed_cohort'][$identity->id])->toBe($plan['before_cohort'][$identity->id])
        ->and($plan['proposed_cohort'][$zero->id])->toBe($plan['before_cohort'][$zero->id])
        ->and($plan['proposed_cohort'][$zero->id]['rushing_yards'])->toBe(0)
        ->and($plan['proposed_cohort'][543]['receiving_touchdowns'])->toBeNull()
        ->and($plan['before_cohort'][543]['receiving_touchdowns'])->toBe(0)
        ->and(PlayerStat::where('game_id', $game->id)->count())->toBe(4);
    $retired = collect($plan['fields'])->firstWhere('field', 'receiving_touchdowns');
    expect($retired['proposed_effective']['evidence']['original_value'])->toBe(0);
});

it('verifies a genuine immutable raw acceptance without granting effective authority and ignores mutable manifest status', function () {
    [$game, $proposal] = creditInspectionFixture('cfb856');
    $check = GameDataCheck::findOrFail($proposal['raw_check_id']);
    $check->update(['accepted_at' => now()]);
    $first = app(Inspection::class)->inspect($game, $proposal);
    DB::table('provider_import_manifests')->update(['status' => 'quarantined']);
    $second = app(Inspection::class)->inspect($game, $proposal);
    expect($first['plan']['raw']['raw_acceptance_recorded'])->toBeTrue()
        ->and($first['plan']['raw']['raw_acceptance_grants_effective_authority'])->toBeFalse()
        ->and($first['fingerprint'])->toBe($second['fingerprint'])
        ->and($second['admitted'])->toBeFalse();
});

it('refuses missing numeric source facts foreign historical teams altered context and source bytes', function (string $change) {
    [$game, $proposal] = creditInspectionFixture('cfb856');
    if ($change === 'missing old fact') {
        $proposal['operations'][0]['before'] = 0;
    } elseif ($change === 'foreign team') {
        PlayerStat::where('player_id', 543)->update(['team_id' => $game->away_team_id]);
    } elseif ($change === 'context') {
        Game::whereKey($game->id)->update(['home_score' => 40]);
        $game->refresh();
    } else {
        $file = ProviderSourceFile::where('provider', 'espn')->firstOrFail();
        Storage::disk('credit-inspection')->put($file->object_key, str_repeat('x', $file->size_bytes));
    }
    expect(fn () => app(Inspection::class)->inspect($game, $proposal))->toThrow(RuntimeException::class);
})->with(['missing old fact', 'foreign team', 'context', 'raw body']);

it('runs only on the verified synthetic fixture and produces stable inspection identities without a clock in source identity', function () {
    expect(app()->environment())->toBe('testing');
    [$game, $proposal] = creditInspectionFixture('cfb7045');
    expect(app(CfbOfficialPlayerCreditRepair::class)->isSynthetic($game))->toBeTrue();
    $first = app(Inspection::class)->inspect($game, $proposal);
    $this->travel(30)->minutes();
    $second = app(Inspection::class)->inspect($game, $proposal);
    expect($second['fingerprint'])->toBe($first['fingerprint'])->and($second['plan']['proposed_cohort'])->toBe($first['plan']['proposed_cohort']);
    $this->travelBack();
});

it('refuses a newer unsupported global boxscore family before reading any source body', function (string $case) {
    [$game, $proposal] = creditInspectionFixture($case);
    app(CfbSourceRevision::class)->record($game, 'boxscore', ['unsupported_payload_must_not_be_interpreted' => true],
        ['state' => 'partial', 'discrepancies' => ['synthetic_new_family'], 'evidence' => []], validatorVersion: 'unknown-next');
    Storage::shouldReceive('disk')->never();
    expect(fn () => app(Inspection::class)->inspect($game, $proposal))->toThrow(RuntimeException::class, 'Latest observed boxscore validator family is unsupported.');
})->with(['cfb856', 'cfb7045']);

it('refuses an unsupported global observation interposed after its initial supported head read', function (string $case) {
    [$game, $proposal] = creditInspectionFixture($case);
    $connection = DB::connection();
    $original = $connection->getEventDispatcher();
    $dispatcher = clone $original;
    $interposed = false;
    $dispatcher->listen(QueryExecuted::class, function ($event) use (&$interposed, $game) {
        if (! $interposed && str_contains($event->sql, 'raw_validator_version') && str_contains($event->sql, 'raw_check')) {
            // A test-only concurrent observation, not an inspector write.
            $interposed = true;
            app(CfbSourceRevision::class)->record($game, 'boxscore', ['unsupported_payload_must_not_be_interpreted' => true],
                ['state' => 'partial', 'discrepancies' => ['synthetic_new_family'], 'evidence' => []], validatorVersion: 'unknown-next');
        }
    });
    $connection->setEventDispatcher($dispatcher);
    try {
        expect(fn () => app(Inspection::class)->inspect($game, $proposal))->toThrow(RuntimeException::class, 'Inspection context/cohort/global head changed while reading.')
            ->and($interposed)->toBeTrue();
    } finally {
        $connection->setEventDispatcher($original);
    }
})->with(['cfb856', 'cfb7045']);
