<?php

use App\Actions\CFB\CalculateElo;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\EloRating;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Models\CFB\TeamSeasonAffiliation;
use App\Services\CFB\Elo\CfbEloExecutionProfile;
use App\Services\CFB\Elo\CfbEloReceipt;
use App\Services\CFB\Elo\CfbFinalStartObservation;
use App\Services\CFB\Predictions\CfbEloInputCapture;
use App\Services\CFB\Predictions\CfbPointInTimeElo;
use App\Services\Predictions\CanonicalPayloadHasher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;
use Tests\Support\ObservedCfbGameFixture;

uses(StandaloneEloTestCase::class);

function profilePointInTimeObservedCfbGame(Team $home, Team $away, int $season, string $kickoff, bool $final = false): Game
{
    $home->update(['espn_id' => '100', 'division' => 'FBS']);
    $away->update(['espn_id' => '200', 'division' => 'FBS']);
    foreach ([$home, $away] as $team) {
        TeamSeasonAffiliation::firstOrCreate(['team_id' => $team->id, 'season' => $season],
            ['subdivision' => 'FBS', 'conference' => 'Synthetic', 'source' => 'synthetic_reader_selection']);
    }
    $game = Game::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
        'season' => $season, 'week' => $final ? 1 : 2, 'season_type' => '2', 'neutral_site' => false,
        'status' => 'STATUS_SCHEDULED', 'home_score' => $final ? 21 : null, 'away_score' => $final ? 14 : null]);
    $game = ObservedCfbGameFixture::observe($game, $kickoff);
    if ($final) {
        $game->update(['status' => 'STATUS_FINAL']);
        $previous = CarbonImmutable::getTestNow();
        try {
            CarbonImmutable::setTestNow(CarbonImmutable::parse($kickoff)->addMinutes(30));
            $source = [...$game->fresh()->getAttributes(), 'home_provider_team_id' => '100', 'away_provider_team_id' => '200'];
            $summary = ['header' => ['id' => (string) $game->espn_event_id, 'season' => ['year' => $season], 'competitions' => [[
                'date' => $kickoff, 'dateValid' => true, 'timeValid' => true,
                'status' => ['type' => ['name' => 'STATUS_FINAL', 'completed' => true]],
                'competitors' => [['homeAway' => 'home', 'team' => ['id' => '100'], 'score' => '21'],
                    ['homeAway' => 'away', 'team' => ['id' => '200'], 'score' => '14']],
            ]]]];
            $receipt = app(CfbFinalStartObservation::class)->propose($source, $summary);
            DB::table('cfb_games')->where('id', $game->id)->update([
                'kickoff_observation' => app(CanonicalPayloadHasher::class)->encode($receipt),
            ]);
        } finally {
            CarbonImmutable::setTestNow($previous);
        }
    }

    return $game->fresh();
}

/** Synthetic prospective producer at an explicitly frozen UTC clock, never a legacy-data backfill. */
function profilePointInTimeSyntheticReceipt(string $kind, array $facts, string $utc): array
{
    $previous = CarbonImmutable::getTestNow();
    try {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($utc, 'UTC'));

        return app(CfbEloReceipt::class)->withExecutionProfile(CfbEloExecutionProfile::prospectiveFinalRecovery())->{$kind}($facts);
    } finally {
        CarbonImmutable::setTestNow($previous);
    }
}

/** Exact synthetic recorded-rating inputs for reader selection, not a calculator-math oracle. */
function profilePointInTimePairedCfbHistory(Team $home, Team $away, Game $game, float $rating, string $initialAt, string $observedAt): array
{
    $rows = [];
    $calculator = app(CalculateElo::class)->withExecutionProfile(CfbEloExecutionProfile::prospectiveFinalRecovery());
    $calculator->bindSourceTeams([$game], collect([$home, $away])->keyBy('id'));
    $fingerprint = $calculator->fingerprint($game);
    foreach ([[$home, $rating], [$away, 3000 - $rating]] as [$team, $value]) {
        $initial = DB::table('cfb_elo_season_initializations')->insertGetId(profilePointInTimeSyntheticReceipt('initialization', [
            'team_id' => $team->id, 'season' => $game->season, 'model_version' => 'cfb-elo-2.0.3',
            'prior_rating' => 1500, 'initial_rating' => 1500, 'regression_factor' => 0.3,
            'source_rating_id' => null, 'active_slot' => 1, 'created_at' => $initialAt, 'updated_at' => $initialAt,
        ], $initialAt));
        $row = EloRating::create(profilePointInTimeSyntheticReceipt('history', [
            'team_id' => $team->id, 'game_id' => $game->id, 'season' => $game->season,
            'week' => $game->week, 'season_type' => $game->season_type, 'date' => null, 'elo_before' => 1500,
            'elo_rating' => $value, 'elo_change' => $value - 1500, 'model_version' => 'cfb-elo-2.0.3',
            'result_fingerprint' => $fingerprint, 'season_initialization_id' => $initial, 'active_slot' => 1,
            'rebuilt_at' => null, 'created_at' => $observedAt, 'updated_at' => $observedAt,
        ], $observedAt));
        $rows[] = $row->fresh();
    }

    return $rows;
}

/** Simulate a new synthetic publication now, not a rewritten interpretation of an old wall carrier. */
function profilePointInTimeRepublishSyntheticHistory(EloRating $row, string $utc, bool $rebuilt): void
{
    $facts = $row->fresh()->getAttributes();
    $sqlUtc = CarbonImmutable::parse($utc, 'UTC')->utc()->format('Y-m-d H:i:s');
    $facts['rebuilt_at'] = $rebuilt ? $sqlUtc : null;
    $facts['updated_at'] = $sqlUtc;
    $facts = profilePointInTimeSyntheticReceipt('history', $facts, $utc);
    unset($facts['id']);
    DB::table('cfb_elo_ratings')->where('id', $row->id)->update($facts);
}

