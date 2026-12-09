<?php

use App\Actions\NFL\GenerateCanonicalPrediction;
use App\Actions\NFL\GeneratePredictionFromHistoricalElo;
use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\BetDecision;
use App\Models\BetSettlement;
use App\Models\CalculationRelease;
use App\Models\CalculationRun;
use App\Models\CanonicalPrediction;
use App\Models\EventInputSnapshot;
use App\Models\GameOddsSnapshot;
use App\Models\MarketQuote;
use App\Models\ModelArtifact;
use App\Models\ModelRun;
use App\Models\NFL\Game;
use App\Models\NFL\Prediction;
use App\Models\NFL\ResearchRevision;
use App\Models\NFL\Team;
use App\Models\NFL\TeamMetric;
use App\Models\PredictionEvaluation;
use App\Models\PredictionFeatureSnapshot;
use App\Models\ShadowModelOutput;
use App\Models\SportEvent;
use App\Models\SportsGameContextReport;
use App\Services\Api\V2\CanonicalPredictionPresentationService;
use App\Services\Api\V2\CanonicalSportPredictionQuery;
use App\Services\Infrastructure\OwnedMlRuntimeRelease;
use App\Services\ML\LiveShadowEvidenceEvaluator;
use App\Services\ML\ModelArtifactRegistry;
use App\Services\ML\RemoteTrainingPreparation;
use App\Services\ML\TrustedSnapshotDataset;
use App\Services\NFL\NflEvidenceForecastSource;
use App\Services\NFL\NflPredictionBoardContext;
use App\Services\NFL\NflPredictionDispositionRecorder;
use App\Services\NFL\NflPredictionProfileConfigurator;
use App\Services\NFL\NflPregamePipelineRunner;
use App\Services\NFL\NflReleasedBetDecisionRecorder;
use App\Services\NFL\NflTabularInputCapture;
use App\Services\NFL\NflTabularModelBundle;
use App\Services\NFL\NflTabularModelInferenceService;
use App\Services\NFL\Predictions\NflCalculationReleaseRegistrar;
use App\Services\NFL\Predictions\NflCanonicalCutoverReadinessService;
use App\Services\NFL\Predictions\NflCanonicalDecisionRecorder;
use App\Services\NFL\Predictions\NflPregameMarketSnapshot;
use App\Services\NFL\Predictions\NflPrivateShadowCollector;
use App\Services\NFL\Predictions\NflRecommendationInputBuilder;
use App\Services\NFL\Predictions\NflShadowBaselineSource;
use App\Services\NFL\Predictions\NflShadowCapacity;
use App\Services\NFL\Research\ResearchPipeline;
use App\Services\OddsApi\GameOddsSnapshotRecorder;
use App\Services\Predictions\CalculationReleaseManager;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Predictions\CanonicalSportCutoverReadinessService;
use App\Services\Predictions\CanonicalTeamGameEvaluator;
use App\Services\Predictions\ModelRunRecorder;
use App\Services\Predictions\PredictionFeatureSnapshotRecorder;
use App\Services\Predictions\PredictionPersistenceChecks;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

function nflCanonicalMarketFixture(string $seasonType = '2'): array
{
    $startsAt = now()->addHours(8);
    $event = SportEvent::factory()->create([
        'sport' => 'nfl',
        'season' => 2026,
        'season_type' => $seasonType,
        'week' => 2,
        'starts_at' => $startsAt,
        'status' => 'STATUS_SCHEDULED',
    ]);
    $home = Team::factory()->create([
        'location' => 'Chicago',
        'name' => 'Bears',
        'elo_rating' => 1620,
    ]);
    $away = Team::factory()->create([
        'location' => 'Detroit',
        'name' => 'Lions',
        'elo_rating' => 1440,
    ]);

    foreach ([[$home, 32, 18, 14, 2], [$away, 19, 29, -10, -1]] as [$team, $scored, $allowed, $rating, $turnovers]) {
        TeamMetric::query()->create([
            'team_id' => $team->getKey(),
            'season' => 2026,
            'season_type' => $seasonType === '3' ? '2' : $seasonType,
            'wins' => 9,
            'losses' => 3,
            'offensive_rating' => 110,
            'defensive_rating' => 95,
            'net_rating' => $rating,
            'points_per_game' => $scored,
            'points_allowed_per_game' => $allowed,
            'turnover_differential' => $turnovers,
            'recent_form_rating' => $rating / 2,
            'injury_adjusted_team_rating' => $team->elo_rating,
            'injury_total_adjustment' => 0,
            'rest_travel_fatigue' => 0,
            'predictive_rating' => $rating,
            'offensive_true_epa_per_play' => $team->is($home) ? 0.12 : 0.04,
            'defensive_true_epa_per_play' => $team->is($home) ? -0.02 : 0.01,
            'net_true_epa_per_play' => $team->is($home) ? 0.14 : 0.03,
            'calculation_date' => now()->toDateString(),
        ]);
    }

    $game = Game::factory()->create([
        'sport_event_id' => $event->getKey(),
        'home_team_id' => $home->getKey(),
        'away_team_id' => $away->getKey(),
        'season' => 2026,
        'season_type' => $seasonType,
        'week' => 2,
        'status' => 'STATUS_SCHEDULED',
        'game_date' => $startsAt,
        'game_time' => $startsAt->format('H:i:s'),
        'home_score' => null,
        'away_score' => null,
    ]);

    return compact('event', 'game', 'home', 'away');
}

function freezeNflRecommendationEvidence(array $fixture, bool $applied = true, ?array $metadata = null, array $outputs = []): void
{
    $records = app()->bound('nfl-test-recommendation-evidence') ? app('nfl-test-recommendation-evidence') : [];
    $records[$fixture['game']->id] = [
        'version' => NflRecommendationInputBuilder::VERSION,
        'authority' => 'nfl_deterministic_analysis_and_pro_signal_consensus',
        'forecast_role' => 'recommendation_evidence_only', 'model_version' => 'fixture-recommendation-v1',
        'outputs' => [...['predicted_spread' => 6.5, 'predicted_total' => 45.0, 'win_probability' => 0.65], ...$outputs],
        'configuration' => ['minimum_spread_edge' => 2.0, 'moneyline_play_enabled' => false],
        'configuration_hash' => app(CanonicalPayloadHasher::class)->hash(['minimum_spread_edge' => 2.0, 'moneyline_play_enabled' => false]),
        'model_metadata' => $metadata ?? [
            'true_epa' => ['enabled' => true, 'applied' => $applied, 'reason' => $applied ? 'applied' : 'missing_net_true_epa'],
            'analysis_layer' => ['applied' => true, 'bet_classification' => 'no_bet_no_edge',
                'eligibility' => ['status' => $applied ? 'candidate' : 'hold', 'eligible' => $applied,
                    'data_reasons' => $applied ? [] : ['missing_true_epa']]],
        ],
    ];
    app()->instance('nfl-test-recommendation-evidence', $records);
    $builder = Mockery::mock(NflRecommendationInputBuilder::class);
    $builder->shouldReceive('capture')->andReturnUsing(fn (Game $game): array => [
        ...app('nfl-test-recommendation-evidence')[$game->id], 'captured_at' => now()->toIso8601String(),
    ]);
    app()->instance(NflRecommendationInputBuilder::class, $builder);
}

function recordNflLegacyEpaDisposition(array $fixture, bool $applied = true): Prediction
{
    $prediction = Prediction::factory()->create([
        'game_id' => $fixture['game']->getKey(),
        'model_metadata' => [
            'true_epa' => [
                'enabled' => true,
                'applied' => $applied,
                'reason' => $applied ? 'applied' : 'missing_net_true_epa',
            ],
            'analysis_layer' => [
                'applied' => true,
                'eligibility' => $applied
                    ? ['status' => 'candidate', 'eligible' => true, 'data_reasons' => []]
                    : ['status' => 'hold', 'eligible' => false, 'data_reasons' => ['missing_true_epa']],
            ],
        ],
    ]);
    recordNflPredictionFeatureSnapshot($fixture, $prediction);
    app(NflPredictionDispositionRecorder::class)->record($prediction);

    return $prediction;
}

function recordNflMarketSnapshot(
    array $fixture,
    float $homeLine = -3.0,
    float $total = 44.5,
    ?string $providerObservedAt = null,
): void {
    $oddsData = [
        'home_team' => 'Chicago Bears',
        'away_team' => 'Detroit Lions',
        'bookmakers' => [[
            'key' => 'testbook',
            'title' => 'Test Book',
            ...($providerObservedAt === null ? [] : ['last_update' => $providerObservedAt]),
            'markets' => [
                [
                    'key' => 'h2h',
                    'outcomes' => [
                        ['name' => 'Chicago Bears', 'price' => -150],
                        ['name' => 'Detroit Lions', 'price' => 130],
                    ],
                ],
                [
                    'key' => 'spreads',
                    'outcomes' => [
                        ['name' => 'Chicago Bears', 'point' => $homeLine, 'price' => -110],
                        ['name' => 'Detroit Lions', 'point' => -$homeLine, 'price' => -110],
                    ],
                ],
                [
                    'key' => 'totals',
                    'outcomes' => [
                        ['name' => 'Over', 'point' => $total, 'price' => -110],
                        ['name' => 'Under', 'point' => $total, 'price' => -110],
                    ],
                ],
            ],
        ]],
    ];

    $fixture['game']->update([
        'odds_data' => $oddsData,
        'odds_updated_at' => now()->subMinute(),
    ]);
    app(GameOddsSnapshotRecorder::class)->record(
        'nfl',
        $fixture['game'],
        ['id' => 'nfl-test-market', 'commence_time' => $fixture['event']->starts_at->toIso8601String()],
        $oddsData,
        Carbon::parse(now()->subMinute()),
        'test',
    );
}

function recordNflPredictionFeatureSnapshot(
    array $fixture,
    Prediction $prediction,
): PredictionFeatureSnapshot {
    return app(PredictionFeatureSnapshotRecorder::class)->record(
        $prediction,
        $fixture['game'],
        'nfl',
        [
            'predicted_spread' => $prediction->predicted_spread,
            'predicted_total' => $prediction->predicted_total,
            'win_probability' => $prediction->win_probability,
            'confidence_score' => $prediction->confidence_score,
            'model_version' => $prediction->model_version,
            'feature_version' => $prediction->feature_version,
            'blend_version' => $prediction->blend_version,
            'model_metadata' => $prediction->model_metadata,
        ],
        [
            'run_type' => 'pregame_prediction',
            'pregame_safe' => true,
            'availability_status' => 'observed_pregame',
            'generated_at' => now()->subSecond(),
            'features_available_at' => now()->subSecond(),
        ],
    );
}

it('freezes an NFL pregame quote in the canonical input and grades against it after live odds mutate', function () {
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinutes(2)->toImmutable());

    $prediction = app(GenerateCanonicalPrediction::class)->execute($fixture['game']->fresh());
    $snapshot = $prediction->calculationRun->inputSnapshot;

    expect(data_get($snapshot->inputs, 'pregame_market.available'))->toBeTrue()
        ->and(data_get($snapshot->inputs, 'pregame_market.source'))->toBe('market_quotes')
        ->and((float) data_get($snapshot->inputs, 'pregame_market.consensus.spread.line'))->toBe(-3.0)
        ->and((float) data_get($snapshot->inputs, 'pregame_market.consensus.total.line'))->toBe(44.5);

    $fixture['game']->update([
        'odds_data' => [
            'home_team' => 'Chicago Bears',
            'away_team' => 'Detroit Lions',
            'bookmakers' => [[
                'key' => 'livebook',
                'markets' => [[
                    'key' => 'spreads',
                    'outcomes' => [
                        ['name' => 'Chicago Bears', 'point' => -20, 'price' => -110],
                        ['name' => 'Detroit Lions', 'point' => 20, 'price' => -110],
                    ],
                ], [
                    'key' => 'totals',
                    'outcomes' => [
                        ['name' => 'Over', 'point' => 90.5, 'price' => -110],
                        ['name' => 'Under', 'point' => 90.5, 'price' => -110],
                    ],
                ]],
            ]],
        ],
        'odds_updated_at' => now()->addHours(4),
    ]);

    $this->travel(1)->day();
    $fixture['game']->update([
        'status' => 'STATUS_FINAL',
        'home_score' => 30,
        'away_score' => 20,
        'game_clock' => '0:00',
    ]);
    $this->artisan('nfl:evaluate-canonical-predictions', [
        '--game' => $fixture['game']->getKey(),
    ])->assertSuccessful();

    $evaluation = PredictionEvaluation::query()->sole();

    expect($evaluation->scoring_version)->toBe('canonical-nfl-market-v2')
        ->and((float) data_get($evaluation->market_comparison, 'pregame_market.spread.market_home_line'))->toBe(-3.0)
        ->and(data_get($evaluation->market_comparison, 'pregame_market.spread.result'))->toBe('win')
        ->and((float) data_get($evaluation->market_comparison, 'pregame_market.total.market_line'))->toBe(44.5)
        ->and(data_get($evaluation->market_comparison, 'pregame_market.total.result'))->toBe('win')
        ->and(data_get($evaluation->market_comparison, 'pregame_market.captured_at'))->toBe(
            data_get($snapshot->inputs, 'pregame_market.captured_at'),
        );
});

it('evaluates NFL ties without inventing a binary winner and retains spread and total grades', function () {
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinutes(2)->toImmutable());
    app(GenerateCanonicalPrediction::class)->execute($fixture['game']->fresh());
    $this->travel(1)->day();
    $fixture['game']->update(['status' => 'STATUS_FINAL', 'home_score' => 24, 'away_score' => 24, 'game_clock' => '0:00']);

    $this->artisan('nfl:evaluate-canonical-predictions', ['--game' => $fixture['game']->id])->assertSuccessful();
    $evaluation = PredictionEvaluation::query()->sole();
    expect(data_get($evaluation->actuals, 'winner'))->toBe('tie')
        ->and(data_get($evaluation->errors, 'winner_correct'))->toBeNull()
        ->and(data_get($evaluation->errors, 'brier_score'))->toBeNull()
        ->and(data_get($evaluation->errors, 'log_loss'))->toBeNull()
        ->and(data_get($evaluation->errors, 'spread_absolute_error'))->not->toBeNull()
        ->and(data_get($evaluation->market_comparison, 'pregame_market.spread.result'))->toBe('loss')
        ->and(data_get($evaluation->market_comparison, 'pregame_market.total.result'))->toBe('win');
    $this->artisan('nfl:evaluate-canonical-predictions', ['--game' => $fixture['game']->id])->assertSuccessful();
    expect(PredictionEvaluation::query()->count())->toBe(1);
});

