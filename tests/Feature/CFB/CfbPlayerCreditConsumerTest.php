<?php

use App\Actions\GradePlayerProps;
use App\Http\Resources\CFB\PlayerStatResource;
use App\Models\CFB\Game;
use App\Models\CFB\Player;
use App\Models\CFB\PlayerProp;
use App\Models\CFB\PlayerStat;
use App\Models\CFB\Team;
use App\Models\PlayerPropGradeRevision;
use App\Services\CFB\CfbPlayerEvidenceContext;
use App\Services\CFB\CfbPlayerEvidenceService;
use App\Services\CFB\Data\CfbPlayerCreditAuthority;
use App\Services\CFB\Data\CfbPlayerCreditConsumer;
use App\Services\CFB\Live\LivePropProjector;
use App\Services\CFB\Live\LiveSnapshotRecorder;
use App\Services\CFB\PlayerAvailabilityImpactService;
use App\Services\PlayerProps\PlayerPropGradeRecorder;
use App\Services\PlayerStats\CfbPlayerLeaderboardService;
use App\Support\CFB\CfbGameStart;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

function cfbCreditConsumerFixture(array $values = []): array
{
    $team = Team::factory()->create();
    $away = Team::factory()->create();
    $game = Game::factory()->create(['home_team_id' => $team->id, 'away_team_id' => $away->id,
        'season' => 2026, 'season_type' => '2', 'status' => 'STATUS_FINAL', 'home_score' => 30, 'away_score' => 20,
        'game_date' => '2026-10-01', 'game_time' => '18:00:00']);
    $player = Player::factory()->create(['team_id' => $team->id, 'espn_id' => fake()->unique()->numerify('########'), 'full_name' => 'Synthetic Consumer']);
    $stat = PlayerStat::create(['game_id' => $game->id, 'team_id' => $team->id, 'player_id' => $player->id, ...$values]);

    return [$game, $player, $stat];
}

/** Synthetic authority contract double; this test does not manufacture an applied receipt. */
function cfbCreditConsumerAuthority(PlayerStat $stat, array $fields, string $state = 'unavailable', int $receipt = 41, array $additional = []): object
{
    $mock = Mockery::mock(CfbPlayerCreditAuthority::class);
    $scopes = [];
    foreach ([$stat, ...$additional] as $row) {
        $scopes[$row->game_id][$row->player_id] = $fields;
    }
    $mock->shouldReceive('affectedScopes')->andReturn($scopes);
    $mock->shouldReceive('rowHasAffectedFields')->andReturnUsing(fn ($row) => isset($scopes[$row->game_id][$row->player_id]));
    $mock->shouldReceive('forRows')->andReturnUsing(function ($rows) use ($fields, $state, $receipt): array {
        $result = [];
        foreach ($rows as $row) {
            $states = [];
            foreach (CfbPlayerCreditConsumer::statFields() as $field) {
                $numeric = is_numeric($row->{$field});
                $affected = in_array($field, $fields, true);
                $effective = $affected ? $state : ($numeric ? 'observed' : 'unavailable');
                $readable = in_array($effective, ['observed', 'corrected'], true) && $numeric;
                $states[$field] = ['state' => $effective, 'value' => $readable ? $row->{$field} + 0 : null,
                    'readable' => $readable, 'admitted' => $affected && $readable,
                    'provenance' => ['private_path' => 'never-public/source.pdf', 'decision' => 'synthetic', 'receipt_id' => $receipt]];
            }
            $result[$row->id] = ['configured' => true, 'affected' => true, 'verified' => $state !== 'unavailable',
                'receipt_id' => $state === 'unavailable' ? null : $receipt, 'fingerprint' => str_repeat((string) ($receipt % 10), 64),
                'fields' => $states, 'identity_only' => false];
        }

        return $result;
    });
    app()->instance(CfbPlayerCreditAuthority::class, $mock);

    return $mock;
}

