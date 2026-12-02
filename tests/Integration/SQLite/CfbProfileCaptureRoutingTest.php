<?php

use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Models\CFB\TeamSeasonAffiliation;
use App\Services\CFB\Elo\CfbEloExecutionProfile;
use App\Services\CFB\Predictions\CfbEloInputCapture;
use App\Services\CFB\Predictions\CfbPointInTimeElo;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;
use Tests\Support\ObservedCfbGameFixture;

uses(StandaloneEloTestCase::class);

function profileCaptureTarget(): Game
{
    $teams = Team::factory()->count(2)->create(['division' => 'FBS', 'elo_rating' => 2100]);
    foreach ($teams as $index => $team) {
        $team->update(['espn_id' => (string) (100 + $index)]);
        TeamSeasonAffiliation::create(['team_id' => $team->id, 'season' => 2026,
            'subdivision' => 'FBS', 'conference' => 'Synthetic', 'source' => 'synthetic_capture_profile']);
    }
    $game = Game::factory()->create(['home_team_id' => $teams[0]->id, 'away_team_id' => $teams[1]->id,
        'season' => 2026, 'season_type' => '2', 'week' => 1, 'status' => 'STATUS_SCHEDULED',
        'home_score' => null, 'away_score' => null, 'neutral_site' => false]);

    return ObservedCfbGameFixture::observe($game, '2026-09-03T12:00:00Z');
}

it('selects the server-owned profile for unqualified point-in-time defaults without changing the default capture', function (): void {
    $game = profileCaptureTarget();
    $capture = app(CfbEloInputCapture::class);
    $profile = CfbEloExecutionProfile::prospectiveFinalRecovery();
    $callback = function (Game $current, object $owner) use ($capture): array {
        return [$capture->executionProfile($owner)->modelVersion,
            app(CfbPointInTimeElo::class)->forTeam($current->home_team_id, 2026,
                CarbonImmutable::parse('2026-09-02T00:00:00Z'), CarbonImmutable::parse('2026-09-03T12:00:00Z'), owner: $owner)];
    };
    [$model, $result] = $capture->captureForProfile($game, $callback, $profile);
    expect($model)->toBe('cfb-elo-2.0.3')->and($result['rating'])->toBe(1500.0)
        ->and($result['evidence']['qualified'])->toBeFalse()
        ->and($result['evidence']['ancestor_capture']['policy'])->toBe('cfb-owned-ancestor-input-cohort-v2');
    [$model, $result] = $capture->capture($game, $callback);
    expect($model)->toBe('cfb-elo-2.0.2')->and($result['evidence']['ancestor_capture']['policy'])->toBe('cfb-owned-ancestor-input-cohort-v1')
        ->and(array_key_exists('execution_profile', $result['evidence']['ancestor_capture']))->toBeFalse()
        ->and(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
});

it('refuses nested profile substitution and clears the owner before a default retry', function (): void {
    $game = profileCaptureTarget();
    $capture = app(CfbEloInputCapture::class);
    $profile = CfbEloExecutionProfile::prospectiveFinalRecovery();
    expect(fn () => $capture->captureForProfile($game,
        fn (Game $current, object $owner) => $capture->capture($current, fn () => null, $owner), $profile))
        ->toThrow(EloAdmissionRefused::class, 'cfb_nested_capture_profile_changed');
    expect($capture->capture($game, fn (Game $current, object $owner) => $capture->executionProfile($owner)->modelVersion))
        ->toBe('cfb-elo-2.0.2')->and(DB::connection()->transactionLevel())->toBe(0);
});

it('refuses changed participant provider identities in the selected profile and permits a clean retry', function (): void {
    $game = profileCaptureTarget();
    $capture = app(CfbEloInputCapture::class);
    $profile = CfbEloExecutionProfile::prospectiveFinalRecovery();
    expect(fn () => $capture->captureForProfile($game, function (Game $current): void {
        $current->homeTeam->espn_id = '999';
    }, $profile))->toThrow(EloAdmissionRefused::class, 'cfb_input_team_cohort_changed');
    expect($capture->captureForProfile($game, fn (Game $current, object $owner) => $capture->executionProfile($owner)->modelVersion, $profile))
        ->toBe('cfb-elo-2.0.3')->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
});
