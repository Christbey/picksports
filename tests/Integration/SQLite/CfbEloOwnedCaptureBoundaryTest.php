<?php

use App\Actions\CFB\CalculateElo;
use App\Actions\CFB\GenerateCanonicalPrediction;
use App\Actions\CFB\GeneratePrediction;
use App\Application\Predictions\Data\CalculationReleaseData;
use App\Exceptions\EloAdmissionRefused;
use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CalculationRelease;
use App\Models\CanonicalPrediction;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Models\CFB\TeamMetric;
use App\Models\CFB\TeamSeasonAffiliation;
use App\Models\EventInputSnapshot;
use App\Services\CFB\Elo\CfbEloReceipt;
use App\Services\CFB\Predictions\CfbCalculationReleaseRegistrar;
use App\Services\CFB\Predictions\CfbEloInputCapture;
use App\Services\CFB\Predictions\CfbInputSnapshotBuilder;
use App\Services\CFB\Signals\CfbFootballSignalArtifactStore;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\StandaloneEloTestCase;
use Tests\Support\ObservedCfbGameFixture;

uses(StandaloneEloTestCase::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
    Queue::fake();
    Storage::fake('local');
    $this->travelTo(CarbonImmutable::parse('2026-11-26T12:00:00Z'));
});

function owned139Game(Team $home, Team $away, string $day, bool $final): Game
{
    $game = Game::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
        'season' => 2026, 'season_type' => 'regular', 'week' => 1, 'game_date' => $day, 'game_time' => '18:00:00',
        'neutral_site' => false, 'status' => 'STATUS_SCHEDULED', 'home_score' => null, 'away_score' => null]);
    $game = ObservedCfbGameFixture::observe($game, $day.'T18:00:00Z');
    if ($final) {
        $game->update(['status' => 'STATUS_FINAL', 'home_score' => 0, 'away_score' => 3]);
    }

    return $game;
}

function owned139Fixture(): array
{
    [$a, $b, $c, $d] = Team::factory()->count(4)->create(['elo_rating' => 1500])->all();
    foreach ([$a, $b, $c, $d] as $team) {
        TeamSeasonAffiliation::create(['team_id' => $team->id, 'season' => 2026,
            'subdivision' => 'FBS', 'conference' => 'Test', 'source' => 'synthetic_owned_capture']);
        TeamMetric::create(['team_id' => $team->id, 'season' => 2026, 'wins' => 2, 'losses' => 1,
            'points_per_game' => 28, 'points_allowed_per_game' => 21, 'fpi' => 10, 'calculation_date' => '2026-11-25']);
    }
    $calculator = new CalculateElo;
    $calculator->execute(owned139Game($d, $c, '2026-08-25', true));
    $ancestor = owned139Game($b, $c, '2026-09-01', true);
    $calculator->execute($ancestor);
    $calculator->execute(owned139Game($a, $b, '2026-09-08', true));
    $forecast = owned139Game($a, $d, '2026-11-27', false);
    $forecast->update(['venue_name' => 'Synthetic field',
        'venue_city' => 'Test City', 'venue_state' => 'TX', 'conference_game' => true,
        'odds_data' => ['bookmakers' => [], 'fixture_only' => true]]);
    // This is an explicitly synthetic release; production release approval is unchanged.
    app(CfbCalculationReleaseRegistrar::class)->register(approve: true, actor: 'synthetic_owned_capture', effectiveAt: now()->subMinute()->toImmutable());

    return [$forecast, $ancestor, $a, $d];
}

it('refuses corrected opponent ancestry in both real prediction input consumers before persistence', function (string $consumer): void {
    [$game, $ancestor] = owned139Fixture();
    $ancestor->update(['home_score' => 21]);
    $before = DB::table('cfb_elo_ratings')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    $call = $consumer === 'canonical'
        ? fn () => app(GenerateCanonicalPrediction::class)->execute($game, false)
        : fn () => app(GeneratePrediction::class)->execute($game, false);
    expect($call)->toThrow(EloAdmissionRefused::class, 'cfb_incomplete_or_corrected_ancestor_source_requires_reviewed_rebuild');
    expect(CanonicalPrediction::count())->toBe(0)->and(EventInputSnapshot::count())->toBe(0)
        ->and(DB::table('cfb_predictions')->count())->toBe(0);
    expect(DB::table('cfb_elo_ratings')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all())->toBe($before);
    expect($ancestor->fresh()->home_score)->toBe(21);
})->with(['canonical', 'legacy']);