it('keeps unconfigured resource behavior but exposes partial corrected-scope totals and no private authority paths', function () {
    [$game, $player, $stat] = cfbCreditConsumerFixture(['receiving_yards' => 1, 'receptions' => 1, 'receiving_touchdowns' => 0]);
    config()->set('cfb_player_credit_corrections.cases', []);
    $legacy = (new PlayerStatResource($stat))->toArray(Request::create('/'));
    expect($legacy['total_yards'])->toBe(1)->and($legacy)->not->toHaveKey('field_authority');
    cfbCreditConsumerAuthority($stat, ['receptions', 'receiving_yards', 'receiving_touchdowns'], 'retired');
    $result = (new PlayerStatResource($stat))->toArray(Request::create('/'));
    expect($result['receiving_yards'])->toBeNull()->and($result['total_yards'])->toBeNull()
        ->and($result['derived_coverage']['total_yards']['state'])->toBe('partial')
        ->and($result['field_authority']['fields']['receiving_touchdowns']['state'])->toBe('retired')
        ->and(json_encode($result['field_authority']))->not->toContain('never-public')
        ->and($stat->fresh()->receiving_yards)->toBe(1);
});

it('counts observed zero but not identity-only rows toward CFB leaderboard eligibility', function () {
    config()->set('cfb_player_credit_corrections.cases', []);
    [$game, $player, $stat] = cfbCreditConsumerFixture(['passing_yards' => 0]);
    $second = Game::factory()->create(['home_team_id' => $game->home_team_id, 'away_team_id' => $game->away_team_id,
        'season' => 2026, 'season_type' => '2', 'status' => 'STATUS_FINAL']);
    PlayerStat::create(['game_id' => $second->id, 'player_id' => $player->id, 'team_id' => $game->home_team_id]);
    $service = app(CfbPlayerLeaderboardService::class);
    expect($service->execute(2, 2026, ['2']))->toBeEmpty();
    $row = $service->execute(1, 2026, ['2'])->sole();
    expect($row['games_played'])->toBe(1)->and($row['identity_only_rows_excluded'])->toBe(1)
        ->and($row['passing_yards_per_game'])->toBe(0.0)->and($row['receiving_yards_per_game'])->toBeNull()
        ->and($row['field_samples']['passing_yards'])->toBe(1)->and($row['observed_subtotals']['passing_yards'])->toBe(0.0)
        ->and($row['games_played_semantics'])->toBe('observed_stat_games_not_participation');
});

it('withholds only affected leaderboard fields while preserving observed other fields and public provenance', function () {
    [$game, $player, $stat] = cfbCreditConsumerFixture(['rushing_yards' => 0, 'receiving_yards' => 1, 'receptions' => 1]);
    cfbCreditConsumerAuthority($stat, ['receiving_yards', 'receptions'], 'unavailable');
    $row = app(CfbPlayerLeaderboardService::class)->execute(1, 2026, ['2'])->sole();
    expect($row['rushing_yards_per_game'])->toBe(0.0)->and($row['receiving_yards_per_game'])->toBeNull()
        ->and($row['field_coverage']['receiving_yards']['excluded_authority_states']['unavailable'])->toBe(1)
        ->and($row['field_samples']['rushing_yards'])->toBe(1)
        ->and(json_encode($row['field_authority']))->not->toContain('never-public');
});

it('keeps retired and unverified CFB grades pending but grades admitted numeric zero and fingerprints provenance', function (string $state) {
    [$game, $player, $stat] = cfbCreditConsumerFixture(['receiving_yards' => 0]);
    cfbCreditConsumerAuthority($stat, ['receiving_yards'], $state);
    $prop = PlayerProp::create(['game_id' => $game->id, 'player_id' => $player->id, 'player_name' => $player->full_name,
        'market' => 'player_reception_yds', 'line' => 0.5, 'bookmaker' => 'synthetic', 'fetched_at' => now()]);
    app(GradePlayerProps::class)->executeForGame('americanfootball_ncaaf', $game->id);
    if ($state === 'corrected') {
        expect((float) $prop->fresh()->actual_value)->toBe(0.0)->and($prop->fresh()->graded_at)->not->toBeNull()
            ->and(PlayerPropGradeRevision::sole()->stat_snapshot)->toHaveKey('cfb_field_authority');
    } else {
        expect($prop->fresh()->actual_value)->toBeNull()->and($prop->fresh()->graded_at)->toBeNull();
    }
})->with(['retired', 'unavailable', 'corrected']);