function profilePointInTimeCapturedCfbRating(Game $target, int $teamId, CarbonImmutable $capturedAt, CarbonImmutable $cutoffAt): array
{
    return app(CfbEloInputCapture::class)->captureForProfile($target, function (Game $current, object $owner) use ($teamId, $capturedAt, $cutoffAt): array {
        return app(CfbPointInTimeElo::class)->forTeam($teamId, (int) $current->season, $capturedAt, $cutoffAt, owner: $owner);
    }, CfbEloExecutionProfile::prospectiveFinalRecovery());
}

it('under the explicit prospective profile selects observed prior-game versioned ratings instead of mutable team Elo or later result rows', function () {
    $team = Team::factory()->create(['elo_rating' => 1900]);
    $away = Team::factory()->create(['elo_rating' => 1500]);
    $game = profilePointInTimeObservedCfbGame($team, $away, 2026, '2026-09-01T05:00:00Z', final: true);
    [$row] = profilePointInTimePairedCfbHistory($team, $away, $game, 1520, '2026-08-01', '2026-09-01 06:00:00');
    $target = profilePointInTimeObservedCfbGame($team, $away, 2026, '2026-09-03T12:00:00Z');
    $capturedAt = CarbonImmutable::parse('2026-09-02');
    $cutoffAt = CarbonImmutable::parse('2026-09-03');
    $result = profilePointInTimeCapturedCfbRating($target, $team->id, $capturedAt, $cutoffAt);
    expect($result['rating'])->toBe(1520.0)->and($result['evidence']['history_id'])->toBe($row->id)
        ->and($result['evidence']['qualified'])->toBeTrue();
    profilePointInTimeRepublishSyntheticHistory($row, '2026-09-04T00:00:00Z', true);
    $result = profilePointInTimeCapturedCfbRating($target, $team->id, $capturedAt, $cutoffAt);
    expect($result['rating'])->toBe(1500.0)->and($result['evidence']['history_id'])->toBeNull()
        ->and($result['evidence']['source_kind'])->toBe('season_initialization');
});

it('under the explicit prospective profile uses an explicitly unqualified default when no observed history or initialization exists', function () {
    $team = Team::factory()->create(['elo_rating' => 2100]);
    $away = Team::factory()->create(['elo_rating' => 1500]);
    $target = profilePointInTimeObservedCfbGame($team, $away, 2026, '2026-09-03T12:00:00Z');
    $result = profilePointInTimeCapturedCfbRating($target, $team->id, CarbonImmutable::parse('2026-09-02'), CarbonImmutable::parse('2026-09-03'));
    expect($result['rating'])->toBe(1500.0)->and($result['evidence']['qualified'])->toBeFalse();
});

it('under the explicit prospective profile derives an auditable preseason baseline from only the immediately preceding verified season', function () {
    $team = Team::factory()->create(['elo_rating' => 2200]);
    $away = Team::factory()->create(['elo_rating' => 1500]);
    $game = profilePointInTimeObservedCfbGame($team, $away, 2025, '2025-12-01T12:00:00Z', final: true);
    [$row] = profilePointInTimePairedCfbHistory($team, $away, $game, 1600, '2025-08-01', '2025-12-02');
    $target = profilePointInTimeObservedCfbGame($team, $away, 2026, '2026-08-26T12:00:00Z');
    $capture = CarbonImmutable::parse('2026-08-25');
    $cutoff = CarbonImmutable::parse('2026-08-26');
    $result = profilePointInTimeCapturedCfbRating($target, $team->id, $capture, $cutoff);
    expect($result['rating'])->toBe(1570.0)->and($result['evidence']['qualified'])->toBeTrue()
        ->and($result['evidence']['source_kind'])->toBe('derived_season_initialization')
        ->and($result['evidence']['source_history_id'])->toBe($row->id)
        ->and($result['evidence']['season_initialization_id'])->toBeNull()
        ->and(DB::table('cfb_elo_season_initializations')->where('season', 2026)->count())->toBe(0);
    $later = profilePointInTimeObservedCfbGame($team, $away, 2027, '2027-08-26T12:00:00Z');
    expect(profilePointInTimeCapturedCfbRating($later, $team->id, $capture->addYear(), $cutoff->addYear())['evidence']['qualified'])->toBeFalse();
    config()->set('cfb.elo.offseason_regression_factor', 0.4);
    try {
        // Changed configuration now refuses the captured ancestor cohort before the reader can qualify it.
        expect(fn () => profilePointInTimeCapturedCfbRating($target, $team->id, $capture, $cutoff))
            ->toThrow(EloAdmissionRefused::class, 'cfb_receipt_missing_or_changed_requires_review');
    } finally {
        config()->set('cfb.elo.offseason_regression_factor', 0.3);
    }
    profilePointInTimeRepublishSyntheticHistory($row, '2026-09-01T00:00:00Z', true);
    expect(profilePointInTimeCapturedCfbRating($target, $team->id, $capture, $cutoff)['evidence']['qualified'])->toBeFalse();
    DB::table('cfb_elo_ratings')->where('id', $row->id)->update(['rebuilt_at' => null, 'model_version' => null]);
    expect(fn () => profilePointInTimeCapturedCfbRating($target, $team->id, $capture, $cutoff))
        ->toThrow(EloAdmissionRefused::class, 'cfb_incomplete_or_corrected_ancestor_source_requires_reviewed_rebuild');
});
