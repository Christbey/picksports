<?php

use App\Actions\NFL\GeneratePredictionFromHistoricalElo;
use App\Models\NFL\Game;
use App\Models\NFL\Player;
use App\Models\NFL\PlayerStat;
use App\Models\NFL\Prediction;
use App\Models\NFL\Team;
use App\Models\PredictionFeatureSnapshot;
use App\Services\NFL\NflTabularInputCapture;
use App\Services\NFL\NflTrueEpaReadinessService;
use App\Services\NFL\Predictions\NflRecommendationInputBuilder;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Predictions\PredictionDeliverySource;
use Carbon\CarbonImmutable;

beforeEach(function () {
    config(['app.timezone' => 'America/Chicago', 'nfl_ml.training_capture.enabled' => true]);
    $this->travelTo(CarbonImmutable::parse('2026-12-02T18:00:00Z'));
    $this->captureGame = Game::factory()->create([
        'home_team_id' => Team::factory()->create(['elo_rating' => 1530])->id,
        'away_team_id' => Team::factory()->create(['elo_rating' => 1490])->id,
        'season' => 2026, 'season_type' => '2', 'week' => 14,
        'game_date' => '2026-12-04', 'game_time' => '01:15:00',
        'status' => 'STATUS_SCHEDULED', 'home_score' => null, 'away_score' => null,
    ]);
});

afterEach(function () {
    $this->travelBack();
});

test('full historical capture freezes a numeric frame without publishing or changing configuration', function () {
    $original = config('nfl.predictions');
    $gameAttributes = $this->captureGame->getAttributes();
    $counts = [Prediction::count(), PredictionFeatureSnapshot::count()];
    $capture = app(NflTabularInputCapture::class)->capture($this->captureGame);
    expect($capture['status'])->toBe('captured')
        ->and($capture['game_start_at_utc'])->toBe('2026-12-04T01:15:00.000000Z')
        ->and($capture['features'])->toHaveKey('feature_model_win_probability')
        ->and($capture['profile_configuration_hash'])->toMatch('/^[a-f0-9]{64}$/')
        ->and(config('nfl.predictions'))->toBe($original)
        ->and($this->captureGame->getAttributes())->toBe($gameAttributes)
        ->and([Prediction::count(), PredictionFeatureSnapshot::count()])->toBe($counts);
    $hash = $capture['content_hash'];
    unset($capture['content_hash']);
    expect(app(CanonicalPayloadHasher::class)->hash($capture))->toBe($hash);
    $preview = app(GeneratePredictionFromHistoricalElo::class)->previewTrainingInputs($this->captureGame);
    expect($capture['features'])->toBe($preview['tabular_features']);
});

test('disabled capture performs no preview', function () {
    config(['nfl_ml.training_capture.enabled' => false]);
    $calculator = Mockery::mock(GeneratePredictionFromHistoricalElo::class);
    $calculator->shouldNotReceive('previewTrainingInputs');
    expect((new NflTabularInputCapture($calculator, app(CanonicalPayloadHasher::class)))->capture($this->captureGame))->toBeNull();
});

test('explicit private observation leaves public capture disabled and persists no forecast or evidence', function () {
    config(['nfl_ml.training_capture.enabled' => false]);
    $before = config('nfl.predictions');
    $capture = app(NflTabularInputCapture::class);
    expect($capture->capture($this->captureGame))->toBeNull();
    $first = $capture->captureForShadow($this->captureGame);
    $this->travel(1)->minutes();
    $second = $capture->captureForShadow($this->captureGame);
    expect($first['status'])->toBe('captured')->and($second['status'])->toBe('captured')
        ->and($second['features'])->toBe($first['features'])
        ->and($second['observed_at_utc'])->not->toBe($first['observed_at_utc'])
        ->and(config('nfl_ml.training_capture.enabled'))->toBeFalse()
        ->and(config('nfl.predictions'))->toBe($before)
        ->and($capture->capture($this->captureGame))->toBeNull()
        ->and(Prediction::count())->toBe(0)->and(PredictionFeatureSnapshot::count())->toBe(0);
});

test('capture refuses observations at or after canonical UTC kickoff', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-04T01:15:00Z'));
    expect(app(NflTabularInputCapture::class)->capture($this->captureGame)['reason'])->toBe('game_not_eligible');
});

test('failed profile preview restores the configured public forecast profile', function () {
    $original = config('nfl.predictions');
    $calculator = Mockery::mock(GeneratePredictionFromHistoricalElo::class)->makePartial();
    $calculator->shouldReceive('preview')->once()->andReturnUsing(function () {
        expect(config('nfl.predictions.historical_profile'))->toBe('full-historical');
        throw new RuntimeException('fixture failure');
    });
    $capture = new NflTabularInputCapture($calculator, app(CanonicalPayloadHasher::class));
    expect($capture->capture($this->captureGame)['reason'])->toBe('feature_capture_refused')
        ->and(config('nfl.predictions'))->toBe($original);
});