it('uses availability dependencies locally and excludes identity-only score denominators', function () {
    [$game, $player, $stat] = cfbCreditConsumerFixture(['passing_yards' => 3, 'rushing_attempts' => 10, 'rushing_yards' => 80, 'rushing_touchdowns' => 0, 'receptions' => 0, 'receiving_yards' => 0]);
    $service = new class extends PlayerAvailabilityImpactService
    {
        public function multiplier(int $player, string $position): float
        {
            return $this->productionMultiplier($player, $position, 2026, null);
        }
    };
    $legacyRb = $service->multiplier($player->id, 'RB');
    cfbCreditConsumerAuthority($stat, ['passing_yards'], 'retired');
    $rb = $service->multiplier($player->id, 'RB');
    expect($rb)->toBe($legacyRb);
    $qb = $service->multiplier($player->id, 'QB');
    expect($qb)->toBe((float) config('cfb.predictions.player_availability.unknown_production_multipliers.QB', config('cfb.predictions.player_availability.unknown_player_multiplier', 0.75)));
    $other = Game::factory()->create(['home_team_id' => $game->home_team_id, 'away_team_id' => $game->away_team_id, 'season' => 2026]);
    PlayerStat::create(['game_id' => $other->id, 'team_id' => $game->home_team_id, 'player_id' => $player->id]);
    expect($service->multiplier($player->id, 'RB'))->toBe($rb);
});

it('keeps effective history detached from original source rows and refuses persistence', function () {
    [$game, $player, $stat] = cfbCreditConsumerFixture(['receiving_yards' => 1, 'rushing_yards' => 0]);
    cfbCreditConsumerAuthority($stat, ['receiving_yards'], 'retired');
    $copy = app(CfbPlayerCreditConsumer::class)->readRows(collect([$stat]))->sole();
    expect($copy->receiving_yards)->toBeNull()->and($copy->rushing_yards)->toBe(0)
        ->and($copy->getRawOriginal('receiving_yards'))->toBe(1)->and($stat->receiving_yards)->toBe(1);
    expect(fn () => $copy->save())->toThrow(LogicException::class);
    expect(fn () => $copy->delete())->toThrow(LogicException::class);
    expect($stat->fresh()->receiving_yards)->toBe(1);
});

it('appends a provenance-only grade revision while preserving the frozen quote and original grading time', function () {
    [$game, $player, $stat] = cfbCreditConsumerFixture(['receiving_yards' => 0]);
    cfbCreditConsumerAuthority($stat, ['receiving_yards'], 'corrected', 41);
    $prop = PlayerProp::create(['game_id' => $game->id, 'player_id' => $player->id, 'player_name' => $player->full_name,
        'market' => 'player_reception_yds', 'line' => 0.5, 'bookmaker' => 'synthetic', 'fetched_at' => now()]);
    $grader = app(GradePlayerProps::class);
    $grader->executeForGame('americanfootball_ncaaf', $game->id);
    $first = PlayerPropGradeRevision::sole();
    $time = $prop->fresh()->graded_at->toIso8601String();
    cfbCreditConsumerAuthority($stat, ['receiving_yards'], 'corrected', 42);
    $grader->reconcileIds('americanfootball_ncaaf', [$prop->id], false);
    $second = PlayerPropGradeRevision::orderByDesc('revision')->first();
    expect(PlayerPropGradeRevision::count())->toBe(2)->and($second->stat_fingerprint)->not->toBe($first->stat_fingerprint)
        ->and($second->entry_hash)->toBe($first->entry_hash)->and($prop->fresh()->graded_at->toIso8601String())->toBe($time)
        ->and((float) $prop->fresh()->actual_value)->toBe(0.0);
    $grader->reconcileIds('americanfootball_ncaaf', [$prop->id], false);
    expect(PlayerPropGradeRevision::count())->toBe(2);
});

