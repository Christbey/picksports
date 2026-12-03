<?php

use App\Application\Predictions\Data\CalculationReleaseData;
use App\Application\Predictions\Data\EventInputSnapshotData;
use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Services\NFL\Predictions\NflCalculationReleaseDefinition;
use App\Services\NFL\Predictions\NflCalculationReleaseRegistrar;
use App\Services\NFL\Predictions\NflCalculator;
use App\Services\NFL\Predictions\NflFullModelReleaseDefinition;
use App\Services\NFL\Predictions\NflInputSnapshotBuilder;
use App\Services\NFL\Predictions\NflRecommendationInputBuilder;
use App\Services\NFL\Predictions\NflTabularCanonicalForecast;
use App\Services\NFL\Predictions\NflTabularReleaseDefinition;
use App\Services\Predictions\CalculationReleaseManager;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Predictions\CanonicalRulesReleaseRegistrar;
use App\Services\Predictions\ModelRunRecorder;
use Carbon\CarbonImmutable;

function canonicalTabularProjectionFixture(array $markets = ['win_probability', 'spread'], ?Closure $change = null): array
{
    $hashes = new CanonicalPayloadHasher;
    $binding = ['version' => NflTabularCanonicalForecast::VERSION, 'markets' => $markets,
        'feature_version' => 'nfl-pregame-ml-v3', 'model_version' => 'synthetic-nfl-tabular-control',
        'artifact_id' => '00000000-0000-4000-8000-000000000001', 'training_run_id' => '00000000-0000-4000-8000-000000000002',
        'python_model_run_id' => '00000000-0000-4000-8000-000000000003',
        'baseline_release_public_id' => '01m8wq2c000000000000000004', 'feature_schema_public_id' => '01m8wq2c000000000000000001', 'dataset_manifest_public_id' => '01m8wq2c000000000000000002'];
    foreach (['artifact_sha256', 'dataset_sha256', 'schema_hash', 'schema_file_sha256', 'artifact_schema_sha256', 'evaluation_report_sha256', 'ordered_feature_hash', 'package_source_sha256', 'producer_sha256', 'training_config_sha256'] as $name) {
        $binding[$name] = hash('sha256', 'synthetic-'.$name);
    }
    $capture = ['version' => 'nfl-tabular-input-capture-v1', 'status' => 'captured', 'profile' => 'full-historical', 'features' => ['feature_control' => 1.25], 'feature_version' => $binding['feature_version'],
        'canonical_market_binding' => ['version' => 'nfl-canonical-market-binding-v1', 'payload_sha256' => hash('sha256', 'synthetic-odds-payload')],
        'schema_sha256' => $binding['schema_file_sha256'], 'source_hash' => $binding['package_source_sha256'],
        'game_context' => ['game_id' => 11, 'home_team_id' => 21, 'away_team_id' => 22, 'season' => 2026, 'season_type' => '2'], 'observed_at_utc' => '2026-12-03T16:00:00.000000Z',
        'game_start_at_utc' => '2026-12-04T01:15:00.000000Z'];
    $capture['content_hash'] = $hashes->hash($capture);
    $frozen = ['version' => NflTabularCanonicalForecast::VERSION, 'binding_sha256' => $hashes->hash($binding),
        'capture' => $capture, 'inferred_at_utc' => '2026-12-03T16:00:01.000000Z',
        'inference' => ['artifact_id' => $binding['artifact_id'], 'model_run_id' => $binding['python_model_run_id'],
            'dataset_hash' => $binding['dataset_sha256'], 'feature_hash' => hash('sha256', 'synthetic-python-feature-contract'),
            'home_win_probability' => 0.656049, 'expected_home_margin' => 2.7138, 'expected_total' => 99.0]];
    $state = ['binding' => $binding, 'frozen' => $frozen, 'type' => 'hybrid', 'source' => NflTabularCanonicalForecast::SOURCE,
        'captured' => '2026-12-03T16:00:02.000000Z', 'cutoff' => '2026-12-04T01:15:00.000000Z'];
    if ($change !== null) {
        $change($state);
    }
    $configuration = ['forecast' => ['source' => $state['source'], 'tabular' => $state['binding']]];
    $release = new CalculationReleaseData('01m8wq2c000000000000000003', 'nfl', 'pregame', NflTabularCanonicalForecast::CALCULATOR,
        $state['type'], NflTabularCanonicalForecast::SEMANTIC_VERSION, 'synthetic-code', $hashes->hash($configuration), 'nfl-pregame-v3', $configuration);
    $snapshot = new EventInputSnapshotData('nfl-pregame-v3', ['event' => ['game_id' => 11, 'season' => 2026, 'season_type' => '2'], 'home' => ['team_id' => 21], 'away' => ['team_id' => 22],
        'recommendation_context' => ['version' => NflRecommendationInputBuilder::VERSION,
            'market_input_payload_hash' => hash('sha256', 'synthetic-odds-payload'), 'numeric_contract' => NflRecommendationInputBuilder::NUMERIC_CONTRACT, 'model_version' => 'baseline-control',
            'outputs' => ['win_probability' => 0.48, 'predicted_spread' => -0.5, 'predicted_total' => 44.5, 'confidence_score' => 77.0]],
        'pregame_market' => ['model_input_payload_hash' => hash('sha256', 'synthetic-odds-payload')], 'tabular_forecast' => $state['frozen']], CarbonImmutable::parse($state['captured']), CarbonImmutable::parse($state['cutoff']),
        CarbonImmutable::parse('2026-12-03T16:00:00.000000Z'), pregameSafetyStatus: 'verified');

    return [$snapshot, $release];
}

