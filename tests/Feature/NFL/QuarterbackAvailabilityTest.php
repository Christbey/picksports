<?php

use App\Actions\NFL\GeneratePredictionFromHistoricalElo;
use App\Models\NFL\DepthChartEntry;
use App\Models\NFL\DepthChartSnapshot;
use App\Models\NFL\Game;
use App\Models\NFL\Player;
use App\Models\NFL\PlayerInjury;
use App\Models\NFL\PlayerInjurySnapshot;
use App\Models\NFL\PlayerStat;
use App\Models\NFL\Team;
use App\Services\NFL\QuarterbackAvailability;
use App\Services\NFL\Research\RecommendationEligibility;
use App\Services\NFL\Research\ResearchPipeline;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses()->group('nfl');
beforeEach(fn () => $this->travelTo('2026-09-16 20:00:00'));
afterEach(fn () => $this->travelBack());

function qbAvailabilityFixture(): array
{
    $game = Game::factory()->create(['home_team_id' => Team::factory()->create(['abbreviation' => 'SEA'])->id, 'away_team_id' => Team::factory()->create(['abbreviation' => 'ARI'])->id,
        'season' => 2026, 'season_type' => '2', 'week' => 2, 'game_date' => '2026-09-20', 'game_time' => '20:00:00', 'status' => 'STATUS_SCHEDULED']);
    $players = [];
    foreach (['Starter', 'Backup', 'Third'] as $index => $name) {
        $player = Player::factory()->create(['team_id' => $game->home_team_id, 'position' => 'QB', 'full_name' => $name.' Quarterback']);
        DepthChartEntry::create(['team_id' => $game->home_team_id, 'player_id' => $player->id, 'season' => 2026,
            'position_slot_key' => 'QB', 'position_code' => 'QB', 'espn_athlete_id' => $player->espn_id,
            'depth_rank' => $index + 1, 'slot_order' => 0, 'is_starter' => $index === 0, 'source_updated_at' => now()->subHour()]);
        $players[] = $player;
    }

    return [$game, ...$players];
}

function qbInjurySnapshot(Game $game, array $statuses, ?string $observedAt = null): PlayerInjurySnapshot
{
    $at = $observedAt ?? now()->subMinutes(30)->toDateTimeString();
    $snapshot = PlayerInjurySnapshot::create(['snapshot_uuid' => (string) Str::uuid(), 'team_id' => $game->home_team_id,
        'espn_team_id' => $game->homeTeam->espn_id, 'provider' => 'espn', 'observed_at' => $at, 'source_updated_at' => $at,
        'payload_hash' => hash('sha256', json_encode($statuses).$at), 'entry_count' => count($statuses)]);
    foreach ($statuses as $id => $status) {
        $snapshot->entries()->create(['player_id' => $id, 'espn_athlete_id' => Player::findOrFail($id)->espn_id,
            'injury_key' => 'test-'.$id, 'status' => $status, 'observed_at' => $at, 'source_updated_at' => $at]);
    }

    return $snapshot;
}

function projectedQb(Game $game, ?array $verifiedAvailability = null): ?array
{
    return (new ReflectionMethod(GeneratePredictionFromHistoricalElo::class, 'projectedQbContextFromDepthChart'))
        ->invoke(app(GeneratePredictionFromHistoricalElo::class), $game, $game->home_team_id, $verifiedAvailability);
}

it('selects the ranked backup and his own prior statistics for an excluded starter', function (string $status) {
    [$game, $starter, $backup] = qbAvailabilityFixture();
    $snapshot = qbInjurySnapshot($game, [$starter->id => $status]);
    $prior = Game::factory()->create(['home_team_id' => $game->home_team_id, 'away_team_id' => $game->away_team_id,
        'season' => 2026, 'season_type' => '2', 'status' => 'STATUS_FINAL', 'game_date' => '2026-09-10']);
    PlayerStat::create(['game_id' => $prior->id, 'team_id' => $game->home_team_id, 'player_id' => $backup->id,
        'passing_attempts' => 35, 'passing_yards' => 245]);
    $qb = projectedQb($game);
    expect($qb['qb_id'])->toBe($backup->id)->and($qb['prior_attempts'])->toBe(35)
        ->and($qb['prior_yards_per_attempt'])->toBe(7.0)
        ->and($qb['replaced_unavailable_qb_ids'])->toBe([$starter->id])
        ->and($qb['availability_exclusions'][0]['snapshot_uuid'])->toBe($snapshot->snapshot_uuid);
})->with(['Doubtful', 'Out']);