it('never falls back to an affected raw value when the authority omits that field', function () {
    [$game, $player, $stat] = cfbCreditConsumerFixture(['receiving_yards' => 1]);
    cfbCreditConsumerAuthority($stat, ['receiving_yards'], 'corrected');
    $credit = app(CfbPlayerCreditConsumer::class);
    expect($credit->value($stat, 'receiving_yards', [$stat->id => ['fields' => []]]))->toBeNull();
});

it('shares one batched authority read across multiple affected resources in the same game', function () {
    [$game, $player, $stat] = cfbCreditConsumerFixture(['receiving_yards' => 1]);
    $other = Player::factory()->create(['team_id' => $game->home_team_id, 'espn_id' => fake()->unique()->numerify('########'), 'full_name' => 'Synthetic Second']);
    $second = PlayerStat::create(['game_id' => $game->id, 'team_id' => $game->home_team_id, 'player_id' => $other->id, 'receiving_yards' => 0]);
    $authority = cfbCreditConsumerAuthority($stat, ['receiving_yards'], 'corrected', 41, [$second]);
    $results = PlayerStatResource::collection(collect([$stat, $second]))->toArray(Request::create('/'));
    expect($results)->toHaveCount(2)->and($results[0]['receiving_yards'])->toBe(1)->and($results[1]['receiving_yards'])->toBe(0);
    $authority->shouldHaveReceived('forRows')->once();
});

it('keeps unreadable final live scalar unknown while preserving an independently observed zero market', function () {
    [$game, $player, $stat] = cfbCreditConsumerFixture(['receiving_yards' => 1, 'rushing_yards' => 0]);
    cfbCreditConsumerAuthority($stat, ['receiving_yards'], 'retired');
    foreach (['player_reception_yds', 'player_rush_yds'] as $market) {
        PlayerProp::create(['game_id' => $game->id, 'player_id' => $player->id, 'player_name' => $player->full_name,
            'market' => $market, 'line' => 0.5, 'bookmaker' => 'synthetic', 'fetched_at' => now()]);
    }
    $rows = collect(app(LivePropProjector::class)->project($game, null, null, true))->keyBy('market');
    expect($rows['player_reception_yds']['actual'])->toBeNull()->and($rows['player_reception_yds']['projected'])->toBeNull()
        ->and($rows['player_reception_yds']['field_authority']['fields']['receiving_yards']['state'])->toBe('retired')
        ->and($rows['player_rush_yds']['actual'])->toBe(0.0)->and($rows['player_rush_yds']['projected'])->toBe(0.0)
        ->and($rows['player_rush_yds']['status'])->toBe('final')->and($stat->fresh()->receiving_yards)->toBe(1);
});

it('keeps unrelated history samples and holds only the retired passing claim in quarterback evidence', function () {
    [$game, $player, $stat] = cfbCreditConsumerFixture(['passing_attempts' => 1, 'passing_yards' => 3, 'rushing_yards' => 0]);
    cfbCreditConsumerAuthority($stat, ['passing_attempts', 'passing_yards'], 'retired');
    $rows = app(CfbPlayerCreditConsumer::class)->readRows(collect([$stat->load('game', 'player')]));
    $context = new CfbPlayerEvidenceContext($rows, collect(), CarbonImmutable::now());
    $evidence = app(CfbPlayerEvidenceService::class)->quarterback($game, $game->home_team_id, null, $context);
    expect($rows->sole()->rushing_yards)->toBe(0)->and($rows->sole()->passing_yards)->toBeNull()
        ->and($evidence['status'])->toBe('unresolved')->and($evidence['quarterback_hold'])->toBeTrue()
        ->and($evidence['confirmed_starter'])->toBeFalse()->and($stat->fresh()->passing_yards)->toBe(3);
});