it('covers regular and postseason games while excluding preseason from the production lifecycle', function () {
    $regular = nflCanonicalMarketFixture('2');
    $postseason = nflCanonicalMarketFixture('3');
    $preseason = nflCanonicalMarketFixture('1');
    recordNflMarketSnapshot($regular);
    freezeNflRecommendationEvidence($regular);
    recordNflMarketSnapshot($postseason);
    freezeNflRecommendationEvidence($postseason);
    app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinute()->toImmutable());

    $this->artisan('nfl:generate-canonical-predictions', ['--season' => 2026])
        ->expectsOutputToContain('2 succeeded, 0 failed')
        ->assertSuccessful();

    $readiness = app(NflCanonicalCutoverReadinessService::class);
    $disabledReport = $readiness->report(2026);

    expect(CanonicalPrediction::query()->count())->toBe(2)
        ->and(CanonicalPrediction::query()->where('sport_event_id', $preseason['event']->getKey())->exists())->toBeFalse()
        ->and($disabledReport['eligible_event_count'])->toBe(2)
        ->and($disabledReport['slate_event_count'])->toBe(2)
        ->and($disabledReport['true_epa_applied_event_count'])->toBe(2)
        ->and($disabledReport['immutable_pregame_market_event_count'])->toBe(2)
        ->and($disabledReport['spread_quote_coverage_event_count'])->toBe(2)
        ->and($disabledReport['total_quote_coverage_event_count'])->toBe(2)
        ->and($disabledReport['data_ready_for_cutover'])->toBeTrue()
        ->and($disabledReport['ready_for_cutover'])->toBeFalse()
        ->and($disabledReport['canonical_pipeline_enabled'])->toBeFalse()
        ->and($disabledReport['readiness_blockers'])->toContain('canonical_pipeline_disabled')
        ->and($disabledReport['next_action'])->toContain('PREDICTION_LIFECYCLE_NFL_CANONICAL_PIPELINE=true')
        ->and($postseason['game']->fresh()->sport_event_id)->not->toBeNull();

    $playoffPrediction = CanonicalPrediction::query()->where('sport_event_id', $postseason['event']->id)->sole();
    expect(data_get($playoffPrediction->calculationRun->inputSnapshot->inputs, 'home.metrics.points_per_game'))->toBe(32);

    $this->artisan('nfl:report-canonical-cutover-readiness', [
        '--season' => 2026,
        '--json' => true,
        '--fail-on-not-ready' => true,
    ])
        ->expectsOutputToContain('canonical_pipeline_disabled')
        ->assertFailed();

    config()->set('prediction_lifecycle.canonical_pipeline.nfl', true);

    expect($readiness->report(2026)['ready_for_cutover'])->toBeTrue();
    $this->artisan('nfl:generate-canonical-predictions', [
        '--season' => 2026,
        '--days-forward' => 8,
        '--verify-readiness' => true,
    ])
        ->expectsOutputToContain('"ready_for_cutover": true')
        ->assertSuccessful();

    config()->set('nfl.predictions.true_epa.enabled', false);
    $epaDisabled = $readiness->report(2026);
    expect($epaDisabled['ready_for_cutover'])->toBeFalse()
        ->and($epaDisabled['configuration_blockers'])->toContain('true_epa_disabled')
        ->and($epaDisabled['next_action'])->toContain('NFL_TRUE_EPA_ENABLED=true');

    config()->set('nfl.predictions.true_epa.enabled', true);
    config()->set('nfl_research.enabled', false);
    $researchDisabled = $readiness->report(2026);
    expect($researchDisabled['ready_for_cutover'])->toBeFalse()
        ->and($researchDisabled['configuration_blockers'])->toContain('research_pipeline_disabled')
        ->and($researchDisabled['next_action'])->toContain('NFL_RESEARCH_PIPELINE_ENABLED=true');
});

it('verifies only the same bounded generation horizon while reporting historical gaps separately', function () {
    $this->travelTo(Carbon::parse('2026-10-24 12:00:00', 'America/Chicago'));
    config()->set('prediction_lifecycle.canonical_pipeline.nfl', true);
    config()->set('nfl.predictions.true_epa.enabled', true);
    config()->set('nfl.predictions.true_epa.backfill_before_generation', true);
    config()->set('nfl_research.enabled', true);
    $inside = nflCanonicalMarketFixture();
    $outside = nflCanonicalMarketFixture();
    $outsideStart = now()->addDays(9);
    $outside['event']->update(['starts_at' => $outsideStart]);
    $outside['game']->update([
        'game_date' => $outsideStart,
        'game_time' => $outsideStart->format('H:i:s'),
    ]);
    recordNflMarketSnapshot($inside);
    freezeNflRecommendationEvidence($inside);
    app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinute()->toImmutable());
    app(GenerateCanonicalPrediction::class)->execute($inside['game']->fresh());

    $report = app(NflCanonicalCutoverReadinessService::class)->report(2026, daysForward: 8);

    expect($report['ready_for_cutover'])->toBeTrue()
        ->and($report['eligible_event_count'])->toBe(1)
        ->and($report['slate_event_count'])->toBe(1)
        ->and($report['safe_published_event_count'])->toBe(1)
        ->and($report['historical_eligible_event_count'])->toBe(2)
        ->and($report['historical_missing_safe_prediction_count'])->toBe(1)
        ->and($report['out_of_horizon_eligible_event_count'])->toBe(1)
        ->and($report['horizon_days_forward'])->toBe(8)
        ->and(Carbon::parse($report['horizon_start_at'])->setTimezone(config('app.timezone'))->addDays(8)
            ->equalTo(Carbon::parse($report['horizon_end_at'])))->toBeTrue();

    $this->artisan('nfl:generate-canonical-predictions', [
        '--season' => 2026,
        '--days-forward' => 8,
        '--verify-readiness' => true,
    ])->assertSuccessful();
});

it('reports but blocks an explicit missing true EPA slate hold', function () {
    config()->set('prediction_lifecycle.canonical_pipeline.nfl', true);
    config()->set('nfl.predictions.true_epa.enabled', true);
    config()->set('nfl.predictions.true_epa.backfill_before_generation', true);
    config()->set('nfl_research.enabled', true);
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    freezeNflRecommendationEvidence($fixture, applied: false);
    app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinute()->toImmutable());
    app(GenerateCanonicalPrediction::class)->execute($fixture['game']->fresh());

    $report = app(NflCanonicalCutoverReadinessService::class)->report(2026);

    expect($report['ready_for_cutover'])->toBeFalse()
        ->and($report['true_epa_applied_event_count'])->toBe(0)
        ->and($report['true_epa_explicit_hold_event_count'])->toBe(1)
        ->and($report['true_epa_disposition_event_count'])->toBe(1)
        ->and($report['missing_true_epa_disposition_game_ids'])->toBe([])
        ->and($report['coverage_blockers'])->toContain('true_epa_holds_present')
        ->and($report['next_action'])->toContain('Backfill true EPA')
        ->and($report['true_epa_authority'])->toBe('canonical_frozen_recommendation_context')
        ->and($report['canonical_true_epa_role'])->toBe('not_applied_to_canonical_forecast');
});

it('blocks slate readiness when EPA has no applied or explicit hold disposition', function () {
    config()->set('prediction_lifecycle.canonical_pipeline.nfl', true);
    config()->set('nfl.predictions.true_epa.enabled', true);
    config()->set('nfl.predictions.true_epa.backfill_before_generation', true);
    config()->set('nfl_research.enabled', true);
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    freezeNflRecommendationEvidence($fixture, metadata: ['analysis_layer' => ['applied' => true]]);
    app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinute()->toImmutable());
    app(GenerateCanonicalPrediction::class)->execute($fixture['game']->fresh());

    $report = app(NflCanonicalCutoverReadinessService::class)->report(2026);

    expect($report['ready_for_cutover'])->toBeFalse()
        ->and($report['coverage_blockers'])->toContain('missing_true_epa_disposition')
        ->and($report['missing_true_epa_disposition_game_ids'])->toBe([$fixture['game']->getKey()]);
});

it('keeps a valid immutable market fresh relative to canonical capture time', function () {
    config()->set('prediction_lifecycle.canonical_pipeline.nfl', true);
    config()->set('nfl.predictions.true_epa.enabled', true);
    config()->set('nfl.predictions.true_epa.backfill_before_generation', true);
    config()->set('nfl_research.market_freshness_minutes', 30);
    config()->set('nfl_research.enabled', true);
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    freezeNflRecommendationEvidence($fixture);
    app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinutes(2)->toImmutable());
    app(GenerateCanonicalPrediction::class)->execute($fixture['game']->fresh());

    $this->travel(31)->minutes();
    $report = app(NflCanonicalCutoverReadinessService::class)->report(2026);

    expect($report['ready_for_cutover'])->toBeTrue()
        ->and($report['immutable_pregame_market_event_count'])->toBe(1)
        ->and($report['spread_quote_coverage_event_count'])->toBe(1)
        ->and($report['total_quote_coverage_event_count'])->toBe(1);
});

it('prefers provider market observation time over a fresh ingestion timestamp', function () {
    config()->set('nfl_research.market_freshness_minutes', 30);
    $fixture = nflCanonicalMarketFixture();
    $providerObservedAt = now()->subHours(2)->toIso8601String();
    recordNflMarketSnapshot(
        $fixture,
        providerObservedAt: $providerObservedAt,
    );
    app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinutes(2)->toImmutable());

    expect(data_get(MarketQuote::query()->firstOrFail()->metadata, 'provider_observed_at'))
        ->toBe($providerObservedAt)
        ->and(fn () => app(GenerateCanonicalPrediction::class)->execute($fixture['game']->fresh()))
        ->toThrow(PredictionLifecycleException::class, 'fresh two-sided spread and total quotes');
});

it('selects the median among complete same-book quote pairs instead of an unpaired bookmaker', function () {
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    foreach (['spreads' => ['home', -2.0], 'totals' => ['over', 45.5]] as $market => [$side, $line]) {
        $unpaired = MarketQuote::query()->where('game_id', $fixture['game']->id)
            ->where('market_key', $market)->where('side', $side)->firstOrFail()->replicate();
        $unpaired->forceFill(['bookmaker_key' => 'one-sided', 'bookmaker_title' => 'One Sided Book',
            'line' => $line, 'quote_hash' => hash('sha256', $market.'one-sided')])->save();
    }

    $market = app(NflPregameMarketSnapshot::class)->capture($fixture['game'], now()->toImmutable(), $fixture['event']->starts_at->toImmutable());
    expect($market['available'])->toBeTrue()
        ->and($market['consensus']['spread']['bookmaker_key'])->toBe('testbook')
        ->and($market['consensus']['total']['bookmaker_key'])->toBe('testbook')
        ->and($market['consensus']['spread']['opposite_quote']['bookmaker_key'])->toBe('testbook')
        ->and($market['consensus']['total']['opposite_quote']['bookmaker_key'])->toBe('testbook');
});

it('fails canonical generation and released decisions for stale or one-sided market coverage', function () {
    config()->set('nfl_research.market_freshness_minutes', 30);
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    MarketQuote::query()
        ->where('game_id', $fixture['game']->getKey())
        ->where('market_key', 'spreads')
        ->where('side', 'away')
        ->delete();
    app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinutes(2)->toImmutable());

    expect(fn () => app(GenerateCanonicalPrediction::class)->execute($fixture['game']->fresh()))
        ->toThrow(PredictionLifecycleException::class, 'fresh two-sided spread and total quotes');

    $legacy = Prediction::factory()->create([
        'game_id' => $fixture['game']->getKey(),
        'predicted_spread' => 8.0,
        'predicted_total' => 45.0,
        'win_probability' => 0.72,
        'confidence_score' => 72,
        'model_metadata' => [
            'analysis_layer' => [
                'applied' => true,
                'bet_classification' => 'bet',
                'eligibility' => ['eligible' => true],
                'calculated_edge' => ['market_spread' => 3.0, 'spread_points' => 5.0],
                'pro_signal_layer' => [
                    'tier' => 'official_candidate',
                    'recommended_markets' => [[
                        'market' => 'spread',
                        'score' => 82,
                        'tier' => 'official_candidate',
                    ]],
                ],
            ],
        ],
    ])->load('game.homeTeam', 'game.awayTeam', 'game.sportEvent');
    recordNflPredictionFeatureSnapshot($fixture, $legacy);

    $held = app(NflReleasedBetDecisionRecorder::class)->record($legacy)->sole();
    expect($held->status)->toBe('held_candidate')
        ->and($held->is_bet)->toBeFalse()
        ->and(data_get($held->explanation, 'hold_reason'))->toBe('exact_fresh_paired_quote_missing');

    recordNflMarketSnapshot($fixture, total: 45.0);
    $this->travel(31)->minutes();
    expect(app(NflReleasedBetDecisionRecorder::class)->record($legacy->fresh())->sole()->is($held))->toBeTrue();
});

it('preserves old odds observations and records fresh unchanged NFL markets after the refresh interval', function () {
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    $first = GameOddsSnapshot::query()->sole();
    $originalCapturedAt = $first->captured_at->toIso8601String();
    $this->travel(61)->minutes();
    recordNflMarketSnapshot($fixture);

    expect(GameOddsSnapshot::query()->count())->toBe(2)
        ->and($first->fresh()->captured_at->toIso8601String())->toBe($originalCapturedAt);
    app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinute()->toImmutable());
    $prediction = app(GenerateCanonicalPrediction::class)->execute($fixture['game']->fresh());
    expect(data_get($prediction->calculationRun->inputSnapshot->inputs, 'pregame_market.game_odds_snapshot_id'))
        ->not->toBe($first->id);
});

it('records immutable no-bet forecasts and settles their W-L without counting wager profit', function () {
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    $prediction = Prediction::factory()->create([
        'game_id' => $fixture['game']->id, 'predicted_spread' => 8, 'predicted_total' => 48,
        'win_probability' => 0.7,
        'model_metadata' => ['analysis_layer' => [
            'applied' => true, 'bet_classification' => 'pass',
            'eligibility' => ['eligible' => false, 'model_reasons' => ['edge_not_sufficient']],
        ]],
    ]);
    $snapshot = recordNflPredictionFeatureSnapshot($fixture, $prediction);
    $recorder = app(NflPredictionDispositionRecorder::class);
    $decisions = $recorder->record($prediction);
    $recorder->record($prediction);
    expect($decisions)->toHaveCount(3)
        ->and(BetDecision::query()->count())->toBe(3)
        ->and($decisions->pluck('status')->unique()->all())->toBe(['model_no_bet'])
        ->and($decisions->pluck('prediction_feature_snapshot_id')->unique()->all())->toBe([$snapshot->id])
        ->and($decisions->where('is_bet', true))->toHaveCount(0);
    $fixture['game']->update(['status' => 'STATUS_FINAL', 'home_score' => 27, 'away_score' => 20]);
    $this->artisan('sports:settle-bet-decisions', ['--sport' => 'nfl'])->assertSuccessful();
    expect(BetSettlement::query()->count())->toBe(3)
        ->and((float) BetSettlement::query()->sum('profit_units'))->toBe(0.0);
});