it('captures valid canonical and legacy inputs with an original owner and source cohort', function (string $consumer): void {
    [$game, , $home, $away] = owned139Fixture();
    $preserved = app(CfbEloInputCapture::class)->capture($game, fn ($current) => [
        'venue_name' => $current->venue_name,
        'venue_city' => $current->venue_city, 'venue_state' => $current->venue_state,
        'conference_game' => (bool) $current->conference_game, 'odds_data' => $current->odds_data,
    ]);
    expect($preserved)->toBe(['venue_name' => 'Synthetic field',
        'venue_city' => 'Test City', 'venue_state' => 'TX', 'conference_game' => true,
        'odds_data' => ['bookmakers' => [], 'fixture_only' => true]]);
    if ($consumer === 'canonical') {
        $artifactLevels = [];

        $realStore = new CfbFootballSignalArtifactStore;
        test()->mock(CfbFootballSignalArtifactStore::class)->shouldReceive('load')->atLeast()->once()
            ->andReturnUsing(function ($configuration) use (&$artifactLevels, $realStore) {
                $artifactLevels[] = DB::connection()->transactionLevel();

                return $realStore->load($configuration);
            });
        $prediction = app(GenerateCanonicalPrediction::class)->execute($game, false);
        $snapshot = $prediction->calculationRun->inputSnapshot;
        expect(data_get($snapshot->metadata, 'cfb_elo_input_capture.policy'))->toBe('cfb-owned-ancestor-input-cohort-v1');
        expect((float) data_get($snapshot->inputs, 'home.elo'))->toBe((float) $home->fresh()->elo_rating)
            ->and((float) data_get($snapshot->inputs, 'away.elo'))->toBe((float) $away->fresh()->elo_rating);
        expect($artifactLevels)->not->toBeEmpty();
        expect(array_unique($artifactLevels))->toBe([0]);
    } else {
        $data = app(GeneratePrediction::class)->preview($game);
        expect(data_get($data, '_snapshot.model_metadata.cfb_elo_input_capture.policy'))->toBe('cfb-owned-ancestor-input-cohort-v1');
        expect($data['home_elo'])->toBe((int) $home->fresh()->elo_rating)
            ->and($data['away_elo'])->toBe((int) $away->fresh()->elo_rating);
        expect(DB::table('cfb_predictions')->count())->toBe(0);
    }
})->with(['canonical', 'legacy']);

it('permits explicitly owned nested preview without reacquiring the nonreentrant gate and expires that owner', function (): void {
    [$game] = owned139Fixture();
    $owner = null;
    $data = app(CfbEloInputCapture::class)->capture($game, function ($current, object $token) use (&$owner) {
        $owner = $token;
        expect(fn () => app(GeneratePrediction::class)->preview($current))
            ->toThrow(EloAdmissionRefused::class, 'cfb_input_requires_original_owner_pdo_and_cohort');

        return app(GeneratePrediction::class)->previewCaptured($current, $token);
    });
    expect($data)->toBeArray();
    expect(fn () => app(CfbEloInputCapture::class)->capture($game, fn () => null, $owner))
        ->toThrow(EloAdmissionRefused::class, 'cfb_input_requires_fresh_owned_capture');
});

it('refuses a foreign Game-first input transaction before any new cache or source lock', function (): void {
    [$game] = owned139Fixture();
    DB::beginTransaction();
    try {
        Game::whereKey($game->id)->lockForUpdate()->firstOrFail();
        expect(fn () => app(GeneratePrediction::class)->preview($game))
            ->toThrow(EloAdmissionRefused::class, 'cfb_input_requires_fresh_owned_capture');
    } finally {
        DB::rollBack();
    }
});