it('does not treat practice uncertainty as confirmed unavailability', function (string $status) {
    [$game, $starter] = qbAvailabilityFixture();
    qbInjurySnapshot($game, [$starter->id => $status]);
    expect(projectedQb($game)['qb_id'])->toBe($starter->id);
})->with(['Questionable', 'Probable', 'Day-To-Day', 'Limited', 'Did Not Participate', 'Active']);

it('excludes reserve and inactive quarterbacks', function (string $status) {
    [$game, $starter, $backup] = qbAvailabilityFixture();
    qbInjurySnapshot($game, [$starter->id => $status]);
    expect(projectedQb($game)['qb_id'])->toBe($backup->id);
})->with(['Doubtful', 'Out', 'Injured Reserve', 'IR', 'Inactive', 'Reserve/PUP', 'Suspended']);

it('skips an unavailable backup but never revives an injured starter when everyone is out', function () {
    [$game, $starter, $backup, $third] = qbAvailabilityFixture();
    qbInjurySnapshot($game, [$starter->id => 'Out', $backup->id => 'Out']);
    expect(projectedQb($game)['qb_id'])->toBe($third->id);
    qbInjurySnapshot($game, [$starter->id => 'Out', $backup->id => 'Out', $third->id => 'Out'], now()->toDateTimeString());
    $context = (new ReflectionMethod(GeneratePredictionFromHistoricalElo::class, 'qbContextForGame'))
        ->invoke(app(GeneratePredictionFromHistoricalElo::class), $game, $game->home_team_id);
    expect($context['qb_id'])->toBeNull()->and($context['reason'])->toBe('no_available_depth_chart_qb');
});

it('holds ambiguous backup depth ranks rather than guessing', function () {
    [$game, $starter, $backup, $third] = qbAvailabilityFixture();
    DepthChartEntry::where('player_id', $third->id)->update(['depth_rank' => 2]);
    qbInjurySnapshot($game, [$starter->id => 'Out']);
    expect(projectedQb($game)['reason'])->toBe('ambiguous_available_depth_chart_qb');
});

it('uses the latest injury snapshot and does not carry a removed injury forward', function () {
    [$game, $starter] = qbAvailabilityFixture();
    qbInjurySnapshot($game, [$starter->id => 'Out']);
    qbInjurySnapshot($game, [], now()->toDateTimeString());
    expect(projectedQb($game)['qb_id'])->toBe($starter->id);
});

it('ignores future injury information in a pregame preview', function () {
    [$game, $starter] = qbAvailabilityFixture();
    qbInjurySnapshot($game, [$starter->id => 'Questionable']);
    qbInjurySnapshot($game, [$starter->id => 'Out'], now()->addDay()->toDateTimeString());
    expect(projectedQb($game)['qb_id'])->toBe($starter->id);
});

it('does not use post-kickoff injuries in historical reconstruction', function () {
    [$game, $starter] = qbAvailabilityFixture();
    $snapshot = DepthChartSnapshot::create(['snapshot_uuid' => (string) Str::uuid(), 'team_id' => $game->home_team_id,
        'espn_team_id' => $game->homeTeam->espn_id, 'season' => 2026, 'provider' => 'espn', 'observed_at' => now(),
        'payload_hash' => hash('sha256', 'depth'), 'entry_count' => 3]);
    foreach (DepthChartEntry::where('team_id', $game->home_team_id)->get() as $entry) {
        $snapshot->entries()->create([...$entry->only(['player_id', 'position_slot_key', 'position_code', 'espn_athlete_id', 'depth_rank', 'is_starter']), 'observed_at' => now()]);
    }
    qbInjurySnapshot($game, [$starter->id => 'Questionable']);
    qbInjurySnapshot($game, [$starter->id => 'Out'], '2026-09-21 12:00:00');
    $game->update(['status' => 'STATUS_FINAL']);
    $this->travelTo('2026-09-25 12:00:00');
    config(['nfl.predictions.historical_profile' => 'full-historical']);
    expect(projectedQb($game)['qb_id'])->toBe($starter->id);
});

it('supports current injury rows when no immutable snapshot exists', function () {
    [$game, $starter, $backup] = qbAvailabilityFixture();
    PlayerInjury::create(['player_id' => $starter->id, 'team_id' => $game->home_team_id, 'injury_key' => 'out',
        'status' => 'Out', 'is_active' => true, 'injury_date' => now()->toDateString(), 'return_date' => '2026-09-27', 'source_updated_at' => now()]);
    expect(projectedQb($game)['qb_id'])->toBe($backup->id);
});