it('records data holds without fabricating market selections or settlements', function () {
    $fixture = nflCanonicalMarketFixture();
    $prediction = recordNflLegacyEpaDisposition($fixture, false);
    recordNflPredictionFeatureSnapshot($fixture, $prediction);
    $decisions = app(NflPredictionDispositionRecorder::class)->record($prediction);
    expect($decisions)->toHaveCount(3)
        ->and($decisions->pluck('status')->unique()->all())->toBe(['model_hold'])
        ->and($decisions->first()->eligibility_reasons)->toContain('missing_true_epa', 'fresh_paired_market_or_forecast_missing')
        ->and($decisions->where('is_bet', true))->toHaveCount(0);
    $fixture['game']->update(['status' => 'STATUS_FINAL', 'home_score' => 27, 'away_score' => 20]);
    $this->artisan('sports:settle-bet-decisions', ['--sport' => 'nfl'])->assertSuccessful();
    expect(BetSettlement::query()->count())->toBe(0);
});

it('excludes official candidate markets from additional no-bet dispositions', function () {
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    $prediction = recordNflLegacyEpaDisposition($fixture);
    recordNflPredictionFeatureSnapshot($fixture, $prediction);
    $decisions = app(NflPredictionDispositionRecorder::class)->record($prediction, ['spreads']);
    expect($decisions->pluck('market_key')->all())->toBe(['h2h', 'totals']);
});

it('blocks readiness when any current forecast market is missing its immutable disposition', function () {
    config()->set('prediction_lifecycle.canonical_pipeline.nfl', true);
    config()->set('nfl.predictions.true_epa.enabled', true);
    config()->set('nfl.predictions.true_epa.backfill_before_generation', true);
    config()->set('nfl_research.enabled', true);
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    freezeNflRecommendationEvidence($fixture);
    app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinute()->toImmutable());
    app(GenerateCanonicalPrediction::class)->execute($fixture['game']);
    $readiness = app(NflCanonicalCutoverReadinessService::class);
    expect($readiness->report(2026)['ready_for_cutover'])->toBeTrue();

    BetDecision::query()->where('game_id', $fixture['game']->id)->where('market_key', 'totals')->delete();
    $report = $readiness->report(2026);
    expect($report['ready_for_cutover'])->toBeFalse()
        ->and($report['coverage_blockers'])->toContain('missing_market_dispositions')
        ->and($report['recorded_disposition_event_count'])->toBe(0)
        ->and($report['missing_disposition_game_ids'])->toBe([$fixture['game']->id]);
});

it('fails readiness when formerly safe forecasts have stopped refreshing', function () {
    $this->travelTo(Carbon::parse('2026-10-24 12:00:00', 'America/Chicago'));
    config()->set('prediction_lifecycle.canonical_pipeline.nfl', true);
    config()->set('nfl.predictions.true_epa.enabled', true);
    config()->set('nfl.predictions.true_epa.backfill_before_generation', true);
    config()->set('nfl_research.enabled', true);
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    freezeNflRecommendationEvidence($fixture);
    app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinute()->toImmutable());
    app(GenerateCanonicalPrediction::class)->execute($fixture['game']);
    $readiness = app(NflCanonicalCutoverReadinessService::class);

    expect($readiness->report(2026)['ready_for_cutover'])->toBeTrue();
    $this->travel(361)->minutes();
    $report = $readiness->report(2026);
    expect($report['ready_for_cutover'])->toBeFalse()
        ->and($report['stale_prediction_game_ids'])->toBe([$fixture['game']->id])
        ->and($report['readiness_blockers'])->toContain('stale_pregame_predictions');
});

it('filters published revisions by season type without a season or week filter', function () {
    $regular = nflCanonicalMarketFixture('2');
    $postseason = nflCanonicalMarketFixture('3');
    recordNflMarketSnapshot($regular);
    recordNflMarketSnapshot($postseason);
    app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinute()->toImmutable());
    app(GenerateCanonicalPrediction::class)->execute($regular['game']);
    app(GenerateCanonicalPrediction::class)->execute($postseason['game']);

    $report = app(CanonicalSportCutoverReadinessService::class)->report(
        'nfl',
        seasonTypes: ['2'],
    );

    expect($report['ready_for_cutover'])->toBeTrue()
        ->and($report['eligible_event_count'])->toBe(1)
        ->and($report['published_revision_count'])->toBe(1)
        ->and($report['unsafe_published_revision_count'])->toBe(0);
});

it('atomically replaces the active NFL release before v3 generation', function () {
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    $old = app(NflCalculationReleaseRegistrar::class)->register(
        semanticVersion: '1.0.0',
        effectiveAt: now()->subMinutes(2)->toImmutable(),
    );
    $effectiveAt = now()->subMinute()->toImmutable();

    $this->artisan('nfl:register-calculation-release', [
        '--replace-active' => true,
        '--release-version' => '1.2.0',
        '--effective-at' => $effectiveAt->toIso8601String(),
        '--actor' => 'test-suite',
        '--reason' => 'Test atomic NFL release replacement.',
    ])
        ->expectsOutput('NFL calculation release 1.2.0 is approved.')
        ->assertSuccessful();
    $this->artisan('nfl:register-calculation-release', [
        '--replace-active' => true,
        '--release-version' => '1.2.0',
        '--effective-at' => $effectiveAt->toIso8601String(),
        '--actor' => 'test-suite',
        '--reason' => 'Test idempotent NFL release replacement.',
    ])->assertSuccessful();

    $replacement = CalculationRelease::query()
        ->where('sport', 'nfl')
        ->where('semantic_version', '1.2.0')
        ->sole();
    $prediction = app(GenerateCanonicalPrediction::class)->execute($fixture['game']->fresh());
    $report = app(NflCanonicalCutoverReadinessService::class)->report(2026);

    expect($old->fresh()->status)->toBe('retired')
        ->and($old->fresh()->retired_at?->toDateTimeString())->toBe($effectiveAt->toDateTimeString())
        ->and($replacement->status)->toBe('approved')
        ->and($replacement->input_schema_version)->toBe('nfl-pregame-v3')
        ->and(CalculationRelease::query()->where('sport', 'nfl')->where('status', 'approved')->count())->toBe(1)
        ->and($prediction->model_version)->toBe('1.2.0')
        ->and($prediction->feature_version)->toBe('nfl-pregame-v3')
        ->and($report['cutover_release_version'])->toBe('1.2.0')
        ->and(Carbon::parse($report['cutover_started_at'])->toDateTimeString())->toBe($effectiveAt->toDateTimeString());
});

it('refuses NFL canonical cutover when effective configuration has no row coverage', function () {
    config()->set('prediction_lifecycle.canonical_pipeline.nfl', true);
    config()->set('nfl.predictions.true_epa.enabled', true);
    config()->set('nfl.predictions.true_epa.backfill_before_generation', true);
    config()->set('nfl_research.enabled', true);
    app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinute()->toImmutable());

    $report = app(NflCanonicalCutoverReadinessService::class)->report(2026);

    expect($report['ready_for_cutover'])->toBeFalse()
        ->and($report['coverage_blockers'])->toContain(
            'no_eligible_regular_season_events',
            'zero_safe_canonical_predictions',
        )
        ->and($report['next_action'])->toContain('regular-season NFL event identity');
});

it('records and settles only a released NFL bet with an exact immutable pregame quote', function () {
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    $prediction = Prediction::factory()->create([
        'game_id' => $fixture['game']->getKey(),
        'predicted_spread' => 8.0,
        'predicted_total' => 45.0,
        'win_probability' => 0.72,
        'confidence_score' => 72,
        'model_metadata' => [
            'analysis_layer' => [
                'applied' => true,
                'bet_classification' => 'bet',
                'eligibility' => ['eligible' => true],
                'calculated_edge' => [
                    'market_spread' => 3.0,
                    'spread_points' => 5.0,
                    'market_total' => 44.5,
                    'total_points' => 0.5,
                ],
                'reason_codes' => ['spread_market_edge'],
                'risk_flags' => [],
                'pro_signal_layer' => [
                    'tier' => 'official_candidate',
                    'recommended_markets' => [[
                        'market' => 'spread',
                        'score' => 82,
                        'tier' => 'official_candidate',
                    ]],
                    'market_context' => ['spread_price' => -110],
                ],
            ],
        ],
    ])->load('game.homeTeam', 'game.awayTeam', 'game.sportEvent');
    $featureSnapshot = recordNflPredictionFeatureSnapshot($fixture, $prediction);
    $decisions = app(NflReleasedBetDecisionRecorder::class)->record($prediction);
    app(NflReleasedBetDecisionRecorder::class)->record($prediction);
    $decision = $decisions->sole();

    $flippedMetadata = $prediction->model_metadata;
    data_set($flippedMetadata, 'analysis_layer.calculated_edge.spread_points', -5.0);
    $prediction->update(['model_metadata' => $flippedMetadata]);
    $flippedDecision = app(NflReleasedBetDecisionRecorder::class)
        ->record($prediction->fresh())
        ->sole();

    expect($decision)->not->toBeNull()
        ->and($decision->confidence)->toBeNull()
        ->and(BetDecision::query()->count())->toBe(1)
        ->and($flippedDecision->is($decision))->toBeTrue()
        ->and($decision->is_bet)->toBeTrue()
        ->and($decision->is_public)->toBeFalse()
        ->and($decision->is_tracking_only)->toBeTrue()
        ->and($decision->pregame_safe)->toBeTrue()
        ->and($decision->prediction_feature_snapshot_id)->toBe($featureSnapshot->getKey())
        ->and($decision->model_run_id)->toBe($featureSnapshot->model_run_id)
        ->and((float) $decision->line)->toBe(-3.0)
        ->and(data_get($decision->market_snapshot, 'immutable_entry_quote'))->toBeTrue();

    $this->travel(1)->day();
    $fixture['game']->update([
        'status' => 'STATUS_FINAL',
        'home_score' => 27,
        'away_score' => 20,
    ]);
    $this->artisan('sports:settle-bet-decisions', ['--sport' => 'nfl'])
        ->expectsOutput('Settled 1 decision(s).')
        ->assertSuccessful();

    expect(BetSettlement::query()->sole()->result_status)->toBe('win')
        ->and((float) BetSettlement::query()->sole()->profit_units)->toBeGreaterThan(0);
});

it('persists and reports an explicit hold until every official candidate market has an exact quote', function () {
    config()->set('prediction_lifecycle.canonical_pipeline.nfl', true);
    config()->set('nfl.predictions.true_epa.enabled', true);
    config()->set('nfl.predictions.true_epa.backfill_before_generation', true);
    config()->set('nfl_research.enabled', true);
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture, homeLine: -3.0);
    $prediction = Prediction::factory()->create([
        'game_id' => $fixture['game']->getKey(),
        'predicted_spread' => 8.0,
        'predicted_total' => 45.0,
        'win_probability' => 0.72,
        'confidence_score' => 72,
        'model_metadata' => [
            'true_epa' => ['enabled' => true, 'applied' => true, 'reason' => 'applied'],
            'analysis_layer' => [
                'applied' => true,
                'bet_classification' => 'bet',
                'eligibility' => ['status' => 'candidate', 'eligible' => true, 'data_reasons' => []],
                'calculated_edge' => ['market_spread' => 4.0, 'spread_points' => 4.0],
                'reason_codes' => ['spread_market_edge'],
                'risk_flags' => [],
                'pro_signal_layer' => [
                    'tier' => 'official_candidate',
                    'recommended_markets' => [[
                        'market' => 'spread',
                        'score' => 82,
                        'tier' => 'official_candidate',
                    ]],
                ],
            ],
        ],
    ])->load('game.homeTeam', 'game.awayTeam', 'game.sportEvent');
    recordNflPredictionFeatureSnapshot($fixture, $prediction);
    app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinute()->toImmutable());
    freezeNflRecommendationEvidence($fixture, metadata: $prediction->model_metadata);
    $canonical = app(GenerateCanonicalPrediction::class)->execute($fixture['game']->fresh());

    $coverage = app(NflReleasedBetDecisionRecorder::class)->recordWithCoverage($prediction);
    $held = $coverage['decisions']->sole();
    $canonicalHold = BetDecision::query()->where('prediction_table', 'predictions')->where('prediction_id', $canonical->id)->where('market_key', 'spreads')->sole();
    $blocked = app(NflCanonicalCutoverReadinessService::class)->report(2026, daysForward: 8);

    expect($coverage['missing_market_keys'])->toBe(['spreads'])
        ->and($held->status)->toBe('held_candidate')
        ->and($held->is_bet)->toBeFalse()
        ->and($blocked['ready_for_cutover'])->toBeFalse()
        ->and($blocked['official_candidate_market_count'])->toBe(1)
        ->and($blocked['released_candidate_decision_count'])->toBe(0)
        ->and($blocked['missing_released_candidate_decision_game_ids'])->toBe([$fixture['game']->getKey()])
        ->and($blocked['candidate_decision_hold_reasons_by_game'][$fixture['game']->getKey()]['spreads'])
        ->toBe('exact_fresh_paired_quote_missing')
        ->and($blocked['coverage_blockers'])->toContain('missing_released_candidate_decisions');

    foreach ([null, 'null', 'exact_fresh_paired_quote_missing'] as $reason) {
        $canonicalHold->update(['explanation' => [...$held->explanation, 'hold_reason' => $reason]]);
        $report = app(NflCanonicalCutoverReadinessService::class)->report(2026, daysForward: 8);
        expect($report['candidate_decision_hold_reasons_by_game'][$fixture['game']->id])
            ->toBe($reason === null ? [] : ['spreads' => $reason]);
    }

    $this->artisan('sports:settle-bet-decisions', ['--sport' => 'nfl'])
        ->expectsOutput('Settled 0 decision(s).')
        ->assertSuccessful();
    expect(BetSettlement::query()->count())->toBe(0);

    recordNflMarketSnapshot($fixture, homeLine: -4.0);
    $released = app(NflReleasedBetDecisionRecorder::class)
        ->recordWithCoverage($prediction->fresh());
    app(NflPredictionDispositionRecorder::class)->record($prediction->fresh(), $released['candidate_market_keys']);
    app(NflCanonicalDecisionRecorder::class)->record($canonical, $fixture['game']);
    $ready = app(NflCanonicalCutoverReadinessService::class)->report(2026, daysForward: 8);

    expect($released['missing_market_keys'])->toBe([])
        ->and($released['decisions']->sole()->status)->toBe('released_tracking_bet')
        ->and($ready['released_candidate_decision_count'])->toBe(1)
        ->and($ready['missing_released_candidate_decision_game_ids'])->toBe([])
        ->and($ready['ready_for_cutover'])->toBeTrue();
});

