<?php

use App\Actions\CFB\GeneratePrediction;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\Game;
use App\Models\CFB\Prediction;
use App\Models\CFB\Team;
use App\Models\CFB\TeamSeasonAffiliation;
use App\Services\CFB\Elo\CfbEloExecutionProfile;
use App\Services\CFB\Predictions\CfbEloInputCapture;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;
use Tests\Support\ObservedCfbGameFixture;

uses(StandaloneEloTestCase::class);

function profileLegacyTarget(): Game
{
    $home = Team::factory()->create(['division' => 'FBS', 'espn_id' => '100', 'elo_rating' => 2100]);
    $away = Team::factory()->create(['division' => 'FBS', 'espn_id' => '200', 'elo_rating' => 1900]);
    foreach ([$home, $away] as $team) {
        TeamSeasonAffiliation::create(['team_id' => $team->id, 'season' => 2026,
            'subdivision' => 'FBS', 'conference' => 'Synthetic', 'source' => 'synthetic_legacy_profile']);
    }
    $game = Game::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
        'season' => 2026, 'season_type' => '2', 'week' => 1, 'status' => 'STATUS_SCHEDULED',
        'home_score' => null, 'away_score' => null, 'neutral_site' => false]);

    return ObservedCfbGameFixture::observe($game, '2026-09-03T12:00:00Z');
}

it('keeps explicit profile previews on the owned historical reader even when legacy fallback is toggled', function (bool $fallback): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-02T12:00:00Z'));
    config()->set('cfb.predictions.use_previous_season_elo_fallback', $fallback);
    try {
        $game = profileLegacyTarget();
        $capture = app(CfbEloInputCapture::class);
        $generator = app(GeneratePrediction::class);
        $result = $capture->captureForProfile($game,
            fn (Game $current, object $owner) => $generator->previewCaptured($current, $owner),
            CfbEloExecutionProfile::prospectiveFinalRecovery());
        expect($result)->not->toBeNull()->and($result['home_elo'])->toBe(1500)->and($result['away_elo'])->toBe(1500)
            ->and($result['model_version'])->toBe('rules-v1+cfb-elo-2.0.3')
            ->and(data_get($result, '_snapshot.model_metadata.cfb_elo_point_in_time.home.qualified'))->toBeFalse()
            ->and(data_get($result, '_snapshot.model_metadata.cfb_elo_input_capture.execution_profile.model_version'))->toBe('cfb-elo-2.0.3')
            ->and(Prediction::query()->count())->toBe(0)->and(DB::connection()->transactionLevel())->toBe(0);
        $old = $generator->preview($game);
        expect($old['model_version'])->toBe('rules-v1')->and($old['home_elo'])->toBe(2100)->and($old['away_elo'])->toBe(1900)
            ->and(data_get($old, '_snapshot.model_metadata.cfb_elo_point_in_time'))->toBeNull()
            ->and(data_get($old, '_snapshot.model_metadata.cfb_elo_input_capture.policy'))->toBe('cfb-owned-ancestor-input-cohort-v1');
    } finally {
        $this->travelBack();
    }
})->with([true, false]);

it('refuses an expired captured owner and restores the legacy preview context for retry', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-02T12:00:00Z'));
    try {
        $game = profileLegacyTarget();
        $owner = app(CfbEloInputCapture::class)->captureForProfile($game, fn (Game $current, object $owner) => $owner,
            CfbEloExecutionProfile::prospectiveFinalRecovery());
        $generator = app(GeneratePrediction::class);
        expect(fn () => $generator->previewCaptured($game, $owner))->toThrow(EloAdmissionRefused::class);
        $old = $generator->preview($game);
        expect($old['model_version'])->toBe('rules-v1')->and($old['home_elo'])->toBe(2100)
            ->and(Prediction::query()->count())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
    } finally {
        $this->travelBack();
    }
});