it('scopes injury dates and return dates to the target game', function () {
    [$game, $starter] = qbAvailabilityFixture();
    $snapshot = qbInjurySnapshot($game, [$starter->id => 'Out']);
    $snapshot->entries()->update(['return_date' => '2026-09-18']);
    expect(projectedQb($game)['qb_id'])->toBe($starter->id);
    $snapshot->entries()->update(['return_date' => null, 'injury_date' => '2026-09-21']);
    expect(projectedQb($game)['qb_id'])->toBe($starter->id);
});

it('keeps missing identity and missing backup history ineligible', function () {
    $service = app(RecommendationEligibility::class);
    $analysis = ['bet_classification' => 'bet', 'pro_signal_layer' => ['tier' => 'lean', 'market_scores' => ['spread' => ['tier' => 'lean']]]];
    expect($service->evaluate($analysis, ['qb_form' => ['enabled' => true, 'reason' => 'missing_game_qb_identity']])['data_reasons'])->toContain('missing_quarterback_identity');
    expect($service->evaluate($analysis, ['qb_form' => ['reason' => 'insufficient_prior_attempts']])['data_reasons'])->toContain('missing_quarterback_history');
});

it('invalidates research when QB identity changes even if rounded predictions do not', function () {
    $candidate = ['predicted_spread' => 3, 'predicted_total' => 44, 'win_probability' => .55, 'model_metadata' => ['qb_form' => ['away' => ['qb_id' => 1, 'qb_name' => 'Starter']]]];
    $before = app(ResearchPipeline::class)->candidateContextHash($candidate);
    $candidate['model_metadata']['qb_form']['away'] = ['qb_id' => 2, 'qb_name' => 'Backup'];
    expect(app(ResearchPipeline::class)->candidateContextHash($candidate))->not->toBe($before);
});

it('selects the available nflverse backup and never falls back to the excluded starter', function (string $status) {
    [$game, $starter, $backup] = qbAvailabilityFixture();
    DepthChartEntry::where('team_id', $game->home_team_id)->delete();
    foreach ([[$starter, 1], [$backup, 2]] as [$player, $rank]) {
        DB::table('nflverse_depth_charts')->insert(['nflverse_depth_chart_key' => hash('sha256', $player->id),
            'season' => 2026, 'week' => 2, 'team' => $game->homeTeam->abbreviation, 'position' => 'QB',
            'gsis_id' => '00-'.$player->id, 'full_name' => $player->full_name, 'depth_rank' => $rank,
            'source_updated_at' => now()->subHour(), 'created_at' => now(), 'updated_at' => now()]);
    }
    qbInjurySnapshot($game, [$starter->id => $status]);
    expect(projectedQb($game)['qb_id'])->toBe('00-'.$backup->id);
    qbInjurySnapshot($game, [$starter->id => $status, $backup->id => 'Out'], now()->toDateTimeString());
    expect(projectedQb($game)['qb_id'])->toBeNull();
})->with(['Doubtful', 'Out']);

it('cannot resurrect a ruled-out quarterback through the prior-game fallback', function () {
    [$game, $starter] = qbAvailabilityFixture();
    DepthChartEntry::where('team_id', $game->home_team_id)->delete();
    $prior = Game::factory()->create(['home_team_id' => $game->home_team_id, 'away_team_id' => $game->away_team_id,
        'season' => 2026, 'season_type' => '2', 'status' => 'STATUS_FINAL', 'game_date' => '2026-09-10']);
    PlayerStat::create(['game_id' => $prior->id, 'team_id' => $game->home_team_id, 'player_id' => $starter->id, 'passing_attempts' => 35]);
    qbInjurySnapshot($game, [$starter->id => 'Out']);
    $result = (new ReflectionMethod(GeneratePredictionFromHistoricalElo::class, 'qbContextForGame'))
        ->invoke(app(GeneratePredictionFromHistoricalElo::class), $game, $game->home_team_id);
    expect($result['qb_id'])->toBeNull()->and($result['reason'])->toBe('prior_game_qb_unavailable');
});

it('does not treat a previous short-term out designation as season-long unavailability', function () {
    [$game, $starter] = qbAvailabilityFixture();
    qbInjurySnapshot($game, [$starter->id => 'Out'], '2026-09-01 12:00:00');
    expect(projectedQb($game)['qb_id'])->toBe($starter->id);
});

it('honors a newer verified clearance without letting older research override the injury feed', function () {
    [$game, $starter, $backup] = qbAvailabilityFixture();
    qbInjurySnapshot($game, [$starter->id => 'Out']);
    $fact = ['team_id' => $game->home_team_id, 'player_id' => $starter->id, 'player_name' => $starter->full_name,
        'status' => 'Available', 'observed_at' => now()->toIso8601String(), 'published_at' => now()->subHour()->toIso8601String()];
    expect(projectedQb($game, [$fact])['qb_id'])->toBe($backup->id);
    $fact['published_at'] = now()->toIso8601String();
    expect(projectedQb($game, [$fact])['qb_id'])->toBe($starter->id);
});