it('creates no NFL bet decision for a lean or for an unmatched market line', function (string $classification, float $selectionLine) {
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture, homeLine: -3.0);
    $prediction = Prediction::factory()->create([
        'game_id' => $fixture['game']->getKey(),
        'predicted_spread' => 8.0,
        'predicted_total' => 45.0,
        'win_probability' => 0.72,
        'confidence_score' => 72,
        'model_metadata' => [
            'analysis_layer' => [
                'applied' => true,
                'bet_classification' => $classification,
                'eligibility' => ['eligible' => true],
                'calculated_edge' => [
                    'market_spread' => -$selectionLine,
                    'spread_points' => 5.0,
                    'market_total' => 44.5,
                    'total_points' => 0.5,
                ],
                'reason_codes' => [],
                'risk_flags' => [],
                'pro_signal_layer' => [
                    'tier' => 'official_candidate',
                    'recommended_markets' => [[
                        'market' => 'spread',
                        'score' => 82,
                        'tier' => 'official_candidate',
                    ]],
                    'market_context' => ['spread_price' => -110],
                ],
            ],
        ],
    ])->load('game.homeTeam', 'game.awayTeam', 'game.sportEvent');
    recordNflPredictionFeatureSnapshot($fixture, $prediction);

    $decisions = app(NflReleasedBetDecisionRecorder::class)->record($prediction);
    if ($classification === 'lean') {
        expect($decisions)->toBeEmpty()
            ->and(BetDecision::query()->count())->toBe(0);
    } else {
        expect($decisions)->toHaveCount(1)
            ->and($decisions->sole()->status)->toBe('held_candidate')
            ->and($decisions->sole()->is_bet)->toBeFalse()
            ->and(data_get($decisions->sole()->explanation, 'hold_reason'))
            ->toBe('exact_fresh_paired_quote_missing');
    }
})->with([
    'lean is not a wager' => ['lean', -3.0],
    'released line has no exact quote' => ['bet', -4.0],
]);

it('uses the same 36 hour provider quote expiry for canonical inputs', function (int $hoursOld, bool $available) {
    config()->set('nfl_research.market_freshness_minutes', 2160);
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture, providerObservedAt: now()->subHours($hoursOld)->toIso8601String());
    $market = app(NflPregameMarketSnapshot::class)->capture(
        $fixture['game']->fresh(), now()->toImmutable(), $fixture['event']->starts_at->toImmutable(),
    );
    expect($market['available'])->toBe($available)->and($market['maximum_quote_age_minutes'])->toBe(2160);
})->with([[24, true], [37, false]]);

it('identifies quarantined custom EPA without mislabeling it missing or permitting cutover', function () {
    config()->set('prediction_lifecycle.canonical_pipeline.nfl', true);
    config()->set('nfl.predictions.true_epa.enabled', true);
    config()->set('nfl.predictions.true_epa.backfill_before_generation', true);
    config()->set('nfl_research.enabled', true);
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    freezeNflRecommendationEvidence($fixture, metadata: ['true_epa' => ['enabled' => false, 'applied' => false, 'quarantined' => true], 'analysis_layer' => ['applied' => true]]);
    app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinute()->toImmutable());
    app(GenerateCanonicalPrediction::class)->execute($fixture['game']->fresh());
    $report = app(NflCanonicalCutoverReadinessService::class)->report(2026);
    expect($report['true_epa_quarantined_event_count'])->toBe(1)
        ->and($report['missing_true_epa_disposition_game_ids'])->toBe([])
        ->and($report['coverage_blockers'])->toContain('custom_epa_quarantined')
        ->and($report['read_display_ready'])->toBeTrue()
        ->and($report['recommendation_cutover_ready'])->toBeFalse()
        ->and($report['model_performance_review_required'])->toBeTrue()
        ->and($report['ready_for_cutover'])->toBeFalse();
});

it('keeps readiness dispositions tied to the exact safe canonical revision', function (string $revision) {
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    freezeNflRecommendationEvidence($fixture);
    app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinute()->toImmutable());
    $prediction = app(GenerateCanonicalPrediction::class)->execute($fixture['game']);
    $readiness = app(NflCanonicalCutoverReadinessService::class);
    expect($readiness->report(2026)['recorded_disposition_event_count'])->toBe(1);
    if ($revision === 'same_generation') {
        freezeNflRecommendationEvidence($fixture, outputs: ['predicted_total' => 46.0]);
        $newer = app(GenerateCanonicalPrediction::class)->execute($fixture['game']);
        BetDecision::query()->where('prediction_table', 'predictions')->where('prediction_id', $newer->id)->delete();
        expect($readiness->report(2026)['recorded_disposition_event_count'])->toBe(0);
        app(NflCanonicalDecisionRecorder::class)->record($newer, $fixture['game']);
    } else {
        $snapshot = EventInputSnapshot::factory()->create([
            'sport' => 'nfl', 'sport_event_id' => $fixture['event']->id,
            'captured_at' => now()->subMinute(), 'pregame_safety_status' => $revision === 'unsafe' ? 'unverified' : 'verified',
        ]);
        if ($revision === 'unsafe') {
            $run = CalculationRun::factory()->create([
                'sport_event_id' => $fixture['event']->id, 'event_input_snapshot_id' => $snapshot->id,
                'calculation_release_id' => $prediction->calculationRun->calculation_release_id, 'status' => 'succeeded',
            ]);
            CanonicalPrediction::factory()->create([
                'sport' => 'nfl', 'sport_event_id' => $fixture['event']->id, 'calculation_run_id' => $run->id,
                'revision' => 2, 'phase' => 'pregame', 'publication_state' => 'published', 'published_at' => now(),
            ]);
        }
    }
    expect($readiness->report(2026)['recorded_disposition_event_count'])->toBe(1);
})->with(['older_generation', 'same_generation', 'unsafe']);

it('reads only safety metadata from decision snapshots during NFL readiness', function () {
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    freezeNflRecommendationEvidence($fixture);
    app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinute()->toImmutable());
    app(GenerateCanonicalPrediction::class)->execute($fixture['game']);
    $connection = PredictionFeatureSnapshot::query()->getConnection();
    $connection->enableQueryLog();
    try {
        $report = app(NflCanonicalCutoverReadinessService::class)->report(2026);
        $snapshotReads = collect($connection->getQueryLog())->pluck('query')
            ->filter(fn (string $sql) => str_contains($sql, 'prediction_feature_snapshots') && ! str_contains($sql, 'nfl_predictions'));
        expect($report['recorded_disposition_event_count'])->toBe(1)
            ->and($report['immutable_pregame_market_event_count'])->toBe(1)
            ->and($snapshotReads)->toHaveCount(0);
        foreach ($snapshotReads as $sql) {
            expect($sql)->not->toContain('*')->not->toContain('"features"')->not->toContain('"outputs"');
        }
        $canonicalReads = collect($connection->getQueryLog())->pluck('query')->filter(
            function (string $sql): bool {
                preg_match('/\bfrom ["`]?([a-z_]+)["`]? /i', $sql, $matches);

                return ($matches[1] ?? null) === 'event_input_snapshots';
            },
        );
        expect($canonicalReads)->toHaveCount(1);
        foreach ($canonicalReads as $sql) {
            expect($sql)->toContain('pregame_market')->not->toContain('*')->not->toContain('source_timestamps');
        }
        $runAndDecisionReads = collect($connection->getQueryLog())->pluck('query')->filter(
            function (string $sql): bool {
                preg_match('/\bfrom ["`]?([a-z_]+)["`]? /i', $sql, $matches);

                return in_array($matches[1] ?? null, ['calculation_runs', 'bet_decisions'], true);
            },
        );
        expect($runAndDecisionReads)->toHaveCount(2);
        foreach ($runAndDecisionReads as $sql) {
            expect($sql)->not->toContain('*')->not->toContain('diagnostics')->not->toContain('market_snapshot');
        }
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }
});

it('preserves decision provenance while skipping unused feature snapshot payloads', function (string $kind) {
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    $prediction = Prediction::factory()->create([
        'game_id' => $fixture['game']->id,
        'predicted_spread' => 8.0, 'predicted_total' => 45.0, 'win_probability' => 0.72,
        'confidence_score' => 72,
        'model_metadata' => ['analysis_layer' => [
            'applied' => true, 'bet_classification' => 'bet', 'eligibility' => ['eligible' => true],
            'calculated_edge' => ['market_spread' => 3.0, 'spread_points' => 5.0],
            'pro_signal_layer' => ['tier' => 'official_candidate',
                'recommended_markets' => [['market' => 'spread', 'score' => 82, 'tier' => 'official_candidate']]],
        ]],
    ]);
    $snapshot = recordNflPredictionFeatureSnapshot($fixture, $prediction);
    if ($kind === 'held') {
        MarketQuote::query()->where('game_id', $fixture['game']->id)->where('market_key', 'spreads')->where('side', 'away')->delete();
    }
    $connection = PredictionFeatureSnapshot::query()->getConnection();
    $connection->enableQueryLog();
    try {
        $decisions = $kind === 'disposition'
            ? app(NflPredictionDispositionRecorder::class)->record($prediction)
            : app(NflReleasedBetDecisionRecorder::class)->record($prediction);
        expect($decisions)->toHaveCount($kind === 'disposition' ? 3 : 1);
        foreach ($decisions as $decision) {
            expect($decision->prediction_feature_snapshot_id)->toBe($snapshot->id)
                ->and($decision->model_run_id)->toBe($snapshot->model_run_id)
                ->and(data_get($decision->feature_snapshot, 'feature_hash'))->toBe($snapshot->feature_hash);
            if ($kind === 'disposition') {
                // JSON object key order is not preserved by native MySQL storage. Keep exact scalar comparisons.
                $actualOutputs = data_get($decision->feature_snapshot, 'outputs');
                $expectedOutputs = $snapshot->outputs;
                ksort($actualOutputs);
                ksort($expectedOutputs);
                expect($actualOutputs)->toBe($expectedOutputs);
            } else {
                expect(data_get($decision->feature_snapshot, 'snapshot_run_id'))->toBe($snapshot->snapshot_run_id)
                    ->and($decision->status)->toBe($kind === 'held' ? 'held_candidate' : 'released_tracking_bet');
            }
        }
        $reads = collect($connection->getQueryLog())->pluck('query')->filter(
            fn (string $sql) => str_starts_with(strtolower($sql), 'select') && str_contains($sql, 'prediction_feature_snapshots'),
        );
        expect($reads)->toHaveCount(1);
        foreach ($reads as $sql) {
            expect($sql)->not->toContain('*')->not->toContain('"features"')->not->toContain('"model_metadata"');
        }
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }
})->with(['candidate', 'held', 'disposition']);

it('captures the existing pregame recommendation calculation without legacy publication', function () {
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    $expected = app(GeneratePredictionFromHistoricalElo::class)->previewPregame($fixture['game']);
    app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinute()->toImmutable());
    $native = app(GenerateCanonicalPrediction::class)->execute($fixture['game']);
    $context = data_get($native->calculationRun->inputSnapshot->inputs, 'recommendation_context');
    expect(array_diff_key($context['outputs'], ['calibration_inputs' => true]))->toEqual($expected['outputs'])
        ->and($context['outputs']['calibration_inputs'])->toEqual($expected['model_metadata']['calibration_inputs'])
        ->and($context['outputs']['calibration_inputs']['point'])->toHaveKeys(['predicted_spread', 'predicted_total'])
        ->and($context['outputs']['calibration_inputs']['win_probability'])->toHaveKey('win_probability')
        ->and(array_intersect_key($context['model_metadata'], array_flip(['true_epa', 'analysis_layer'])))->toEqual(array_intersect_key($expected['model_metadata'], array_flip(['true_epa', 'analysis_layer'])))
        ->and($context['evidence_source_version'])->toBe(NflEvidenceForecastSource::VERSION)
        ->and($context['runtime_configuration_hash'])->toBe(app(ModelRunRecorder::class)->configHash('nfl'))
        ->and($context['model_metadata']['qb_form'])->toEqual(collect(['home', 'away'])->mapWithKeys(fn (string $side): array => [
            $side => array_intersect_key((array) data_get($expected['model_metadata'], 'qb_form.'.$side, []), array_flip(['qb_id', 'identity_status'])),
        ])->all())
        ->and($context['forecast_role'])->toBe('recommendation_evidence_only')
        ->and($native->model_version)->toBe('1.2.0')
        ->and(Prediction::query()->count())->toBe(0)
        ->and(PredictionFeatureSnapshot::query()->count())->toBe(0)
        ->and(BetDecision::query()->where('prediction_table', 'predictions')->count())->toBe(3)
        ->and(BetDecision::query()->where('is_public', true)->count())->toBe(0);
});

it('cannot satisfy canonical readiness with colliding legacy identities or wrong native lineage', function () {
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    freezeNflRecommendationEvidence($fixture);
    app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinute()->toImmutable());
    $native = app(GenerateCanonicalPrediction::class)->execute($fixture['game']);
    $legacy = recordNflLegacyEpaDisposition($fixture);
    expect($native->id)->toBe($legacy->id);
    BetDecision::query()->where('prediction_table', 'predictions')->where('market_key', 'totals')->delete();
    $readiness = app(NflCanonicalCutoverReadinessService::class);
    expect($readiness->report(2026)['recorded_disposition_event_count'])->toBe(0);
    $recorder = app(NflCanonicalDecisionRecorder::class);
    $recorder->record($native, $fixture['game']);
    expect($readiness->report(2026)['recorded_disposition_event_count'])->toBe(1);
    $decision = BetDecision::query()->where('prediction_table', 'predictions')->where('market_key', 'totals')->sole();
    $decision->update(['feature_snapshot' => [...$decision->feature_snapshot, 'calculation_run_id' => (string) Str::uuid()]]);
    expect($readiness->report(2026)['recorded_disposition_event_count'])->toBe(0)
        ->and($decision->prediction_feature_snapshot_id)->toBeNull()
        ->and($decision->feature_snapshot['input_hash'])->toBe($native->calculationRun->inputSnapshot->content_hash);
});