it('uses the frozen challenger for selected markets with home-line sign and complementary winner probabilities', function () {
    [$snapshot, $release] = canonicalTabularProjectionFixture();
    $output = (new NflCalculator)->calculate($snapshot, $release);
    $markets = [];
    foreach ($output->markets as $market) {
        $markets[$market->marketType.':'.$market->selection] = $market;
    }
    expect($markets['moneyline:home']->probability)->toBe(0.656049)
        ->and($markets['moneyline:home']->probability + $markets['moneyline:away']->probability)->toBe(1.0)
        ->and($markets['spread:home']->projectedLine)->toBe(-2.7138)
        ->and($markets['total:combined']->projectedLine)->toBe(44.5)
        ->and($markets['moneyline:home']->confidenceScore)->toBeNull()
        ->and($markets['spread:home']->confidenceScore)->toBeNull()
        ->and($markets['total:combined']->confidenceScore)->toBe(77.0)
        ->and($output->metadata['market_provenance']['total']['source'])->toBe(NflFullModelReleaseDefinition::FORECAST_SOURCE)
        ->and($output->metadata['forecast_model_version'])->toBe('synthetic-nfl-tabular-control');
});

it('preserves unselected baseline markets', function (array $selected, float $probability, float $line) {
    [$snapshot, $release] = canonicalTabularProjectionFixture($selected);
    $output = (new NflCalculator)->calculate($snapshot, $release);
    expect($output->markets[0]->probability)->toBe($probability)->and($output->markets[2]->projectedLine)->toBe($line)
        ->and($output->markets[3]->projectedLine)->toBe(44.5);
})->with([[['spread'], 0.48, -2.7138], [['win_probability'], 0.656049, 0.5]]);

it('refuses unsupported market shapes rather than falling back or selecting totals', function (array $markets) {
    [$snapshot, $release] = canonicalTabularProjectionFixture($markets);
    expect(fn () => (new NflCalculator)->calculate($snapshot, $release))->toThrow(PredictionLifecycleException::class);
})->with([[[]], [['total']], [['spread', 'spread']], [[['nested']]]]);

it('refuses mismatched identity, unsafe chronology and invalid outputs without changing baseline inputs', function (string $case) {
    [$snapshot, $release] = canonicalTabularProjectionFixture(change: function (&$state) use ($case) {
        match ($case) {
            'rules-label' => $state['type'] = 'rules',
            'binding' => $state['frozen']['binding_sha256'] = str_repeat('a', 64),
            'capture' => $state['frozen']['capture']['game_context']['game_id'] = 12,
            'artifact' => $state['frozen']['inference']['artifact_id'] = '00000000-0000-4000-8000-000000000099',
            'future-inference' => $state['frozen']['inferred_at_utc'] = '2026-12-03T16:00:03.000000Z',
            'late' => $state['captured'] = '2026-12-04T01:15:00.000000Z',
            'probability' => $state['frozen']['inference']['home_win_probability'] = 1.01,
            'numeric-string' => $state['frozen']['inference']['expected_home_margin'] = '2.7138',
            'nonfinite' => $state['frozen']['inference']['expected_home_margin'] = INF,
            'impossible-margin' => $state['frozen']['inference']['expected_home_margin'] = 50.0,
        };
    });
    $before = $snapshot->inputs;
    expect(fn () => (new NflCalculator)->calculate($snapshot, $release))->toThrow(PredictionLifecycleException::class);
    expect($snapshot->inputs)->toBe($before);
})->with(['rules-label', 'binding', 'capture', 'artifact', 'future-inference', 'late', 'probability', 'numeric-string', 'nonfinite', 'impossible-margin']);