test('capture refuses a preview that crosses kickoff or changes its game context', function (string $mode) {
    $preview = app(GeneratePredictionFromHistoricalElo::class)->previewTrainingInputs($this->captureGame);
    $calculator = Mockery::mock(GeneratePredictionFromHistoricalElo::class);
    $calculator->shouldReceive('previewTrainingInputs')->once()->andReturnUsing(function (Game $game) use ($mode, $preview) {
        if ($mode === 'late') {
            $this->travelTo(CarbonImmutable::parse('2026-12-04T01:15:00Z'));
        } else {
            $game->game_time = '02:15:00';
        }

        return $preview;
    });
    expect((new NflTabularInputCapture($calculator, app(CanonicalPayloadHasher::class)))->capture($this->captureGame)['reason'])
        ->toBe('capture_context_changed');
})->with(['late', 'changed_clock']);

test('optional training capture preserves the canonical recommendation and retires no writer guards', function () {
    config(['prediction_lifecycle.canonical_pipeline.nfl' => true, 'prediction_lifecycle.canonical_reads.nfl' => true,
        'nfl.predictions.true_epa.custom_epa_quarantined' => true,
        'nfl_ml.training_capture.enabled' => false]);
    $builder = app(NflRecommendationInputBuilder::class);
    $baseline = $builder->capture($this->captureGame);
    config(['nfl_ml.training_capture.enabled' => true]);
    $captured = $builder->capture($this->captureGame);
    expect($captured['training_capture']['status'])->toBe('captured');
    unset($captured['training_capture']);
    expect($captured)->toBe($baseline)
        ->and(Prediction::count())->toBe(0)
        ->and(PredictionFeatureSnapshot::count())->toBe(0);
    expect(app(PredictionDeliverySource::class)->legacyWriterRetired('nfl'))->toBeTrue();
    expect(fn () => app(GeneratePredictionFromHistoricalElo::class)->execute($this->captureGame))->toThrow(LogicException::class, 'Legacy pregame writes are retired');
});

test('capture freezes prior QB form so later mutable statistics cannot rewrite the observation', function () {
    $prior = Game::factory()->create([
        'home_team_id' => $this->captureGame->home_team_id, 'away_team_id' => $this->captureGame->away_team_id,
        'season' => 2026, 'season_type' => '2', 'week' => 13,
        'game_date' => '2026-11-27', 'game_time' => '18:00:00', 'status' => 'STATUS_FINAL',
    ]);
    foreach ([$prior->home_team_id, $prior->away_team_id] as $teamId) {
        $player = Player::factory()->create(['team_id' => $teamId, 'position' => 'QB']);
        PlayerStat::factory()->create([
            'game_id' => $prior->id, 'team_id' => $teamId, 'player_id' => $player->id,
            'passing_attempts' => 35, 'passing_yards' => 280, 'passing_touchdowns' => 2,
            'interceptions_thrown' => 1, 'sacks_taken' => 2, 'rushing_yards' => 20,
        ]);
    }
    $capture = app(NflTabularInputCapture::class)->capture($this->captureGame);
    expect($capture['status'])->toBe('captured')
        ->and($capture['qb_form_context']['applied'])->toBeTrue()
        ->and($capture['qb_form_context']['home']['prior_attempts'])->toBe(35);
    $frozen = json_encode($capture, JSON_THROW_ON_ERROR);
    PlayerStat::query()->where('game_id', $prior->id)->update(['passing_yards' => 70]);
    $later = app(NflTabularInputCapture::class)->capture($this->captureGame->fresh());
    expect(json_encode($capture, JSON_THROW_ON_ERROR))->toBe($frozen)
        ->and($later['content_hash'])->not->toBe($capture['content_hash'])
        ->and($later['qb_form_context']['home']['prior_yards_per_attempt'])->not->toBe($capture['qb_form_context']['home']['prior_yards_per_attempt']);
});

test('recommendation capture preserves only the forecast supplied quarterback names for direct research', function (bool $named) {
    config(['nfl_ml.training_capture.enabled' => false]);
    $quarterbacks = ['home' => ['qb_id' => 701, 'qb_id_namespace' => 'nfl_players.id', 'identity_status' => 'projected_not_confirmed_starter'],
        'away' => ['qb_id' => '00-0000702', 'qb_id_namespace' => 'gsis', 'source' => 'nflverse_weekly_player_stats', 'prior_source' => 'nflverse_weekly_player_stats', 'identity_status' => 'projected_not_confirmed_starter']];
    if ($named) {
        $quarterbacks['home']['qb_name'] = 'Frozen Home Quarterback';
        $quarterbacks['away']['qb_name'] = 'Frozen Away Quarterback';
    }
    $preview = ['outputs' => ['predicted_spread' => 3.0, 'predicted_total' => 42.0, 'win_probability' => 0.6],
        'model_metadata' => ['qb_form' => $quarterbacks], 'model_version' => 'test-model', 'feature_version' => 'test-feature', 'blend_version' => 'test-blend'];
    $calculator = Mockery::mock(GeneratePredictionFromHistoricalElo::class);
    $calculator->shouldReceive('previewPregame')->once()->with($this->captureGame)->andReturn($preview);
    $epa = Mockery::mock(NflTrueEpaReadinessService::class);
    $epa->shouldReceive('prepare')->once();
    $beforeSettings = config('nfl');
    $capture = (new NflRecommendationInputBuilder($calculator, $epa, app(CanonicalPayloadHasher::class)))->capture($this->captureGame);

    expect($capture['model_metadata']['qb_form'])->toBe($quarterbacks)
        ->and($capture['outputs'])->toBe([...$preview['outputs'], 'calibration_inputs' => []])
        ->and(config('nfl'))->toBe($beforeSettings);
})->with([true, false]);