it('keeps readiness read-only and never queries legacy prediction evidence', function () {
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    freezeNflRecommendationEvidence($fixture);
    app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinute()->toImmutable());
    app(GenerateCanonicalPrediction::class)->execute($fixture['game']);
    $connection = CanonicalPrediction::query()->getConnection();
    $connection->enableQueryLog();
    $connection->flushQueryLog();
    try {
        $report = app(NflCanonicalCutoverReadinessService::class)->report(2026);
        expect($report['canonical_prediction_event_count'])->toBe(1)
            ->and($report['recorded_disposition_event_count'])->toBe(1);
        foreach ($connection->getQueryLog() as $query) {
            expect(strtolower($query['query']))->not->toContain('nfl_predictions')->not->toContain('prediction_feature_snapshots')
                ->not->toStartWith('insert')->not->toStartWith('update')->not->toStartWith('delete');
        }
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }
});

it('does not promote a frozen data hold when mutable legacy evidence becomes favorable', function () {
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    freezeNflRecommendationEvidence($fixture, applied: false);
    app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinute()->toImmutable());
    $native = app(GenerateCanonicalPrediction::class)->execute($fixture['game']);
    recordNflLegacyEpaDisposition($fixture, applied: true);
    $before = $native->getAttributes();
    $decisions = app(NflCanonicalDecisionRecorder::class)->record($native, $fixture['game']);
    expect($decisions->every(fn (BetDecision $decision) => $decision->status === 'model_hold' && ! $decision->is_bet && ! $decision->is_public && $decision->is_tracking_only))->toBeTrue()
        ->and(app(NflCanonicalCutoverReadinessService::class)->report(2026)['true_epa_explicit_hold_event_count'])->toBe(1)
        ->and($native->fresh()->getAttributes())->toBe($before);
});

it('accepts current canonical evidence without creating legacy prediction snapshots', function () {
    config(['prediction_lifecycle.canonical_pipeline.nfl' => true]);
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    freezeNflRecommendationEvidence($fixture);
    app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinute()->toImmutable());
    $runner = Mockery::mock(NflPregamePipelineRunner::class);
    $runner->shouldReceive('run')->once()->andReturnUsing(function (array $steps) use ($fixture): array {
        expect(collect($steps)->pluck('command')->all())->not->toContain('nfl:generate-predictions');
        app(GenerateCanonicalPrediction::class)->execute($fixture['game']);

        return ['successful' => true, 'failed_step' => null, 'exit_code' => 0];
    });
    app()->instance(NflPregamePipelineRunner::class, $runner);
    $this->artisan('nfl:run-pregame-pipeline', ['--season' => 2026])->assertSuccessful();
    expect(Prediction::query()->count())->toBe(0)
        ->and(PredictionFeatureSnapshot::query()->count())->toBe(0);
});

it('reuses unchanged fresh canonical evidence across pregame pipeline runs without fabricating revisions', function () {
    config(['prediction_lifecycle.canonical_pipeline.nfl' => true]);
    $this->travelTo('2026-10-28 10:00:00');
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    freezeNflRecommendationEvidence($fixture);
    app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinute()->toImmutable());
    $runner = Mockery::mock(NflPregamePipelineRunner::class);
    $runner->shouldReceive('run')->twice()->andReturnUsing(function () use ($fixture): array {
        app(GenerateCanonicalPrediction::class)->execute($fixture['game']);

        return ['successful' => true, 'failed_step' => null, 'exit_code' => 0];
    });
    app()->instance(NflPregamePipelineRunner::class, $runner);
    $this->artisan('nfl:run-pregame-pipeline', ['--season' => 2026])->assertSuccessful();
    $this->travel(1)->minutes();
    $this->artisan('nfl:run-pregame-pipeline', ['--season' => 2026])->assertSuccessful();
    expect(CanonicalPrediction::query()->count())->toBe(1)
        ->and(EventInputSnapshot::query()->count())->toBe(1)
        ->and(BetDecision::query()->count())->toBe(3);
});

it('does not record decisions for a withdrawn revision even when the caller retained a stale published model', function () {
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    freezeNflRecommendationEvidence($fixture);
    app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinute()->toImmutable());
    $native = app(GenerateCanonicalPrediction::class)->execute($fixture['game']);
    $native->fresh()->update(['publication_state' => 'withdrawn', 'withdrawn_at' => now()]);
    expect(app(NflCanonicalDecisionRecorder::class)->record($native, $fixture['game']))->toBeEmpty()
        ->and(BetDecision::query()->count())->toBe(3);
});

it('requires versioned native recommendation evidence rather than falling back to a legacy snapshot', function () {
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    recordNflLegacyEpaDisposition($fixture);
    $builder = Mockery::mock(NflRecommendationInputBuilder::class);
    $builder->shouldReceive('capture')->andReturn(['model_metadata' => ['true_epa' => ['enabled' => true, 'applied' => true]]]);
    app()->instance(NflRecommendationInputBuilder::class, $builder);
    app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinute()->toImmutable());
    app(GenerateCanonicalPrediction::class)->execute($fixture['game']);
    $report = app(NflCanonicalCutoverReadinessService::class)->report(2026);
    expect($report['recorded_disposition_event_count'])->toBe(0)
        ->and($report['coverage_blockers'])->toContain('missing_true_epa_disposition', 'missing_market_dispositions')
        ->and(BetDecision::query()->where('prediction_table', 'predictions')->count())->toBe(0);
});

it('uses canonical recommendation evidence as the research baseline without requiring a legacy row', function () {
    config(['prediction_lifecycle.canonical_pipeline.nfl' => true]);
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    freezeNflRecommendationEvidence($fixture);
    app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinute()->toImmutable());
    app(GenerateCanonicalPrediction::class)->execute($fixture['game']);
    $revision = app(ResearchPipeline::class)->review($fixture['game'], research: false);
    expect($revision)->not->toBeNull()
        ->and($revision->baseline['predicted_spread'])->toBe(6.5)
        ->and($revision->brief['eligibility']['data_reasons'])->not->toContain('original_prediction_missing')
        ->and(Prediction::query()->count())->toBe(0);
});

it('settles canonical no-bet observations counterfactually without manufacturing wagers', function () {
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    freezeNflRecommendationEvidence($fixture);
    app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinute()->toImmutable());
    $native = app(GenerateCanonicalPrediction::class)->execute($fixture['game']);
    $decisions = BetDecision::query()->where('prediction_table', 'predictions')->get();
    expect($decisions)->toHaveCount(3)
        ->and($decisions->every(fn (BetDecision $decision) => $decision->status === 'model_no_bet' && ! $decision->is_bet && ! $decision->is_public))->toBeTrue();
    $this->travel(9)->hours();
    $fixture['game']->update(['status' => 'STATUS_FINAL', 'home_score' => 27, 'away_score' => 20]);
    $this->artisan('sports:settle-bet-decisions', ['--sport' => 'nfl'])->assertSuccessful();
    expect(BetSettlement::query()->count())->toBe(3);
    foreach (BetSettlement::query()->get() as $settlement) {
        expect((float) $settlement->profit_units)->toBe(0.0);
    }
});

it('checks readiness against the active approved replacement rather than an invalidated default version', function () {
    config(['prediction_lifecycle.canonical_pipeline.nfl' => true]);
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    freezeNflRecommendationEvidence($fixture);
    $invalidated = app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subHours(2)->toImmutable());
    app(CalculationReleaseManager::class)->invalidate($invalidated, 'Synthetic default release replacement.');
    $replacement = app(NflCalculationReleaseRegistrar::class)->register('1.2.1', effectiveAt: now()->subMinute()->toImmutable());
    app(GenerateCanonicalPrediction::class)->execute($fixture['game']->fresh());
    $report = app(NflCanonicalCutoverReadinessService::class)->report(2026);
    expect($report['selected_release_id'])->toBe($replacement->id)
        ->and($report['cutover_release_version'])->toBe('1.2.1')
        ->and(Carbon::parse($report['cutover_started_at'])->toDateTimeString())->toBe($replacement->effective_at->toDateTimeString())
        ->and($report['ready_for_cutover'])->toBeTrue()
        ->and($report['next_action'])->toContain('separate model-performance review');
});

it('reports unavailable effective releases without treating coverage as release approval', function (string $variant) {
    $release = app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: ($variant === 'future' ? now()->addDay() : now()->subMinute())->toImmutable());
    if ($variant === 'ambiguous') {
        app(NflCalculationReleaseRegistrar::class)->register('1.2.1', effectiveAt: now()->subMinute()->toImmutable());
    } elseif ($variant === 'invalidated') {
        app(CalculationReleaseManager::class)->invalidate($release, 'Synthetic unavailable release control.');
    }
    $report = app(NflCanonicalCutoverReadinessService::class)->report(2026);
    expect($report['ready_for_cutover'])->toBeFalse()
        ->and($report['configuration_blockers'])->toContain('canonical_release_unavailable')
        ->and($report['next_action'])->toContain('Do not backdate or revive invalidated releases');
})->with(['invalidated', 'future', 'ambiguous']);

it('holds an approved release with an incompatible frozen input contract', function () {
    CalculationRelease::factory()->approved()->create(['sport' => 'nfl', 'phase' => 'pregame',
        'calculator_name' => 'nfl-pregame-rules', 'semantic_version' => '1.1.0',
        'input_schema_version' => 'nfl-pregame-v2', 'effective_at' => now()->subMinute()]);
    $report = app(NflCanonicalCutoverReadinessService::class)->report(2026);
    expect($report['ready_for_cutover'])->toBeFalse()
        ->and($report['configuration_blockers'])->toContain('canonical_release_incompatible');
});

it('retains the custom EPA quarantine when the approved replacement release has complete coverage', function () {
    config(['prediction_lifecycle.canonical_pipeline.nfl' => true]);
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    freezeNflRecommendationEvidence($fixture, metadata: ['true_epa' => ['enabled' => false, 'applied' => false, 'quarantined' => true], 'analysis_layer' => ['applied' => true]]);
    $release = app(NflCalculationReleaseRegistrar::class)->register('1.2.1', effectiveAt: now()->subMinute()->toImmutable());
    app(GenerateCanonicalPrediction::class)->execute($fixture['game']->fresh());
    $report = app(NflCanonicalCutoverReadinessService::class)->report(2026);
    expect($report['selected_release_id'])->toBe($release->id)
        ->and($report['safe_published_event_count'])->toBe(1)
        ->and($report['coverage_blockers'])->toContain('custom_epa_quarantined')
        ->and($report['read_display_ready'])->toBeTrue()
        ->and($report['recommendation_cutover_ready'])->toBeFalse()
        ->and($report['model_performance_review_required'])->toBeTrue()
        ->and($report['ready_for_cutover'])->toBeFalse();
});

it('publishes the established frozen NFL model under an explicit new release without changing prior releases', function () {
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    freezeNflRecommendationEvidence($fixture, outputs: ['predicted_spread' => 6.5, 'predicted_total' => 45, 'win_probability' => 0.65]);
    $release = app(NflCalculationReleaseRegistrar::class)->register('1.3.0', effectiveAt: now()->subMinute()->toImmutable());
    $prediction = app(GenerateCanonicalPrediction::class)->execute($fixture['game']->fresh());
    expect($release->configuration['forecast']['source'])->toBe('frozen_nfl_model_v1')
        ->and((float) $prediction->markets->firstWhere('market_type', 'spread')->projected_line)->toBe(-6.5)
        ->and((float) $prediction->markets->firstWhere('market_type', 'total')->projected_line)->toBe(45.0)
        ->and((float) $prediction->markets->firstWhere('selection', 'home')->probability)->toBe(0.65)
        ->and($prediction->output_metadata['forecast_model_version'])->toBe('fixture-recommendation-v1')
        ->and($prediction->output_metadata['forecast_source'])->toBe('frozen_nfl_model_v1');
});

it('does not fill missing frozen full-model outputs with the simpler primary model', function (string $missing) {
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    freezeNflRecommendationEvidence($fixture, outputs: [$missing => null]);
    app(NflCalculationReleaseRegistrar::class)->register('1.3.0', effectiveAt: now()->subMinute()->toImmutable());
    expect(fn () => app(GenerateCanonicalPrediction::class)->execute($fixture['game']->fresh()))
        ->toThrow(PredictionLifecycleException::class);
    expect(CanonicalPrediction::where('publication_state', 'published')->count())->toBe(0);
})->with(['predicted_spread', 'predicted_total', 'win_probability']);

it('preserves quarantine and no-public-bet holds with the frozen full-model release', function () {
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    freezeNflRecommendationEvidence($fixture, metadata: ['true_epa' => ['enabled' => false, 'applied' => false, 'quarantined' => true],
        'analysis_layer' => ['applied' => true, 'bet_classification' => 'hold', 'eligibility' => ['status' => 'hold', 'eligible' => false, 'data_reasons' => ['custom_epa_quarantined']]]]);
    app(NflCalculationReleaseRegistrar::class)->register('1.3.0', effectiveAt: now()->subMinute()->toImmutable());
    $prediction = app(GenerateCanonicalPrediction::class)->execute($fixture['game']->fresh());
    expect($prediction->output_metadata['custom_epa_quarantined'])->toBeTrue()
        ->and(BetDecision::where('prediction_id', $prediction->id)->where('is_public', true)->count())->toBe(0)
        ->and(BetDecision::where('prediction_id', $prediction->id)->where('is_bet', true)->count())->toBe(0);
});

it('requires complete full-model publication before marking read transport ready while retaining quarantine', function () {
    config(['prediction_lifecycle.canonical_pipeline.nfl' => true]);
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    freezeNflRecommendationEvidence($fixture, metadata: ['true_epa' => ['enabled' => false, 'applied' => false, 'quarantined' => true], 'analysis_layer' => ['applied' => true]]);
    app(NflCalculationReleaseRegistrar::class)->register('1.3.0', effectiveAt: now()->subMinute()->toImmutable());
    $readiness = app(NflCanonicalCutoverReadinessService::class);
    expect($readiness->report(2026)['read_transport_ready'])->toBeFalse();
    app(GenerateCanonicalPrediction::class)->execute($fixture['game']->fresh());
    $report = $readiness->report(2026);
    expect($report['canonical_true_epa_role'])->toBe('frozen_full_model_disposition')
        ->and($report['read_transport_ready'])->toBeTrue()
        ->and($report['full_model_forecast_event_count'])->toBe(1)
        ->and($report['missing_full_model_forecast_game_ids'])->toBe([])
        ->and($report['recommendation_cutover_ready'])->toBeFalse()
        ->and($report['model_performance_review_required'])->toBeTrue()
        ->and($report['coverage_blockers'])->toContain('custom_epa_quarantined');
});