it('rolls back a CFB grade if field authority changes during its existing derive callback', function () {
    [$game, $player, $stat] = cfbCreditConsumerFixture(['receiving_yards' => 1]);
    cfbCreditConsumerAuthority($stat, ['receiving_yards'], 'corrected', 41);
    $prop = PlayerProp::create(['game_id' => $game->id, 'player_id' => $player->id, 'player_name' => $player->full_name,
        'market' => 'player_reception_yds', 'line' => 0.5, 'bookmaker' => 'synthetic', 'fetched_at' => now()]);
    $config = ['game_model' => Game::class, 'player_stat_model' => PlayerStat::class, 'player_prop_model' => PlayerProp::class];
    expect(fn () => app(PlayerPropGradeRecorder::class)->reconcile($prop, $config, 'americanfootball_ncaaf',
        function () use ($stat) {
            cfbCreditConsumerAuthority($stat, ['receiving_yards'], 'retired', 42);

            return 1.0;
        }
    ))->toThrow(RuntimeException::class, 'CFB grading field authority changed under its owner.');
    expect($prop->fresh()->graded_at)->toBeNull()->and(PlayerPropGradeRevision::count())->toBe(0);
});

it('rechecks affected historical field authority even when a live baseline was previously frozen', function () {
    [$past, $player, $stat] = cfbCreditConsumerFixture(['receiving_yards' => 1]);
    $authority = cfbCreditConsumerAuthority($stat, ['receiving_yards'], 'retired');
    $event = 'synthetic-credit-live';
    $game = Game::factory()->create(['home_team_id' => $past->home_team_id, 'away_team_id' => $past->away_team_id,
        'season' => 2026, 'season_type' => 2, 'status' => 'STATUS_IN_PROGRESS', 'game_date' => '2026-10-08', 'game_time' => '18:00:00',
        'period' => 2, 'espn_event_id' => $event,
        ...CfbGameStart::attributes('2026-10-08T18:00:00Z', [], 'espn_scoreboard', $event)]);
    PlayerStat::create(['game_id' => $game->id, 'team_id' => $past->home_team_id, 'player_id' => $player->id, 'receiving_yards' => 0]);
    PlayerProp::create(['game_id' => $game->id, 'player_id' => $player->id, 'player_name' => $player->full_name,
        'market' => 'player_reception_yds', 'line' => 10.5, 'fetched_at' => '2026-10-07T18:00:00Z']);
    app(LiveSnapshotRecorder::class)->record($game, ['prediction_id' => null], null, 'live', 'live_feed', [],
        [['player_id' => $player->id, 'market' => 'player_reception_yds', 'pregame_mean' => 25, 'sample' => 3]]);
    $row = collect(app(LivePropProjector::class)->project($game, ['seconds_remaining' => 1800], null, true))->sole();
    expect($row['status'])->toBe('historical_credit_authority_unavailable')->and($row['projected'])->toBeNull()
        ->and($row['historical_field_coverage']['complete'])->toBeFalse()->and($row['actual'])->toBe(0.0);
    $authority->shouldHaveReceived('forRows')->once();
    $authority->shouldHaveReceived('forRows')->withArgs(fn ($rows, $asOf) => $asOf->copy()->utc()->toIso8601String() === '2026-10-08T18:00:00+00:00');
});