it('uses current-week nflverse injuries without crossing season types', function () {
    [$game, $starter, $backup] = qbAvailabilityFixture();
    DB::table('nflverse_injuries')->insert(['nflverse_injury_key' => hash('sha256', 'injury'), 'season' => 2026,
        'week' => 2, 'season_type' => 'PRE', 'team' => 'SEA', 'position' => 'QB', 'full_name' => $starter->full_name,
        'report_status' => 'Out', 'source_updated_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    expect(projectedQb($game)['qb_id'])->toBe($starter->id);
    DB::table('nflverse_injuries')->update(['season_type' => 'REG']);
    expect(projectedQb($game)['qb_id'])->toBe($backup->id);
    DB::table('nflverse_injuries')->update(['source_updated_at' => now()->subDays(10)]);
    expect(projectedQb($game)['qb_id'])->toBe($starter->id);
});

it('never uses mutable depth entries or target passing leaders for a configured past game', function () {
    [$game, $starter, $backup] = qbAvailabilityFixture();
    $game->update(['status' => 'STATUS_FINAL', 'game_date' => '2026-09-10']);
    DepthChartEntry::query()->update(['source_updated_at' => null]);
    PlayerStat::create(['game_id' => $game->id, 'team_id' => $game->home_team_id, 'player_id' => $backup->id,
        'passing_attempts' => 40, 'passing_yards' => 400]);
    config(['nfl.predictions.historical_profile' => 'configured']);
    expect(projectedQb($game))->toBeNull();
    $context = (new ReflectionMethod(GeneratePredictionFromHistoricalElo::class, 'qbContextForGame'))
        ->invoke(app(GeneratePredictionFromHistoricalElo::class), $game, $game->home_team_id);
    expect($context['qb_id'])->toBeNull()->and($context['reason'])->toBe('no_pregame_qb_identity');
});

it('records the exact game and immutable depth chart snapshot behind a projection', function () {
    [$game, $starter] = qbAvailabilityFixture();
    $snapshot = DepthChartSnapshot::create(['snapshot_uuid' => (string) Str::uuid(), 'team_id' => $game->home_team_id,
        'espn_team_id' => $game->homeTeam->espn_id, 'season' => 2026, 'provider' => 'espn', 'observed_at' => now(),
        'payload_hash' => hash('sha256', 'game-link-depth'), 'entry_count' => 1]);
    $snapshot->entries()->create(['player_id' => $starter->id, 'position_slot_key' => 'QB', 'position_code' => 'QB',
        'espn_athlete_id' => $starter->espn_id, 'depth_rank' => 1, 'is_starter' => true, 'observed_at' => now()]);
    $context = projectedQb($game);
    expect($context['identity_status'])->toBe('projected_not_confirmed_starter')
        ->and($context['depth_chart_game_link']['game_id'])->toBe($game->id)
        ->and($context['depth_chart_game_link']['snapshot_id'])->toBe($snapshot->id)
        ->and($context['depth_chart_game_link']['snapshot_uuid'])->toBe($snapshot->snapshot_uuid)
        ->and($context['depth_chart_game_link']['side'])->toBe('home');
});

it('holds equally ranked projected starters even without an injury exclusion', function () {
    [$game, $starter, $backup] = qbAvailabilityFixture();
    DepthChartEntry::where('player_id', $backup->id)->update(['depth_rank' => 1]);
    expect(projectedQb($game)['reason'])->toBe('ambiguous_available_depth_chart_qb');
});

it('uses UTC kickoff storage when rejecting a post kickoff depth snapshot', function () {
    [$game, $starter] = qbAvailabilityFixture();
    // 20:00 stored UTC is 15:00 Central, not 20:00 Central.
    $snapshot = DepthChartSnapshot::create(['snapshot_uuid' => (string) Str::uuid(), 'team_id' => $game->home_team_id,
        'espn_team_id' => $game->homeTeam->espn_id, 'season' => 2026, 'provider' => 'espn',
        'observed_at' => '2026-09-20 16:00:00', 'payload_hash' => hash('sha256', 'post-kickoff-local'), 'entry_count' => 1]);
    $snapshot->entries()->create(['player_id' => $starter->id, 'position_slot_key' => 'QB', 'position_code' => 'QB',
        'espn_athlete_id' => $starter->espn_id, 'depth_rank' => 1, 'is_starter' => true, 'observed_at' => '2026-09-20 16:00:00']);
    $this->travelTo('2026-09-21 10:00:00');
    $game->update(['status' => 'STATUS_FINAL']);
    expect(projectedQb($game))->toBeNull();
});

it('uses the next available quarterback when both QB1 and QB2 are excluded', function () {
    [$game, $starter, $backup, $third] = qbAvailabilityFixture();
    qbInjurySnapshot($game, [$starter->id => 'Doubtful', $backup->id => 'Out']);
    expect(projectedQb($game)['qb_id'])->toBe($third->id);
});

it('does not hold a questionable projected starter and rejects a doubtful starter left in a forecast', function () {
    [$game, $starter] = qbAvailabilityFixture();
    $service = app(QuarterbackAvailability::class);
    $metadata = ['game_depth_charts' => ['home' => ['qb_id' => $starter->id, 'qb_name' => $starter->full_name]]];
    qbInjurySnapshot($game, [$starter->id => 'Questionable']);
    expect($service->forecastHolds($service->forecastDesignations($game, $metadata)))->toBeEmpty();
    qbInjurySnapshot($game, [$starter->id => 'Doubtful'], now()->toDateTimeString());
    expect($service->forecastHolds($service->forecastDesignations($game, $metadata)))
        ->toBe(['home_starting_qb_unavailable_in_forecast']);
    $metadata['game_depth_charts']['home'] = projectedQb($game);
    expect($service->forecastHolds($service->forecastDesignations($game, $metadata)))->toBeEmpty();
});

it('does not borrow QB experience from another roster season or team', function (int $rosterSeason, string $rosterTeam, ?int $expectedExperience) {
    [$game] = qbAvailabilityFixture();
    DB::table('nflverse_rosters')->insert(['nflverse_roster_key' => 'scope-test',
        'season' => $rosterSeason, 'team' => $rosterTeam, 'gsis_id' => '00-0000701',
        'full_name' => 'Roster Quarterback', 'years_exp' => 8]);
    $context = (new ReflectionMethod(GeneratePredictionFromHistoricalElo::class, 'nflverseQbContextFromPlayer'))
        ->invoke(app(GeneratePredictionFromHistoricalElo::class), '00-0000701', $game, 'SEA', ['qb_name' => 'Observed Quarterback']);
    expect($context['experience'])->toBe($expectedExperience)
        ->and($context['experience_bucket'])->toBe($expectedExperience === null ? 'unknown_limited_starter' : 'long_tenured')
        ->and($context['qb_id'])->toBe('00-0000701')
        ->and($context['qb_name'])->toBe('Observed Quarterback')
        ->and($context['qb_id_namespace'])->toBe('gsis');
})->with([[2027, 'SEA', null], [2025, 'SEA', null], [2026, 'ARI', null], [2026, 'SEA', 8]]);

it('labels local player QB identities without converting them to provider athlete IDs', function () {
    [$game, $starter] = qbAvailabilityFixture();
    $context = projectedQb($game);
    expect($context['qb_id'])->toBe($starter->id)
        ->and($context['qb_id_namespace'])->toBe('nfl_players.id');
});

it('keeps GSIS and local player IDs distinct while retaining name-backed injury guards', function () {
    $availability = app(QuarterbackAvailability::class);
    $evidence = [['player_id' => 123, 'player_name' => 'Injured Quarterback']];
    expect($availability->excludes($evidence, '00-0000123', 'Other Quarterback'))->toBeFalse()
        ->and($availability->excludes($evidence, '00-0000123', 'Injured Quarterback'))->toBeTrue()
        ->and($availability->excludes($evidence, 123, 'Injured Quarterback'))->toBeTrue();
});

it('uses season and team scoped athlete evidence for historical ESPN QB experience', function (string $case, ?int $expected) {
    [$game, $starter] = qbAvailabilityFixture();
    $starter->update(['experience' => 8]);
    $game->update(['game_date' => '2026-09-10', 'status' => 'STATUS_FINAL']);
    $snapshot = DepthChartSnapshot::create(['snapshot_uuid' => (string) Str::uuid(), 'team_id' => $game->home_team_id,
        'espn_team_id' => $game->homeTeam->espn_id, 'season' => 2026, 'provider' => 'espn',
        'observed_at' => '2026-09-09 12:00:00', 'payload_hash' => hash('sha256', $case), 'entry_count' => 1]);
    $snapshot->entries()->create(['player_id' => $starter->id, 'espn_athlete_id' => $starter->espn_id,
        'position_slot_key' => 'QB', 'position_code' => 'QB', 'depth_rank' => 1, 'is_starter' => true,
        'observed_at' => '2026-09-09 12:00:00']);
    if ($case !== 'missing') {
        DB::table('nflverse_rosters')->insert(['nflverse_roster_key' => 'espn-experience-test',
            'season' => $case === 'future-season' ? 2027 : 2026,
            'team' => $case === 'wrong-team' ? 'ARI' : 'SEA',
            'espn_id' => $case === 'wrong-athlete' ? 'other-athlete' : $starter->espn_id,
            'gsis_id' => '00-0000701', 'full_name' => $starter->full_name, 'years_exp' => 2]);
        if ($case === 'ambiguous') {
            DB::table('nflverse_rosters')->insert(['nflverse_roster_key' => 'espn-experience-duplicate',
                'season' => 2026, 'team' => 'SEA', 'espn_id' => $starter->espn_id,
                'gsis_id' => '00-0000702', 'years_exp' => 4]);
        }
    }
    $before = projectedQb($game);
    expect($before['experience'])->toBe($expected)
        ->and($before['experience_bucket'])->toBe($expected === null ? 'unknown_limited_starter' : 'developing')
        ->and($before['qb_id'])->toBe($starter->id)
        ->and($before['identity_status'])->toBe('projected_not_confirmed_starter');
    $starter->update(['experience' => 15]);
    expect(projectedQb($game))->toBe($before);
})->with([['matching', 2], ['missing', null], ['future-season', null], ['wrong-team', null], ['wrong-athlete', null], ['ambiguous', null]]);

it('describes eight years as tenure rather than elite ability without changing its score', function () {
    $action = app(GeneratePredictionFromHistoricalElo::class);
    $bucket = (new ReflectionMethod($action, 'qbExperienceBucket'))->invoke($action, 8, 0);
    expect($bucket)->toBe('long_tenured')
        ->and((new ReflectionMethod($action, 'qbExperienceScore'))->invoke($action, $bucket))->toBe(0.75)
        ->and((new ReflectionMethod($action, 'qbExperienceScore'))->invoke($action, 'elite_veteran'))->toBe(0.75);
});

it('uses scoped experience through the historical prior-game QB selector too', function () {
    [$game, $starter] = qbAvailabilityFixture();
    $starter->update(['experience' => 8]);
    $game->update(['game_date' => '2026-09-10', 'status' => 'STATUS_FINAL']);
    $prior = Game::factory()->create(['home_team_id' => $game->home_team_id, 'away_team_id' => $game->away_team_id, 'season' => 2026,
        'season_type' => '2', 'game_date' => '2026-09-01', 'status' => 'STATUS_FINAL']);
    PlayerStat::create(['game_id' => $prior->id, 'team_id' => $game->home_team_id,
        'player_id' => $starter->id, 'passing_attempts' => 35, 'passing_yards' => 245]);
    DB::table('nflverse_rosters')->insert(['nflverse_roster_key' => 'prior-selector-experience',
        'season' => 2026, 'team' => 'SEA', 'espn_id' => $starter->espn_id, 'years_exp' => 2]);
    $context = (new ReflectionMethod(GeneratePredictionFromHistoricalElo::class, 'qbContextForGame'))
        ->invoke(app(GeneratePredictionFromHistoricalElo::class), $game, $game->home_team_id);
    expect($context['qb_id'])->toBe($starter->id)->and($context['experience'])->toBe(2)
        ->and($context['projected_from_prior_game'])->toBeTrue()->and($context['prior_attempts'])->toBe(35);
});

it('does not let a target-game passing line bypass an IR exclusion', function () {
    [$game, $starter, $backup] = qbAvailabilityFixture();
    qbInjurySnapshot($game, [$starter->id => 'Injured Reserve']);
    PlayerStat::create(['game_id' => $game->id, 'player_id' => $starter->id,
        'team_id' => $game->home_team_id, 'passing_attempts' => 30, 'passing_yards' => 250]);
    $context = (new ReflectionMethod(GeneratePredictionFromHistoricalElo::class, 'qbContextForGame'))
        ->invoke(app(GeneratePredictionFromHistoricalElo::class), $game, $game->home_team_id);
    expect($context['qb_id'])->toBe($backup->id)
        ->and($context['availability_exclusions'][0]['status'])->toBe('Injured Reserve');
});

it('does not let a target-game nflverse passing line bypass an IR exclusion', function () {
    [$game, $starter, $backup] = qbAvailabilityFixture();
    qbInjurySnapshot($game, [$starter->id => 'Injured Reserve']);
    DB::table('nflverse_weekly_player_stats')->insert(['nflverse_weekly_stat_key' => 'ir-bypass-test',
        'nfl_game_id' => $game->id, 'season' => 2026, 'week' => 2, 'team' => 'SEA',
        'player_id' => '00-0000701', 'player_display_name' => $starter->full_name, 'passing_attempts' => 30]);
    $context = (new ReflectionMethod(GeneratePredictionFromHistoricalElo::class, 'qbContextForGame'))
        ->invoke(app(GeneratePredictionFromHistoricalElo::class), $game, $game->home_team_id);
    expect($context['qb_id'])->toBe($backup->id);
});

it('respects IR for a stored GSIS forecast without guessing a missing quarterback name', function () {
    [$game, $starter] = qbAvailabilityFixture();
    qbInjurySnapshot($game, [$starter->id => 'Injured Reserve']);
    DB::table('nflverse_rosters')->insert(['nflverse_roster_key' => 'gsis-availability-link', 'season' => 2026,
        'team_id' => $game->home_team_id, 'team' => 'SEA', 'gsis_id' => '00-0000701', 'espn_id' => $starter->espn_id]);
    $metadata = ['qb_form' => ['home' => ['qb_id' => '00-0000701', 'qb_id_namespace' => 'gsis']]];
    $service = app(QuarterbackAvailability::class);
    $result = $service->forecastDesignations($game, $metadata);
    expect($result['home']['unavailable'])->toBeTrue()
        ->and($result['home']['player_id'])->toBe('00-0000701')
        ->and($result['home']['projected_player'])->toBeNull()
        ->and($service->forecastHolds($result))->toContain('home_starting_qb_unavailable_in_forecast');
    DB::table('nflverse_rosters')->update(['season' => 2027]);
    expect($service->forecastDesignations($game, $metadata)['home']['unavailable'])->toBeFalse();
});

it('selects historical injury snapshots at the kickoff instant in the observation storage timezone', function (string $date, string $time, string $before, string $after) {
    config(['app.timezone' => 'America/Chicago']);
    $this->travelTo('2026-12-11 12:00:00');
    [$game, $starter] = qbAvailabilityFixture();
    $game->update(['game_date' => $date, 'game_time' => $time, 'status' => 'STATUS_FINAL']);
    qbInjurySnapshot($game, [$starter->id => 'Out'], $before);
    qbInjurySnapshot($game, [$starter->id => 'Available'], $after);
    $facts = app(QuarterbackAvailability::class)->forGame($game, $game->home_team_id);
    expect($facts)->toHaveCount(1)->and($facts[0]['player_id'])->toBe($starter->id)
        ->and($facts[0]['status'])->toBe('Out')
        ->and($facts[0]['published_at'])->toContain(substr($before, 0, 10));
})->with([
    ['2026-09-20', '20:00:00', '2026-09-20 14:00:00', '2026-09-20 16:00:00'],
    ['2026-09-21', '01:15:00', '2026-09-20 20:00:00', '2026-09-20 21:00:00'],
    ['2026-11-08', '21:00:00', '2026-11-08 14:00:00', '2026-11-08 16:00:00'],
]);

it('enforces ID-backed injuries despite suffix differences throughout nflverse QB selection', function (string $path) {
    [$game, $starter, $backup] = qbAvailabilityFixture();
    $starter->update(['full_name' => 'Mapped Quarterback II']);
    DepthChartEntry::where('team_id', $game->home_team_id)->delete();
    foreach ([[$starter, '00-0000701', 'Mapped Quarterback', 1], [$backup, '00-0000702', $backup->full_name, 2]] as [$player, $gsis, $name, $rank]) {
        DB::table('nflverse_rosters')->insert(['nflverse_roster_key' => $gsis, 'season' => 2026,
            'team_id' => $game->home_team_id, 'team' => 'SEA', 'gsis_id' => $gsis, 'espn_id' => $player->espn_id,
            'full_name' => $name, 'position' => 'QB']);
        DB::table('nflverse_depth_charts')->insert(['nflverse_depth_chart_key' => $gsis, 'season' => 2026,
            'week' => 2, 'team' => 'SEA', 'position' => 'QB', 'gsis_id' => $gsis, 'full_name' => $name,
            'depth_rank' => $rank, 'source_updated_at' => now()->subHour()]);
    }
    qbInjurySnapshot($game, [$starter->id => 'Injured Reserve']);
    if ($path !== 'depth') {
        $statGame = $path === 'target-line' ? $game : Game::factory()->create([
            'home_team_id' => $game->home_team_id, 'away_team_id' => $game->away_team_id,
            'season' => 2026, 'season_type' => '2', 'game_date' => '2026-09-10', 'status' => 'STATUS_FINAL']);
        DB::table('nflverse_weekly_player_stats')->insert(['nflverse_weekly_stat_key' => 'suffix-'.$path,
            'nfl_game_id' => $statGame->id, 'season' => 2026, 'week' => 2, 'team' => 'SEA',
            'player_id' => '00-0000701', 'player_display_name' => 'Mapped Quarterback', 'passing_attempts' => 30]);
    }
    $method = $path === 'prior-game' ? 'projectedQbContextFromNflversePriorGames' : 'qbContextForGame';
    $context = (new ReflectionMethod(GeneratePredictionFromHistoricalElo::class, $method))
        ->invoke(app(GeneratePredictionFromHistoricalElo::class), $game, $game->home_team_id);
    expect($context['qb_id'])->toBe($path === 'prior-game' ? null : '00-0000702');
    if ($path === 'prior-game') {
        expect($context['reason'])->toBe('prior_game_qb_unavailable');
    }
})->with(['depth', 'target-line', 'prior-game']);

it('lets a newer exact-ID secondary clearance supersede an older suffix-variant injury', function () {
    [$game, $starter] = qbAvailabilityFixture();
    $starter->update(['full_name' => 'Mapped Quarterback II']);
    qbInjurySnapshot($game, [$starter->id => 'Injured Reserve']);
    DB::table('nflverse_rosters')->insert(['nflverse_roster_key' => 'suffix-clearance', 'season' => 2026,
        'team_id' => $game->home_team_id, 'team' => 'SEA', 'gsis_id' => '00-0000701', 'espn_id' => $starter->espn_id]);
    DB::table('nflverse_injuries')->insert(['nflverse_injury_key' => 'suffix-clearance', 'season' => 2026,
        'season_type' => 'REG', 'week' => 2, 'team' => 'SEA', 'position' => 'QB', 'gsis_id' => '00-0000701',
        'full_name' => 'Mapped Quarterback', 'report_status' => 'Available',
        'source_updated_at' => now()->subMinutes(5), 'updated_at' => now()->subMinutes(5)]);
    expect(app(QuarterbackAvailability::class)->forGame($game, $game->home_team_id))->toBeEmpty();
});

it('carries a secondary GSIS injury into ESPN local-player selection without name guessing', function () {
    [$game, $starter, $backup] = qbAvailabilityFixture();
    $starter->update(['full_name' => 'Mapped Quarterback II']);
    DB::table('nflverse_rosters')->insert(['nflverse_roster_key' => 'secondary-injury-link', 'season' => 2026,
        'team_id' => $game->home_team_id, 'team' => 'SEA', 'gsis_id' => '00-0000701', 'espn_id' => $starter->espn_id]);
    DB::table('nflverse_injuries')->insert(['nflverse_injury_key' => 'secondary-injury-link', 'season' => 2026,
        'season_type' => 'REG', 'week' => 2, 'team' => 'SEA', 'position' => 'QB', 'gsis_id' => '00-0000701',
        'full_name' => 'Mapped Quarterback', 'report_status' => 'Out',
        'source_updated_at' => now()->subMinutes(5), 'updated_at' => now()->subMinutes(5)]);
    expect(projectedQb($game)['qb_id'])->toBe($backup->id);
});

it('selects the available backup in a historical pregame reconstruction despite a post-kickoff clearance', function () {
    $this->travelTo('2026-12-11 12:00:00');
    [$game, $starter, $backup] = qbAvailabilityFixture();
    $game->update(['game_date' => '2026-09-20', 'game_time' => '20:00:00', 'status' => 'STATUS_FINAL']);
    $snapshot = DepthChartSnapshot::create(['snapshot_uuid' => (string) Str::uuid(), 'team_id' => $game->home_team_id,
        'espn_team_id' => $game->homeTeam->espn_id, 'season' => 2026, 'provider' => 'espn',
        'observed_at' => '2026-09-20 13:00:00', 'payload_hash' => hash('sha256', 'historical-injury-clock'), 'entry_count' => 2]);
    foreach ([[$starter, 1], [$backup, 2]] as [$player, $rank]) {
        $snapshot->entries()->create(['player_id' => $player->id, 'espn_athlete_id' => $player->espn_id,
            'position_slot_key' => 'QB', 'position_code' => 'QB', 'depth_rank' => $rank,
            'is_starter' => $rank === 1, 'observed_at' => '2026-09-20 13:00:00']);
    }
    qbInjurySnapshot($game, [$starter->id => 'Out'], '2026-09-20 14:00:00');
    qbInjurySnapshot($game, [$starter->id => 'Available'], '2026-09-20 16:00:00');
    $context = (new ReflectionMethod(GeneratePredictionFromHistoricalElo::class, 'qbContextForGame'))
        ->invoke(app(GeneratePredictionFromHistoricalElo::class), $game, $game->home_team_id);
    expect($context['qb_id'])->toBe($backup->id)
        ->and($context['availability_exclusions'][0]['status'])->toBe('Out');
});