it('preserves canonical board research evidence without promoting held research to a public bet', function () {
    config(['prediction_lifecycle.canonical_pipeline.nfl' => true, 'prediction_lifecycle.canonical_reads.nfl' => true]);
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    freezeNflRecommendationEvidence($fixture, metadata: ['true_epa' => ['enabled' => false, 'applied' => false, 'quarantined' => true], 'analysis_layer' => ['applied' => true]]);
    app(NflCalculationReleaseRegistrar::class)->register('1.3.0', effectiveAt: now()->subMinute()->toImmutable());
    $prediction = app(GenerateCanonicalPrediction::class)->execute($fixture['game']->fresh());
    $pipeline = app(ResearchPipeline::class);
    $report = SportsGameContextReport::create(['sport' => 'nfl', 'game_id' => $fixture['game']->id, 'status' => 'ready', 'prompt_version' => 'test', 'input_hash' => str_repeat('a', 64), 'researched_at' => now(), 'expires_at' => now()->addHour()]);
    $revision = ResearchRevision::create(['created_at' => now(), 'game_id' => $fixture['game']->id, 'report_id' => $report->id, 'input_hash' => str_repeat('b', 64), 'baseline' => [], 'revised' => ['predicted_spread' => 7.0, 'predicted_total' => 46, 'win_probability' => .66], 'evidence' => [], 'brief' => ['eligibility' => ['status' => 'pass', 'data_complete' => true, 'data_reasons' => []], 'stored_prediction_hash' => $pipeline->storedPredictionHash($pipeline->storedForecast($fixture['game']))], 'market' => []]);
    $prediction->load(['sportEvent.nflGame', 'calculationRun.inputSnapshot', 'markets']);
    $board = app(NflPredictionBoardContext::class)->forPredictions(collect([$prediction]))->get($prediction->id);
    expect($board['research']['status'])->toBe('reviewed')
        ->and($board['research']['prediction_changed'])->toBeFalse()
        ->and($board['forecast'])->toBeNull()
        ->and($board['forecast_source'])->toBe('Published model forecast')
        ->and((float) $board['research_scenario']['predicted_spread'])->toBe(7.0);
    $presentation = app(CanonicalPredictionPresentationService::class)->forPrediction($prediction, $board);
    expect($presentation->nflBoard['research']['decision'])->toBe('hold')
        ->and($presentation->nflBoard['research']['reasons'])->toContain('canonical_approval_required');
    $revision->update(['brief' => [...$revision->brief, 'stored_prediction_hash' => str_repeat('f', 64)]]);
    $changed = app(NflPredictionBoardContext::class)->forPredictions(collect([$prediction]))->get($prediction->id);
    expect($changed['research']['status'])->toBe('prediction_changed')->and($changed['forecast'])->toBeNull();
});

it('rejects a model market payload that differs from its frozen quote authority', function () {
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    freezeNflRecommendationEvidence($fixture);
    $records = app('nfl-test-recommendation-evidence');
    $records[$fixture['game']->id]['market_input_payload_hash'] = str_repeat('f', 64);
    app()->instance('nfl-test-recommendation-evidence', $records);
    app(NflCalculationReleaseRegistrar::class)->register('1.3.0', effectiveAt: now()->subMinute()->toImmutable());
    expect(fn () => app(GenerateCanonicalPrediction::class)->execute($fixture['game']))
        ->toThrow(PredictionLifecycleException::class, 'model market inputs do not match');
    expect(CanonicalPrediction::query()->where('publication_state', 'published')->count())->toBe(0);
});

it('grades the latest safe NFL pregame revision instead of a newer invalid revision', function (string $corruption) {
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinutes(2)->toImmutable());
    $first = app(GenerateCanonicalPrediction::class)->execute($fixture['game']->fresh());
    $this->travel(1)->minutes();
    recordNflMarketSnapshot($fixture, homeLine: -4.0);
    $second = app(GenerateCanonicalPrediction::class)->execute($fixture['game']->fresh());
    expect($second->id)->not->toBe($first->id);
    $input = $second->calculationRun->inputSnapshot;
    match ($corruption) {
        'late_generated' => DB::table('predictions')->where('id', $second->id)
            ->update(['generated_at' => $fixture['event']->starts_at->addMinute()]),
        'source_after_capture' => DB::table('event_input_snapshots')->where('id', $input->id)
            ->update(['cutoff_at' => $fixture['event']->starts_at, 'latest_source_available_at' => $input->captured_at->addMinute()]),
        'unsafe_input' => DB::table('event_input_snapshots')->where('id', $input->id)
            ->update(['pregame_safety_status' => 'unknown']),
        'late_cutoff' => DB::table('event_input_snapshots')->where('id', $input->id)
            ->update(['cutoff_at' => $fixture['event']->starts_at->addMinute()]),
        'mismatched_output' => DB::table('calculation_runs')->where('id', $second->calculation_run_id)
            ->update(['output_hash' => str_repeat('0', 64)]),
    };
    expect(app(CanonicalSportPredictionQuery::class)->queryForSport('nfl', ['game_id' => $fixture['game']->id])->exists())->toBeFalse();
    $this->travel(1)->day();
    $fixture['game']->update(['status' => 'STATUS_FINAL', 'home_score' => 30, 'away_score' => 20, 'game_clock' => '0:00']);
    $grader = app(CanonicalTeamGameEvaluator::class);
    expect($grader->pendingGameIds(collect([$fixture['game']->fresh()]), 'nfl')->all())->toBe([$fixture['game']->id]);
    $evaluation = $grader->evaluate($fixture['game']->fresh(), 'nfl');
    expect($evaluation->canonical_prediction_id)->toBe($first->id)
        ->and($grader->pendingGameIds(collect([$fixture['game']->fresh()]), 'nfl'))->toBeEmpty();
})->with(['late_generated', 'source_after_capture', 'unsafe_input', 'late_cutoff', 'mismatched_output']);

it('rejects an unverified model-selected line even when the raw market payload matches', function () {
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    freezeNflRecommendationEvidence($fixture);
    $records = app('nfl-test-recommendation-evidence');
    $records[$fixture['game']->id]['market_input_payload_hash'] = app(CanonicalPayloadHasher::class)->hash($fixture['game']->fresh()->odds_data);
    $records[$fixture['game']->id]['market_input_selection'] = [
        'spreads' => ['bookmaker_key' => 'stale-first-book', 'bookmaker_title' => 'Stale First Book', 'line' => -15.0],
    ];
    app()->instance('nfl-test-recommendation-evidence', $records);
    app(NflCalculationReleaseRegistrar::class)->register('1.3.0', effectiveAt: now()->subMinute()->toImmutable());
    expect(fn () => app(GenerateCanonicalPrediction::class)->execute($fixture['game']))
        ->toThrow(PredictionLifecycleException::class, 'without matching fresh paired quote evidence');
    expect(CanonicalPrediction::query()->where('publication_state', 'published')->count())->toBe(0);
});

it('defaults new operator registration to the corrected full-model release without rewriting old releases', function () {
    $this->artisan('nfl:register-calculation-release', ['--draft' => true])->assertSuccessful();
    $release = CalculationRelease::query()->where('semantic_version', '1.3.2')->sole();
    expect($release->status)->toBe('draft')
        ->and(data_get($release->configuration, 'forecast.source'))->toBe('frozen_nfl_model_v1');
});

it('compares model market content independently of JSON object key order', function () {
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    freezeNflRecommendationEvidence($fixture);
    $records = app('nfl-test-recommendation-evidence');
    $reordered = array_reverse($fixture['game']->fresh()->odds_data, true);
    $records[$fixture['game']->id]['market_input_payload_hash'] = app(CanonicalPayloadHasher::class)->hash($reordered);
    app()->instance('nfl-test-recommendation-evidence', $records);
    app(NflCalculationReleaseRegistrar::class)->register('1.3.1', effectiveAt: now()->subMinute()->toImmutable());
    $prediction = app(GenerateCanonicalPrediction::class)->execute($fixture['game']);
    expect($prediction->publication_state)->toBe('published')->and($prediction->model_version)->toBe('1.3.1');
});

it('never publishes corrected numeric inputs under the older full-model release identity', function () {
    $fixture = nflCanonicalMarketFixture();
    recordNflMarketSnapshot($fixture);
    freezeNflRecommendationEvidence($fixture);
    $records = app('nfl-test-recommendation-evidence');
    $records[$fixture['game']->id]['numeric_contract'] = NflRecommendationInputBuilder::NUMERIC_CONTRACT;
    app()->instance('nfl-test-recommendation-evidence', $records);
    app(NflCalculationReleaseRegistrar::class)->register('1.3.0', effectiveAt: now()->subMinute()->toImmutable());
    expect(fn () => app(GenerateCanonicalPrediction::class)->execute($fixture['game']))
        ->toThrow(PredictionLifecycleException::class, 'require calculation release 1.3.1');
    expect(CanonicalPrediction::query()->where('publication_state', 'published')->count())->toBe(0);
});

it('uses the activation instant rather than its UTC wall clock when retiring active NFL releases', function () {
    config(['app.timezone' => 'America/Chicago']);
    $this->travelTo(Carbon::parse('2026-11-25T19:00:00-06:00'));
    $future = CalculationRelease::factory()->approved()->create([
        'sport' => 'nfl', 'phase' => 'pregame', 'semantic_version' => 'future-test',
        'effective_at' => now()->addHours(2), 'retired_at' => null,
    ]);
    $instant = now()->toImmutable();
    $this->artisan('nfl:register-calculation-release', [
        '--replace-active' => true, '--effective-at' => $instant->utc()->toIso8601String(),
    ])->assertSuccessful();
    $current = CalculationRelease::query()->where('sport', 'nfl')->where('semantic_version', '1.3.2')->sole();
    expect($future->fresh()->status)->toBe('approved')->and($future->fresh()->retired_at)->toBeNull()
        ->and($current->effective_at->equalTo($instant))->toBeTrue();
});

it('freezes the optional training frame and its observation time in a real canonical publication', function () {
    config(['nfl_ml.training_capture.enabled' => true]);
    $fixture = nflCanonicalMarketFixture();
    $start = $fixture['event']->starts_at->copy()->utc();
    $fixture['game']->update(['game_date' => $start->toDateString(), 'game_time' => $start->format('H:i:s')]);
    recordNflMarketSnapshot($fixture);
    app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinutes(2)->toImmutable());
    $prediction = app(GenerateCanonicalPrediction::class)->execute($fixture['game']->fresh());
    $snapshot = $prediction->calculationRun->inputSnapshot;
    $capture = data_get($snapshot->inputs, 'recommendation_context.training_capture');
    expect($capture['status'])->toBe('captured')
        ->and($capture['features'])->toHaveKey('feature_model_win_probability')
        ->and(data_get($snapshot->source_timestamps, 'tabular_training_capture'))->toBe($capture['observed_at_utc']);
    $hash = $snapshot->content_hash;
    $original = $capture;
    $fixture['home']->update(['elo_rating' => 1700]);
    expect(data_get($snapshot->fresh()->inputs, 'recommendation_context.training_capture'))->toBe($original)
        ->and($snapshot->fresh()->content_hash)->toBe($hash)
        ->and(Prediction::query()->where('game_id', $fixture['game']->id)->count())->toBe(0);
});

it('preserves equivalent public publication identity across a later training observation', function (bool $enabled) {
    $this->travelTo(Carbon::parse('2026-12-02T18:00:00Z'));
    config(['nfl_ml.training_capture.enabled' => $enabled]);
    $fixture = nflCanonicalMarketFixture();
    $start = $fixture['event']->starts_at->copy()->utc();
    $fixture['game']->update(['game_date' => $start->toDateString(), 'game_time' => $start->format('H:i:s')]);
    recordNflMarketSnapshot($fixture);
    app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinutes(2)->toImmutable());
    $first = app(GenerateCanonicalPrediction::class)->execute($fixture['game']->fresh());
    $effects = DB::table('prediction_publication_effects')->count();
    $this->travel(1)->minutes();
    $second = app(GenerateCanonicalPrediction::class)->execute($fixture['game']->fresh());
    expect($second->id)->toBe($first->id)
        ->and(DB::table('prediction_publication_effects')->count())->toBe($effects);
    if ($enabled) {
        $original = data_get($first->calculationRun->inputSnapshot->inputs, 'recommendation_context.training_capture');
        expect(data_get($second->calculationRun->inputSnapshot->inputs, 'recommendation_context.training_capture'))->toBe($original);
        $fixture['home']->update(['elo_rating' => 1750]);
        $preview = app(GeneratePredictionFromHistoricalElo::class)->previewTrainingInputs($fixture['game']->fresh());
        $preview['tabular_features']['feature_home_elo'] = (float) ($preview['tabular_features']['feature_home_elo'] ?? 1500) + 10;
        $calculator = Mockery::mock(GeneratePredictionFromHistoricalElo::class)->makePartial();
        $calculator->__construct();
        $calculator->shouldReceive('previewTrainingInputs')->once()->andReturn($preview);
        app()->instance(GeneratePredictionFromHistoricalElo::class, $calculator);
        $this->travel(1)->minutes();
        $changed = app(GenerateCanonicalPrediction::class)->execute($fixture['game']->fresh());
        $newFrame = data_get($changed->calculationRun->inputSnapshot->inputs, 'recommendation_context.training_capture');
        expect($changed->id)->not->toBe($first->id)
            ->and($newFrame['observed_at_utc'])->not->toBe($original['observed_at_utc'])
            ->and($newFrame['features'])->not->toBe($original['features'])
            ->and(data_get($first->calculationRun->inputSnapshot->fresh()->inputs, 'recommendation_context.training_capture'))->toBe($original);
    }
    $this->travelBack();
})->with(['capture disabled' => false, 'capture enabled' => true]);