it('binds the canonical candidate to its exact Elo provenance policy before capturing frozen inputs', function (): void {
    [$game] = owned139Fixture();
    $model = CalculationRelease::where('sport', 'cfb')->firstOrFail();
    $release = CalculationReleaseData::fromModel($model);
    expect($release->semanticVersion)->toBe('1.11.1');
    $policy = data_get($release->configuration, 'inputs.elo_integrity');
    expect($policy)->toHaveCount(3);
    expect($policy['model_version'])->toBe(CalculateElo::MODEL_VERSION)
        ->and($policy['fingerprint_policy'])->toBe(CalculateElo::FINGERPRINT_POLICY)
        ->and($policy['record_time_policy'])->toBe(CfbEloReceipt::POLICY);
    $event = $game->sportEvent;
    $snapshot = app(CfbInputSnapshotBuilder::class)->build($event, $release);
    expect(data_get($snapshot->metadata, 'cfb_elo_input_capture.policy'))->toBe('cfb-owned-ancestor-input-cohort-v1');
    $reorderedConfiguration = $release->configuration;
    $reorderedConfiguration['inputs']['elo_integrity'] = array_reverse($reorderedConfiguration['inputs']['elo_integrity'], true);
    $reordered = new CalculationReleaseData(...[
        ...(array) $release, 'configuration' => $reorderedConfiguration,
    ]);
    expect(app(CfbInputSnapshotBuilder::class)->build($event, $reordered)->inputs)->toBe($snapshot->inputs);
    foreach ([null, ['model_version' => CalculateElo::MODEL_VERSION, 'fingerprint_policy' => 'unqualified-old-policy'],
        ['model_version' => CalculateElo::MODEL_VERSION, 'fingerprint_policy' => CalculateElo::FINGERPRINT_POLICY],
        ['model_version' => CalculateElo::MODEL_VERSION, 'fingerprint_policy' => CalculateElo::FINGERPRINT_POLICY, 'record_time_policy' => 'old-wall-time']] as $policy) {
        $configuration = $release->configuration;
        $configuration['inputs']['elo_integrity'] = $policy;
        $wrong = new CalculationReleaseData(...[
            ...(array) $release, 'configuration' => $configuration,
        ]);
        expect(fn () => app(CfbInputSnapshotBuilder::class)->build($event, $wrong))
            ->toThrow(EloAdmissionRefused::class, 'cfb_release_elo_policy_requires_review');
    }
});

it('registers the new CFB provenance candidate as draft unless approval is explicit', function (): void {
    $registrar = app(CfbCalculationReleaseRegistrar::class);
    $draft = $registrar->register();
    expect($draft->semantic_version)->toBe('1.11.1')->and($draft->status)->toBe('draft');
    $this->artisan('cfb:register-calculation-release --release-version=1.11.0 --approve')->assertExitCode(2);
    expect(CalculationRelease::where('sport', 'cfb')->where('semantic_version', '1.11.0')->exists())->toBeFalse();
    $beforeRefusal = CalculationRelease::orderBy('id')->get()->map->getAttributes()->all();
    expect(fn () => $registrar->register('1.11.0', approve: true))
        ->toThrow(PredictionLifecycleException::class, 'Explicit prospective CFB registration requires its stable lower-case public identity');
    expect(CalculationRelease::orderBy('id')->get()->map->getAttributes()->all())->toBe($beforeRefusal);
    $this->artisan('cfb:register-calculation-release')->assertSuccessful();
    expect($draft->fresh()->status)->toBe('draft');
    $this->artisan('cfb:register-calculation-release --draft --approve')->assertExitCode(2);
    expect($draft->fresh()->status)->toBe('draft');
    $this->artisan('cfb:register-calculation-release --approve --actor=synthetic-review')->assertSuccessful();
    expect($draft->fresh()->status)->toBe('approved');
});

it('still rejects corrected ancestry when the release disables point in time Elo', function (): void {
    [$game, $ancestor] = owned139Fixture();
    $model = CalculationRelease::where('sport', 'cfb')->firstOrFail();
    $release = CalculationReleaseData::fromModel($model);
    $configuration = $release->configuration;
    $configuration['inputs']['point_in_time_elo'] = false;
    unset($configuration['inputs']['elo_integrity']);
    $disabled = new CalculationReleaseData(...[
        ...(array) $release, 'configuration' => $configuration,
    ]);
    $ancestor->update(['home_score' => 21]);
    expect(fn () => app(CfbInputSnapshotBuilder::class)->build($game->sportEvent, $disabled))
        ->toThrow(EloAdmissionRefused::class, 'cfb_incomplete_or_corrected_ancestor_source_requires_reviewed_rebuild');
});

it('refuses oversized current odds before persisting any prediction input', function (): void {
    [$game] = owned139Fixture();
    $game->update(['odds_data' => ['bookmakers' => [], 'padding' => str_repeat('x', 1048577)]]);
    $before = DB::table('cfb_elo_ratings')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    expect(fn () => app(GenerateCanonicalPrediction::class)->execute($game->fresh(), false))
        ->toThrow(EloAdmissionRefused::class, 'cfb_input_odds_budget');
    expect(EventInputSnapshot::count())->toBe(0)->and(CanonicalPrediction::count())->toBe(0);
    expect(DB::table('cfb_elo_ratings')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all())->toBe($before);
});