it('fills the effective top thousand after a raw candidate loses its minimum observed-game eligibility', function () {
    [$game, $player, $stat] = cfbCreditConsumerFixture(['receiving_yards' => 1000]);
    cfbCreditConsumerAuthority($stat, ['receiving_yards'], 'retired');
    $games = collect([$game]);
    foreach (range(1, 3) as $index) {
        $other = Game::factory()->create(['home_team_id' => $game->home_team_id, 'away_team_id' => $game->away_team_id,
            'season' => 2026, 'season_type' => 2, 'status' => 'STATUS_FINAL']);
        $games->push($other);
        PlayerStat::create(['game_id' => $other->id, 'player_id' => $player->id, 'team_id' => $game->home_team_id, 'receiving_yards' => 1000]);
    }
    $last = null;
    foreach (range(1, 1000) as $index) {
        $candidate = Player::create(['team_id' => $game->home_team_id, 'espn_id' => 'synthetic-cap-'.$index, 'full_name' => 'Candidate '.$index]);
        $last = $candidate->id;
        foreach ($games as $source) {
            PlayerStat::create(['game_id' => $source->id, 'player_id' => $candidate->id, 'team_id' => $game->home_team_id, 'receiving_yards' => 1001 - $index]);
        }
    }
    $rows = app(CfbPlayerLeaderboardService::class)->execute(4, 2026, ['2']);
    expect($rows)->toHaveCount(1000)->and($rows->pluck('player_id'))->toContain($last)->not->toContain($player->id);
});

it('does not let newer identity placeholders hide older availability observations including zero', function () {
    config()->set('cfb_player_credit_corrections.cases', []);
    config()->set('cfb.predictions.player_availability.lookback_games', 3);
    [$game, $player, $stat] = cfbCreditConsumerFixture(['rushing_attempts' => 10, 'rushing_yards' => 80]);
    $service = new class extends PlayerAvailabilityImpactService
    {
        public function multiplier(int $id): float
        {
            return $this->productionMultiplier($id, 'RB', 2026, null);
        }
    };
    $observed = $service->multiplier($player->id);
    foreach (range(2, 8) as $day) {
        $newer = Game::factory()->create(['home_team_id' => $game->home_team_id, 'away_team_id' => $game->away_team_id, 'season' => 2026, 'game_date' => '2026-10-'.sprintf('%02d', $day)]);
        PlayerStat::create(['game_id' => $newer->id, 'player_id' => $player->id, 'team_id' => $game->home_team_id]);
    }
    expect($service->multiplier($player->id))->toBe($observed);
    $zeroGame = Game::factory()->create(['home_team_id' => $game->home_team_id, 'away_team_id' => $game->away_team_id, 'season' => 2026, 'game_date' => '2026-10-09']);
    PlayerStat::create(['game_id' => $zeroGame->id, 'player_id' => $player->id, 'team_id' => $game->home_team_id, 'rushing_yards' => 0]);
    expect($service->multiplier($player->id))->toBeLessThan($observed);
});

it('fills the availability observation window from older usable rows after an affected retirement', function () {
    config()->set('cfb_player_credit_corrections.cases', []);
    config()->set('cfb.predictions.player_availability.lookback_games', 3);
    [$game, $player, $stat] = cfbCreditConsumerFixture(['rushing_yards' => 80]);
    foreach ([2, 3] as $day) {
        $other = Game::factory()->create(['home_team_id' => $game->home_team_id, 'away_team_id' => $game->away_team_id, 'season' => 2026, 'game_date' => '2026-10-0'.$day]);
        PlayerStat::create(['game_id' => $other->id, 'player_id' => $player->id, 'team_id' => $game->home_team_id, 'rushing_yards' => 80]);
    }
    $service = new class extends PlayerAvailabilityImpactService
    {
        public function multiplier(int $id): float
        {
            return $this->productionMultiplier($id, 'RB', 2026, null);
        }
    };
    $observed = $service->multiplier($player->id);
    $newer = Game::factory()->create(['home_team_id' => $game->home_team_id, 'away_team_id' => $game->away_team_id, 'season' => 2026, 'game_date' => '2026-10-04']);
    $retired = PlayerStat::create(['game_id' => $newer->id, 'player_id' => $player->id, 'team_id' => $game->home_team_id, 'rushing_yards' => 1]);
    cfbCreditConsumerAuthority($retired, ['rushing_yards'], 'retired');
    expect($service->multiplier($player->id))->toBe($observed)->and($retired->fresh()->rushing_yards)->toBe(1);
});