it('does not borrow availability from an inadmissible published training frame', function (string $variant) {
    $this->travelTo(Carbon::parse('2026-12-02T18:00:00Z'));
    config(['nfl_ml.training_capture.enabled' => true]);
    $fixture = nflCanonicalMarketFixture();
    $start = $fixture['event']->starts_at->copy()->utc();
    $fixture['game']->update(['game_date' => $start->toDateString(), 'game_time' => $start->format('H:i:s')]);
    recordNflMarketSnapshot($fixture);
    app(NflCalculationReleaseRegistrar::class)->register(effectiveAt: now()->subMinutes(2)->toImmutable());
    $published = app(GenerateCanonicalPrediction::class)->execute($fixture['game']->fresh());
    $input = $published->calculationRun->inputSnapshot;
    $inputs = $input->inputs;
    $times = $input->source_timestamps;
    $frame = &$inputs['recommendation_context']['training_capture'];
    if ($variant === 'invalidated') {
        DB::table('calculation_releases')->where('id', $published->calculationRun->calculation_release_id)->update(['invalidated_at' => now()]);
    } elseif ($variant === 'withdrawn') {
        DB::table('predictions')->where('id', $published->id)->update(['publication_state' => 'withdrawn']);
    } elseif ($variant === 'source_time') {
        $times['tabular_training_capture'] = '2026-12-02T17:59:00.000000Z';
    } elseif ($variant === 'frame_hash') {
        $frame['content_hash'] = str_repeat('0', 64);
    } else {
        if ($variant === 'future_time') {
            $frame['observed_at_utc'] = '2026-12-02T19:00:00.000000Z';
            $times['tabular_training_capture'] = $frame['observed_at_utc'];
        } else {
            $frame['source_hash'] = str_repeat('0', 64);
        }
        unset($frame['content_hash']);
        $frame['content_hash'] = app(CanonicalPayloadHasher::class)->hash($frame);
    }
    DB::table('event_input_snapshots')->where('id', $input->id)->update([
        'inputs' => json_encode($inputs, JSON_THROW_ON_ERROR), 'source_timestamps' => json_encode($times, JSON_THROW_ON_ERROR),
    ]);
    $before = (array) DB::table('event_input_snapshots')->where('id', $input->id)->first();
    $this->travel(1)->minutes();
    $fresh = app(NflTabularInputCapture::class)->capture($fixture['game']->fresh());
    expect($fresh['status'])->toBe('captured')
        ->and($fresh['observed_at_utc'])->toBe('2026-12-02T18:01:00.000000Z')
        ->and((array) DB::table('event_input_snapshots')->where('id', $input->id)->first())->toBe($before)
        ->and(CanonicalPrediction::count())->toBe(1);
    $this->travelBack();
})->with(['frame_hash', 'source_time', 'future_time', 'source_hash', 'invalidated', 'withdrawn']);

function nflPrivateShadowBaselineFixture(bool $fractionalTraining = false): array
{
    $fixture = nflCanonicalMarketFixture();
    // Production imported NFL date/clock carriers are UTC; this helper otherwise builds application-wall clocks.
    $utcStart = $fixture['event']->starts_at->utc();
    DB::table('nfl_games')->where('id', $fixture['game']->id)->update(['game_date' => $utcStart->toDateString(), 'game_time' => $utcStart->format('H:i:s')]);
    $fixture['game']->refresh();
    recordNflMarketSnapshot($fixture);
    freezeNflRecommendationEvidence($fixture);
    $records = app('nfl-test-recommendation-evidence');
    $records[$fixture['game']->id]['evidence_source_version'] = NflEvidenceForecastSource::VERSION;
    $records[$fixture['game']->id]['runtime_configuration_hash'] = app(ModelRunRecorder::class)->configHash('nfl');
    if ($fractionalTraining) {
        $records[$fixture['game']->id]['training_capture'] = ['status' => 'captured',
            'observed_at_utc' => now()->utc()->format('Y-m-d\TH:i:s.u\Z')];
    }
    app()->instance('nfl-test-recommendation-evidence', $records);
    app(NflCalculationReleaseRegistrar::class)->register(semanticVersion: '1.3.2', effectiveAt: now()->subMinutes(2)->toImmutable());
    $fixture['canonical'] = app(GenerateCanonicalPrediction::class)->execute($fixture['game']->fresh());
    DB::table(NflShadowCapacity::TABLE)->insertOrIgnore(['slot_key' => NflShadowCapacity::KEY]);

    return $fixture;
}

it('admits actual canonical public baseline margins and watches its source through physical commit', function () {
    $fixture = nflPrivateShadowBaselineFixture();
    $capacity = new NflShadowCapacity;
    $capacity->claim();
    try {
        $source = app(NflShadowBaselineSource::class);
        $frame = $source->capture($fixture['game']->id, $capacity);
        expect($frame['baseline_outputs'])->toBe(['win_probability' => 0.65, 'predicted_spread' => 6.5, 'predicted_total' => 45.0]);
        $checks = new PredictionPersistenceChecks(DB::connection());
        $checks->transaction(function (int $depth) use ($source, $frame, $capacity, $checks): void {
            expect($source->lockAndWatch($frame, $capacity, $checks, $depth)['source_hash'])->toBe($frame['source_hash']);
        });
        expect(ShadowModelOutput::query()->count())->toBe(0);
    } finally {
        $capacity->release();
    }
});

it('refuses changed or corrupted canonical baseline sources before any shadow evidence commit', function (string $change) {
    $fixture = nflPrivateShadowBaselineFixture();
    $capacity = new NflShadowCapacity;
    $capacity->claim();
    try {
        $source = app(NflShadowBaselineSource::class);
        $frame = $source->capture($fixture['game']->id, $capacity);
        $prediction = $fixture['canonical'];
        match ($change) {
            'release' => DB::table('calculation_releases')->where('id', $frame['release_id'])->update(['status' => 'invalidated', 'invalidated_at' => now()]),
            'withdrawal' => DB::table('predictions')->where('id', $prediction->id)->update(['publication_state' => 'withdrawn', 'withdrawn_at' => now()]),
            'kickoff' => DB::table('sport_events')->where('id', $frame['event_id'])->update(['starts_at' => now()->subMinute()]),
            'output' => DB::table('prediction_markets')->where('prediction_id', $prediction->id)->where('market_type', 'spread')->update(['projected_line' => -99]),
            'input_hash' => DB::table('event_input_snapshots')->where('id', $frame['input_id'])->update(['content_hash' => str_repeat('a', 64)]),
            'oversized_input' => DB::table('event_input_snapshots')->where('id', $frame['input_id'])->update(['inputs' => json_encode(['oversized' => str_repeat('x', 2097153)])]),
            'configuration' => config(['nfl.predictions.home_field_advantage' => 999]),
        };
        if (in_array($change, ['output', 'input_hash', 'oversized_input'], true)) {
            // Refuse corruption on a first read as well, without relying on the previous frame's hash.
            expect(fn () => $source->capture($fixture['game']->id, $capacity))->toThrow(RuntimeException::class);
        }
        $checks = new PredictionPersistenceChecks(DB::connection());
        expect(fn () => $checks->transaction(fn (int $depth) => $source->lockAndWatch($frame, $capacity, $checks, $depth)))
            ->toThrow(RuntimeException::class);
        expect(ShadowModelOutput::query()->count())->toBe(0);
    } finally {
        $capacity->release();
    }
})->with(['release', 'withdrawal', 'kickoff', 'output', 'input_hash', 'oversized_input', 'configuration']);

it('rolls back same-transaction source rewrites after canonical shadow baseline admission', function () {
    $fixture = nflPrivateShadowBaselineFixture();
    $capacity = new NflShadowCapacity;
    $capacity->claim();
    try {
        $source = app(NflShadowBaselineSource::class);
        $frame = $source->capture($fixture['game']->id, $capacity);
        $checks = new PredictionPersistenceChecks(DB::connection());
        expect(fn () => $checks->transaction(function (int $depth) use ($source, $frame, $capacity, $checks): void {
            $source->lockAndWatch($frame, $capacity, $checks, $depth);
            DB::table('calculation_releases')->where('id', $frame['release_id'])->update(['status' => 'invalidated']);
        }))->toThrow(RuntimeException::class);
        expect(DB::table('calculation_releases')->where('id', $frame['release_id'])->value('status'))->toBe('approved');
    } finally {
        $capacity->release();
    }
});

it('rolls back late private evidence when kickoff passes after canonical source admission', function (string $phase) {
    $fixture = nflPrivateShadowBaselineFixture();
    $capacity = new NflShadowCapacity;
    $capacity->claim();
    $before = ModelRun::query()->count();
    $connection = DB::connection();
    $dispatcher = $connection->getEventDispatcher();
    $owned = clone $dispatcher;
    $connection->setEventDispatcher($owned);
    $armed = false;
    try {
        $source = app(NflShadowBaselineSource::class);
        $frame = $source->capture($fixture['game']->id, $capacity);
        $deadline = CarbonImmutable::parse($frame['game_start_at_utc']);
        $owned->listen(TransactionCommitting::class, function ($event) use ($connection, $phase, $deadline, &$armed): void {
            if ($event->connection === $connection && $phase === 'committing_listener' && $armed) {
                $this->travelTo($deadline);
            }
        });
        $checks = new PredictionPersistenceChecks($connection);
        expect(function () use ($source, $frame, $capacity, $checks, $phase, $deadline, &$armed): void {
            if ($phase === 'outer_commit') {
                DB::beginTransaction();
            }
            $checks->transaction(function (int $depth) use ($source, $frame, $capacity, $checks, $phase, $deadline, &$armed): void {
                $source->lockAndWatch($frame, $capacity, $checks, $depth);
                // A later callback cannot relax the source's already-declared kickoff cutoff.
                $checks->mustCommitBefore($deadline->addHour());
                app(ModelRunRecorder::class)->create(sport: 'nfl', runType: 'shadow_inference', modelVersion: 'late-private-control',
                    featureVersion: 'nfl-pregame-ml-v3', blendVersion: 'private-shadow-control', status: 'completed');
                $armed = true;
                if ($phase === 'body') {
                    $this->travelTo($deadline);
                }
            });
            if ($phase === 'outer_commit') {
                $this->travelTo($deadline);
                DB::commit();
            }
        })->toThrow(RuntimeException::class, 'deadline reached');
        expect(ModelRun::query()->count())->toBe($before)
            ->and($connection->getPdo()->inTransaction())->toBeFalse()
            ->and($connection->transactionLevel())->toBe(0);
    } finally {
        $this->travelBack();
        $connection->setEventDispatcher($dispatcher);
        $capacity->release();
    }
})->with(['body', 'committing_listener', 'outer_commit']);