it('preserves the original full-model calculation when the release has its existing forecast source', function () {
    [$snapshot, $release] = canonicalTabularProjectionFixture(change: function (&$state) {
        $state['source'] = NflFullModelReleaseDefinition::FORECAST_SOURCE;
    });
    $output = (new NflCalculator)->calculate($snapshot, $release);
    expect($output->markets[0]->probability)->toBe(0.48)->and($output->markets[2]->projectedLine)->toBe(0.5)
        ->and($output->markets[3]->projectedLine)->toBe(44.5)->and($output->metadata['forecast_model_version'])->toBe('baseline-control');
});

it('does not accept a self-consistent capture from the wrong teams, season or feature representation', function (string $case) {
    [$snapshot, $release] = canonicalTabularProjectionFixture(change: function (&$state) use ($case) {
        match ($case) {
            'team' => $state['frozen']['capture']['game_context']['home_team_id'] = 99,
            'season' => $state['frozen']['capture']['game_context']['season'] = 2025,
            'profile' => $state['frozen']['capture']['profile'] = 'different-profile',
            'feature-string' => $state['frozen']['capture']['features']['feature_control'] = '1.25',
            'features-absent' => $state['frozen']['capture']['features'] = [],
            'market-payload' => $state['frozen']['capture']['canonical_market_binding']['payload_sha256'] = hash('sha256', 'different-market'),
            'old-unbound-capture' => $state['frozen']['capture']['canonical_market_binding'] = null,
        };
        unset($state['frozen']['capture']['content_hash']);
        $state['frozen']['capture']['content_hash'] = (new CanonicalPayloadHasher)->hash($state['frozen']['capture']);
    });
    expect(fn () => (new NflCalculator)->calculate($snapshot, $release))->toThrow(PredictionLifecycleException::class);
})->with(['team', 'season', 'profile', 'feature-string', 'features-absent', 'market-payload', 'old-unbound-capture']);

it('declares an explicit hybrid definition with one bound primary component per market', function (array $selected, array $expectedTypes) {
    [, $release] = canonicalTabularProjectionFixture($selected);
    $baseline = ['forecast' => ['source' => NflFullModelReleaseDefinition::FORECAST_SOURCE], 'synthetic_baseline_setting' => 2.5];
    $definition = new NflTabularReleaseDefinition($release->configuration['forecast']['tabular'], $baseline);
    $configuration = $definition->configuration();
    $specs = $definition->componentSpecifications();
    expect($definition->releaseType())->toBe('hybrid')->and($definition->semanticVersion())->toBe('1.4.0')
        ->and($definition->calculatorName())->toBe(NflTabularCanonicalForecast::CALCULATOR)
        ->and($definition->inputSchemaVersion())->toBe('nfl-pregame-v3')
        ->and(array_column($specs, 'market_type'))->toBe(['win_probability', 'spread', 'total'])
        ->and(array_column($specs, 'component_type'))->toBe($expectedTypes)
        ->and($specs[2]['model_artifact_id'])->toBeNull()
        ->and($configuration['forecast']['baseline']['configuration_sha256'])->toBe((new CanonicalPayloadHasher)->hash($baseline))
        ->and($configuration['synthetic_baseline_setting'])->toBe(2.5);
    foreach ($specs as $spec) {
        expect($spec['role'])->toBe('primary')->and($spec['weight'])->toBe(1.0);
    }
})->with([[['win_probability', 'spread'], ['ml', 'ml', 'rules']], [['win_probability'], ['ml', 'rules', 'rules']], [['spread'], ['rules', 'ml', 'rules']]]);