function nflPrivateCollectorFixture(?Closure $duringInference = null, array $outputOverrides = []): array
{
    $fixture = nflPrivateShadowBaselineFixture();
    $collectorClass = NflPrivateShadowCollector::class;
    $training = app(ModelRunRecorder::class)->create(sport: 'nfl', runType: 'training', modelVersion: 'synthetic-private-model',
        featureVersion: 'nfl-pregame-ml-v3', blendVersion: 'synthetic-private', status: 'completed',
        metadata: ['python_model_run_id' => (string) Str::uuid()]);
    $artifact = ModelArtifact::query()->create(['sport' => 'nfl', 'training_run_id' => $training->id,
        'market_type' => 'multi_market', 'model_type' => 'nfl_tabular_bundle', 'model_version' => 'synthetic-private-model',
        'feature_version' => 'nfl-pregame-ml-v3', 'dataset_hash' => hash('sha256', 'synthetic-private-dataset'),
        'artifact_hash' => hash('sha256', 'synthetic-private-artifact'), 'artifact_path' => '/inert-private-artifact', 'status' => 'promotion_eligible']);
    config(['nfl_ml.private_shadow.enabled' => true, 'nfl_ml.private_shadow.artifact_id' => $artifact->id,
        'nfl_ml.private_shadow.producer_sha256' => $collectorClass::producerHash(),
        'nfl_ml.process.command' => ['/inert-owned-fixture/python', '-m', 'picksports_nfl_ml']]);
    $release = Mockery::mock(OwnedMlRuntimeRelease::class);
    $release->shouldReceive('admission')->with('/inert-owned-fixture/python')->andReturn(['selection' => []]);
    app()->instance(OwnedMlRuntimeRelease::class, $release);
    $features = ['feature_home_elo' => 1532, 'feature_away_elo' => 1470, 'feature_elo_diff' => 62,
        'feature_market_home_spread' => null, 'feature_market_total' => null,
        'feature_model_predicted_spread' => 3.2, 'feature_model_predicted_total' => 43.5, 'feature_model_win_probability' => 0.58];
    $calculator = Mockery::mock(GeneratePredictionFromHistoricalElo::class);
    $calculator->shouldReceive('previewTrainingInputs')->once()->andReturnUsing(function () use ($features): array {
        return ['historical_profile' => 'full-historical', 'feature_version' => 'nfl-pregame-ml-v3', 'model_version' => 'synthetic-profile-v1',
            'profile_configuration_hash' => app(NflPredictionProfileConfigurator::class)->withProfile('full-historical', fn () => app(ModelRunRecorder::class)->configHash('nfl')),
            'tabular_features' => $features, 'outputs' => ['win_probability' => 0.58, 'predicted_spread' => 3.2, 'predicted_total' => 43.5],
            'model_metadata' => ['qb_form' => []]];
    });
    app()->instance(GeneratePredictionFromHistoricalElo::class, $calculator);
    $root = sys_get_temp_dir().'/nfl-private-collector-'.Str::uuid();
    mkdir($root, 0700);
    $schema = config('nfl_ml.weekly_training.schema_path');
    file_put_contents($root.'/feature_schema.json', json_encode(Yaml::parseFile($schema, Yaml::PARSE_OBJECT_FOR_MAP), JSON_THROW_ON_ERROR));
    file_put_contents($root.'/manifest.json', json_encode(['artifact_id' => $artifact->id, 'model_run_id' => data_get($training->metadata, 'python_model_run_id'),
        'dataset_hash' => $artifact->dataset_hash, 'feature_schema_version' => 'nfl-pregame-ml-v3',
        'source_hash' => app(RemoteTrainingPreparation::class)->sourceHash('nfl', base_path('ml/nfl'))], JSON_THROW_ON_ERROR));
    // Inert transport/execution fixture only. Actual archive, envelope and scientific execution have separate native/runtime controls.
    $registry = Mockery::mock(ModelArtifactRegistry::class);
    $registry->shouldReceive('materializeArtifact')->once()->andReturnUsing(function () use ($root): string {
        expect(DB::connection()->transactionLevel())->toBe(0);

        return $root.'/inert-bundle';
    });
    app()->instance(ModelArtifactRegistry::class, $registry);
    $bundles = Mockery::mock(NflTabularModelBundle::class);
    $bundles->shouldReceive('extractAndVerify')->once()->andReturn($root);
    app()->instance(NflTabularModelBundle::class, $bundles);
    $inference = Mockery::mock(NflTabularModelInferenceService::class);
    $inference->shouldReceive('predict')->once()->andReturnUsing(function ($current, $input, $capacity) use ($artifact, $training, $features, $duringInference, $fixture, $outputOverrides): array {
        expect(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse()
            ->and($input)->toBe($features);
        $capacity->assertExecutionAllowed();
        if ($duringInference !== null) {
            $duringInference($fixture, $artifact);
        }

        return ['home_win_probability' => 0.614, 'expected_home_margin' => 3.8, 'expected_total' => 44.7,
            'home_cover_probability' => null, 'over_probability' => null, 'uncertainty' => 0.08,
            'artifact_id' => $artifact->id, 'dataset_hash' => $artifact->dataset_hash,
            'model_run_id' => data_get($training->metadata, 'python_model_run_id'), 'feature_hash' => hash('sha256', json_encode($features)), ...$outputOverrides];
    });
    app()->instance(NflTabularModelInferenceService::class, $inference);

    return [...$fixture, 'artifact' => $artifact, 'root' => $root, 'features' => $features];
}

it('collects one immutable private cohort without renewing clocks or changing the public baseline', function (bool $sharedMetadata) {
    config(['snapshot-storage.share_metadata' => $sharedMetadata, 'snapshot-storage.sports' => ['nfl'], 'snapshot-storage.minimum_json_bytes' => 1]);
    $fixture = nflPrivateCollectorFixture();
    $legacyCount = Prediction::query()->count();
    $publicationCount = CanonicalPrediction::query()->count();
    try {
        $collector = app(NflPrivateShadowCollector::class);
        $result = $collector->collect($fixture['game']->id);
        expect($result['status'])->toBe('recorded')->and($result['output_ids'])->toHaveCount(2);
        $snapshot = PredictionFeatureSnapshot::query()->findOrFail($result['snapshot_id']);
        $before = $snapshot->getRawOriginal();
        expect($snapshot->prediction_table)->toBe('nfl_games')->and($snapshot->pregame_safe)->toBeTrue()
            ->and($snapshot->availability_status)->toBe('observed_pregame')
            ->and($snapshot->outputs['win_probability'])->toBe(0.58)
            ->and(data_get($snapshot->model_metadata, 'shadow_inference.baseline_outputs.win_probability'))->toBe(0.65);
        $this->travel(1)->minutes();
        $retained = $collector->collect($fixture['game']->id);
        expect($retained['status'])->toBe('retained')->and($retained['snapshot_id'])->toBe($result['snapshot_id'])
            ->and($snapshot->fresh()->getRawOriginal())->toBe($before)
            ->and(Prediction::query()->count())->toBe($legacyCount)
            ->and(CanonicalPrediction::query()->count())->toBe($publicationCount);
        $this->artisan('sports:record-shadow-bet-decisions', ['--sport' => 'nfl', '--artifact' => $fixture['artifact']->id])->assertSuccessful();
        expect(BetDecision::query()->where('model_artifact_id', $fixture['artifact']->id)->count())->toBe(2);
        $output = ShadowModelOutput::query()->findOrFail($result['output_ids'][0]);
        expect(fn () => $output->update(['challenger_output' => 99]))->toThrow(LogicException::class, 'immutable');
        $decisions = BetDecision::query()->where('model_artifact_id', $fixture['artifact']->id)->get();
        expect($decisions)->toHaveCount(2);
        foreach ($decisions as $decision) {
            expect($decision->is_bet)->toBeFalse()->and($decision->is_public)->toBeFalse()
                ->and($decision->is_tracking_only)->toBeTrue()->and($decision->pregame_safe)->toBeTrue()
                ->and($decision->edge)->toBeNull();
            if ($decision->market_type === 'spread') {
                expect($decision->model_probability)->toBeNull();
            }
            expect(fn () => $decision->update(['is_bet' => true]))->toThrow(LogicException::class, 'immutable');
        }
        $fixture['game']->update(['status' => 'STATUS_FINAL', 'home_score' => 24, 'away_score' => 17]);
        $exported = app(TrustedSnapshotDataset::class)->rows('nfl', season: 2026, historicalProfile: 'full-historical', featureVersion: 'nfl-pregame-ml-v3')->sole();
        foreach ($fixture['features'] as $key => $value) {
            expect($exported[$key])->toEqual($value);
        }
        expect(collect(array_keys($exported))->contains(fn ($key) => str_starts_with($key, 'feature_feature_')))->toBeFalse();
        $this->travel(9)->hours();
        $this->artisan('sports:settle-bet-decisions', ['--sport' => 'nfl'])->assertSuccessful();
        $evidence = app(LiveShadowEvidenceEvaluator::class)->evaluate($fixture['artifact'], ['win_probability', 'spread']);
        expect($evidence['passed'])->toBeFalse();
        foreach ($evidence['markets'] as $market) {
            expect($market['live_pregame_safe_observations'])->toBe(1)
                ->and($market['settled_pregame_safe_decisions'])->toBe(1)
                ->and($market['minimum_live_pregame_safe_observations'])->toBe(25)
                ->and($market['minimum_settled_pregame_safe_decisions'])->toBe(10);
        }
    } finally {
        $this->travelBack();
        File::deleteDirectory($fixture['root']);
    }
})->with([false, true]);

it('never lets generic fallback invent missing private directions', function (string $case) {
    $fixture = nflPrivateCollectorFixture(outputOverrides: $case === 'tie' ? ['home_win_probability' => 0.5, 'expected_home_margin' => 3.0] : []);
    if ($case === 'stale_quotes') {
        config(['nfl_research.market_freshness_minutes' => 1]);
    }
    try {
        $result = app(NflPrivateShadowCollector::class)->collect($fixture['game']->id);
        expect($result['decisions'])->toBe(0)->and($result['output_ids'])->toHaveCount(2);
        foreach ($result['decision_status'] as $status) {
            expect($status)->toBe($case === 'tie' ? 'projection_tie' : 'fresh_paired_quote_missing');
        }
        $this->artisan('sports:record-shadow-bet-decisions', ['--sport' => 'nfl', '--artifact' => $fixture['artifact']->id])->assertSuccessful();
        expect(BetDecision::query()->where('model_artifact_id', $fixture['artifact']->id)->count())->toBe(0);
    } finally {
        File::deleteDirectory($fixture['root']);
    }
})->with(['tie', 'stale_quotes']);

it('refuses changed private inference sources without leaving a partial cohort', function (string $case) {
    $fixture = nflPrivateCollectorFixture(function ($fixture, $artifact) use ($case): void {
        match ($case) {
            'artifact' => DB::table('model_artifacts')->where('id', $artifact->id)->update(['artifact_hash' => str_repeat('b', 64)]),
            'kickoff' => DB::table('sport_events')->where('id', $fixture['event']->id)->update(['starts_at' => now()->subMinute()]),
            'disabled' => config(['nfl_ml.private_shadow.enabled' => false]),
        };
    });
    $counts = [PredictionFeatureSnapshot::query()->count(), ShadowModelOutput::query()->count(), BetDecision::query()->count()];
    try {
        expect(fn () => app(NflPrivateShadowCollector::class)->collect($fixture['game']->id))->toThrow(RuntimeException::class);
        expect([PredictionFeatureSnapshot::query()->count(), ShadowModelOutput::query()->count(), BetDecision::query()->count()])->toBe($counts)
            ->and(DB::table(NflShadowCapacity::TABLE)->value('owner_token'))->toBeNull();
    } finally {
        File::deleteDirectory($fixture['root']);
    }
})->with(['artifact', 'kickoff', 'disabled']);

it('rolls back the complete private cohort and deferred effects if a creating callback changes a decision', function () {
    $fixture = nflPrivateCollectorFixture();
    $counts = [PredictionFeatureSnapshot::query()->count(), ShadowModelOutput::query()->count(), BetDecision::query()->count(), ModelRun::query()->count()];
    $dispatcher = BetDecision::getEventDispatcher();
    BetDecision::setEventDispatcher(clone $dispatcher);
    $effects = 0;
    BetDecision::creating(function (BetDecision $decision) use (&$effects): void {
        if (data_get($decision->explanation, 'authority') === NflPrivateShadowCollector::VERSION) {
            DB::connection()->afterCommit(function () use (&$effects): void {
                $effects++;
            });
            $decision->is_bet = true;
        }
    });
    try {
        expect(fn () => app(NflPrivateShadowCollector::class)->collect($fixture['game']->id))->toThrow(RuntimeException::class);
        expect([PredictionFeatureSnapshot::query()->count(), ShadowModelOutput::query()->count(), BetDecision::query()->count(), ModelRun::query()->count()])->toBe($counts)
            ->and($effects)->toBe(0)->and(DB::table(NflShadowCapacity::TABLE)->value('owner_token'))->toBeNull();
    } finally {
        BetDecision::setEventDispatcher($dispatcher);
        File::deleteDirectory($fixture['root']);
    }
});

it('operates private collection through the bounded command and skips retained games in slate selection', function () {
    // Imported canonical identities are independent of sport-specific game identities.
    Game::factory()->create(['id' => 900000, 'home_team_id' => Team::factory()->create()->id, 'away_team_id' => Team::factory()->create()->id, 'season' => 2020, 'game_date' => '2020-01-01', 'status' => 'STATUS_FINAL']);
    $fixture = nflPrivateCollectorFixture();
    expect($fixture['canonical']->id)->not->toBe($fixture['game']->id);
    try {
        $this->artisan('nfl:collect-private-shadow', ['--game' => $fixture['game']->id])->expectsOutputToContain('"recorded":1')->assertSuccessful();
        // Additional publications need no inference merely to inspect the next bounded slate batch.
        $later = [];
        for ($index = 0; $index < 4; $index++) {
            $later[] = nflPrivateShadowBaselineFixture()['game']->id;
        }
        $before = [PredictionFeatureSnapshot::query()->count(), ShadowModelOutput::query()->count(), BetDecision::query()->count()];
        config(['nfl_ml.private_shadow.enabled' => false]);
        Artisan::call('nfl:collect-private-shadow', ['--inspect' => true, '--limit' => 3]);
        $inspection = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        expect($inspection['status'])->toBe('inspection_only')->and($inspection['game_ids'])->toBe(array_slice($later, 0, 3))
            ->and($inspection['source_admission'])->toBe('required_by_collector')
            ->and([PredictionFeatureSnapshot::query()->count(), ShadowModelOutput::query()->count(), BetDecision::query()->count()])->toBe($before);
    } finally {
        File::deleteDirectory($fixture['root']);
    }
});

it('binds fresh canonical tabular features to the exact market payload without publishing or supplementing private observations', function () {
    $this->travelTo(Carbon::parse('2026-12-03T16:00:00Z'));
    config(['nfl_ml.training_capture.enabled' => false]);
    $fixture = nflCanonicalMarketFixture();
    $start = $fixture['event']->starts_at->copy()->utc();
    $fixture['game']->update(['game_date' => $start->toDateString(), 'game_time' => $start->format('H:i:s')]);
    recordNflMarketSnapshot($fixture);
    $game = $fixture['game']->fresh();
    $capture = app(NflTabularInputCapture::class)->captureForCanonical($game);
    $private = app(NflTabularInputCapture::class)->captureForShadow($game);
    expect($capture['status'])->toBe('captured')->and($capture['features'])->toHaveKey('feature_model_win_probability')
        ->and(data_get($capture, 'canonical_market_binding.payload_sha256'))->toBe(app(CanonicalPayloadHasher::class)->hash($game->odds_data))
        ->and($private['features'])->toBe($capture['features'])->and($private)->not->toHaveKey('canonical_market_binding')
        ->and(CanonicalPrediction::query()->count())->toBe(0)->and(PredictionFeatureSnapshot::query()->count())->toBe(0)
        ->and(ShadowModelOutput::query()->count())->toBe(0);
    $payload = $capture;
    unset($payload['content_hash']);
    expect(app(CanonicalPayloadHasher::class)->hash($payload))->toBe($capture['content_hash']);
    $this->travelBack();
});

it('refuses a canonical tabular preview that rewrites its market payload instead of claiming the old source', function () {
    $fixture = nflCanonicalMarketFixture();
    $start = $fixture['event']->starts_at->copy()->utc();
    $fixture['game']->update(['game_date' => $start->toDateString(), 'game_time' => $start->format('H:i:s')]);
    recordNflMarketSnapshot($fixture);
    $game = $fixture['game']->fresh();
    $original = $game->getRawOriginal('odds_data');
    $preview = app(GeneratePredictionFromHistoricalElo::class)->previewTrainingInputs($game);
    $calculator = Mockery::mock(GeneratePredictionFromHistoricalElo::class);
    $calculator->shouldReceive('previewTrainingInputs')->once()->andReturnUsing(function ($copy) use ($preview) {
        $odds = $copy->odds_data;
        $odds['synthetic_control_mutation'] = true;
        $copy->odds_data = $odds;

        return $preview;
    });
    app()->instance(GeneratePredictionFromHistoricalElo::class, $calculator);
    $capture = app(NflTabularInputCapture::class)->captureForCanonical($game);
    expect($capture['status'])->toBe('unavailable')->and($capture['reason'])->toBe('capture_context_changed')
        ->and($game->getRawOriginal('odds_data'))->toBe($original)->and($game->fresh()->getRawOriginal('odds_data'))->toBe($original)
        ->and(CanonicalPrediction::query()->count())->toBe(0)->and(PredictionFeatureSnapshot::query()->count())->toBe(0);
});

it('refuses an oversized canonical market payload before invoking the feature calculator', function () {
    $fixture = nflCanonicalMarketFixture();
    $start = $fixture['event']->starts_at->copy()->utc();
    $fixture['game']->update(['game_date' => $start->toDateString(), 'game_time' => $start->format('H:i:s')]);
    $game = $fixture['game']->fresh();
    $game->setRawAttributes([...$game->getAttributes(), 'odds_data' => '{"synthetic":"'.str_repeat('x', 2097152).'"}'], true);
    $calculator = Mockery::mock(GeneratePredictionFromHistoricalElo::class);
    $calculator->shouldNotReceive('previewTrainingInputs');
    app()->instance(GeneratePredictionFromHistoricalElo::class, $calculator);
    expect(app(NflTabularInputCapture::class)->captureForCanonical($game)['status'])->toBe('unavailable')
        ->and(CanonicalPrediction::query()->count())->toBe(0);
});

it('admits only an intact original fractional training clock in private baseline verification', function () {
    $this->travelTo(Carbon::parse('2026-12-06T18:20:16.123456-06:00'));
    $fixture = nflPrivateShadowBaselineFixture(fractionalTraining: true);
    $input = $fixture['canonical']->calculationRun->inputSnapshot->fresh();
    expect(data_get($input->inputs, 'nfl_snapshot_clock.latest_source_available_at_utc'))->toBe('2026-12-07T00:20:16.123456Z');
    $original = $input->getAttributes();
    $capacity = new NflShadowCapacity;
    expect($capacity->claim())->toBeTrue();
    try {
        $source = app(NflShadowBaselineSource::class);
        expect($source->capture($fixture['game']->id, $capacity)['input_content_hash'])->toBe($input->content_hash);
        expect($input->fresh()->getAttributes())->toBe($original);
        // Synthetic malformed overlay must never gain authority through precision recovery.
        $payload = $input->inputs;
        $payload['nfl_snapshot_clock']['latest_source_available_at_utc'] = '2026-12-07T00:20:16.123457Z';
        DB::table('event_input_snapshots')->where('id', $input->id)->update(['inputs' => json_encode($payload, JSON_THROW_ON_ERROR)]);
        expect(fn () => $source->capture($fixture['game']->id, $capacity))->toThrow(RuntimeException::class);
        expect(ShadowModelOutput::count())->toBe(0);
    } finally {
        $capacity->release();
    }
});