it('refuses an implicit rules baseline for a hybrid definition', function () {
    [, $release] = canonicalTabularProjectionFixture();
    expect(fn () => new NflTabularReleaseDefinition($release->configuration['forecast']['tabular'], ['elo' => ['default' => 1500]]))
        ->toThrow(PredictionLifecycleException::class, 'explicit frozen full-model baseline');
});

it('does not let the generic rules registrar relabel an explicit hybrid definition', function () {
    [, $release] = canonicalTabularProjectionFixture();
    $definition = new NflTabularReleaseDefinition($release->configuration['forecast']['tabular'], ['forecast' => ['source' => NflFullModelReleaseDefinition::FORECAST_SOURCE]]);
    $manager = Mockery::mock(CalculationReleaseManager::class);
    $manager->shouldNotReceive('approve');
    $recorder = Mockery::mock(ModelRunRecorder::class);
    $recorder->shouldNotReceive('codeVersion');
    $registrar = new CanonicalRulesReleaseRegistrar(new CanonicalPayloadHasher, $manager, $recorder);
    try {
        expect(fn () => $registrar->register($definition, NflCalculator::class, NflInputSnapshotBuilder::class))
            ->toThrow(PredictionLifecycleException::class, 'cannot relabel');
    } finally {
        Mockery::close();
    }
});

it('refuses a tabular version bump through the unbound NFL rules registration entry point', function (string $version) {
    $rules = Mockery::mock(CanonicalRulesReleaseRegistrar::class);
    $rules->shouldNotReceive('register');
    $registrar = new NflCalculationReleaseRegistrar(new NflCalculationReleaseDefinition, $rules);
    try {
        expect(fn () => $registrar->register($version))->toThrow(PredictionLifecycleException::class, 'explicit bound hybrid registration');
    } finally {
        Mockery::close();
    }
})->with(['1.4.0', '1.4.1', '1.4.01', 'v1.4.0']);

it('replays the explicit hybrid definition through the actual pure calculator and preserves baseline provenance', function () {
    [$snapshot, $original] = canonicalTabularProjectionFixture(['spread']);
    $definition = new NflTabularReleaseDefinition($original->configuration['forecast']['tabular'], ['forecast' => ['source' => NflFullModelReleaseDefinition::FORECAST_SOURCE]]);
    $configuration = $definition->configuration();
    $release = new CalculationReleaseData($original->publicId, $definition->sport(), 'pregame', $definition->calculatorName(),
        $definition->releaseType(), $definition->semanticVersion(), $original->codeRevision, (new CanonicalPayloadHasher)->hash($configuration),
        $definition->inputSchemaVersion(), $configuration);
    $output = (new NflCalculator)->calculate($snapshot, $release);
    expect($output->markets[0]->probability)->toBe(0.48)->and($output->markets[2]->projectedLine)->toBe(-2.7138)
        ->and($output->markets[3]->projectedLine)->toBe(44.5)
        ->and($output->metadata['market_provenance']['moneyline']['release_public_id'])->toBe($configuration['forecast']['baseline']['release_public_id'])
        ->and($output->metadata['market_provenance']['spread']['artifact_id'])->toBe($configuration['forecast']['tabular']['artifact_id']);
});

it('replays separately identified patch releases under the same explicit tabular protocol', function (string $version) {
    [$snapshot, $original] = canonicalTabularProjectionFixture(['spread']);
    $definition = new NflTabularReleaseDefinition($original->configuration['forecast']['tabular'], ['forecast' => ['source' => NflFullModelReleaseDefinition::FORECAST_SOURCE]], $version);
    $configuration = $definition->configuration();
    $release = new CalculationReleaseData($original->publicId, 'nfl', 'pregame', $definition->calculatorName(), 'hybrid',
        $definition->semanticVersion(), $original->codeRevision, (new CanonicalPayloadHasher)->hash($configuration), 'nfl-pregame-v3', $configuration);
    $output = (new NflCalculator)->calculate($snapshot, $release);
    expect($release->semanticVersion)->toBe($version)->and($output->markets[2]->projectedLine)->toBe(-2.7138)
        ->and($output->diagnostics['frozen_model_outputs_preserved'])->toBeFalse()
        ->and($output->diagnostics['baseline_markets_preserved'])->toBe(['win_probability', 'total']);
})->with(['1.4.0', '1.4.1']);
