<?php

use App\Actions\WCBB\GeneratePrediction;
use App\Application\Predictions\Data\CalculationReleaseData;
use App\Application\Predictions\Data\EventInputSnapshotData;
use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CalculationRelease;
use App\Models\SportEvent;
use App\Models\WCBB\Game;
use App\Models\WCBB\Team;
use App\Models\WCBB\TeamMetric;
use App\Services\WCBB\Predictions\WcbbCalculationReleaseDefinition;
use App\Services\WCBB\Predictions\WcbbCalculationReleaseRegistrar;
use App\Services\WCBB\Predictions\WcbbCalculator;
use App\Services\WCBB\Predictions\WcbbFullModelReleaseDefinition;
use App\Services\WCBB\Predictions\WcbbInputSnapshotBuilder;
use App\Services\WCBB\Predictions\WcbbPregameInputReadiness;
use App\Services\WCBB\Predictions\WcbbSeasonMetricReleaseDefinition;
use App\Services\WCBB\Predictions\WcbbTeamMetricPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);
beforeEach(fn () => $this->travelTo(CarbonImmutable::parse('2026-11-17T12:00:00Z')));
afterEach(fn () => $this->travelBack());

function metricPolicyFixture(bool $awayMetric = true): array
{
    [$home, $away] = Team::factory()->count(2)->create(['elo_rating' => 1500])->all();
    foreach ([$home, ...($awayMetric ? [$away] : [])] as $team) {
        metricPolicyRow($team);
    }
    $event = SportEvent::factory()->create(['sport' => 'wcbb', 'season' => 2027, 'season_type' => '2',
        'status' => 'STATUS_SCHEDULED', 'starts_at' => now()->addDay(), 'neutral_site' => false]);
    $tip = $event->fresh()->starts_at->utc();
    $game = Game::factory()->create(['sport_event_id' => $event->id, 'home_team_id' => $home->id, 'away_team_id' => $away->id,
        'season' => 2027, 'season_type' => '2', 'status' => 'STATUS_SCHEDULED',
        'game_date' => $tip->toDateString(), 'game_time' => $tip->toTimeString(), 'neutral_site' => false]);

    return [$event, $game, $home, $away];
}

function metricPolicyRow(Team $team): TeamMetric
{
    return TeamMetric::query()->create(['team_id' => $team->id, 'season' => 2027, 'wins' => 3, 'losses' => 2,
        'offensive_efficiency' => 101, 'defensive_efficiency' => 99, 'net_rating' => 2,
        'tempo' => 70, 'calculation_date' => now()->subDay()->toDateString()]);
}

it('keeps historical release configurations and defaults unchanged when the prospective policy is drafted', function (): void {
    $registrar = app(WcbbCalculationReleaseRegistrar::class);
    $beforeConfiguration = config('wcbb');
    $old = [];
    foreach (['1.0.0', '1.1.0', '1.1.1'] as $version) {
        $old[$version] = $registrar->register($version, approve: false)->fresh()->getAttributes();
    }
    $new = $registrar->register('1.2.0', approve: false);
    expect(config('wcbb'))->toBe($beforeConfiguration)
        ->and((new WcbbCalculationReleaseDefinition)->semanticVersion())->toBe('1.0.0')
        ->and((new WcbbFullModelReleaseDefinition)->semanticVersion())->toBe('1.1.0')
        ->and($new->status)->toBe('draft')->and($new->approved_at_utc)->toBeNull()
        ->and($new->configuration['inputs']['team_metric_policy'])->toBe(WcbbTeamMetricPolicy::VERSION)
        ->and($new->configuration['forecast']['configuration']['wcbb.prediction']['team_metric_policy'])->toBe(WcbbTeamMetricPolicy::VERSION);
    foreach ($old as $version => $attributes) {
        expect($registrar->register($version, approve: false)->fresh()->getAttributes())->toBe($attributes);
    }
    expect(fn () => $registrar->register('1.2.1', approve: false))->toThrow(PredictionLifecycleException::class, 'Unsupported');
});

it('replays old stored calculations without new metric admission or current database reads', function (string $version): void {
    $release = CalculationReleaseData::fromModel(app(WcbbCalculationReleaseRegistrar::class)->register($version, approve: false));
    $inputs = ['event' => ['season' => 2027, 'neutral_site' => false],
        'home' => ['elo' => 1500, 'metrics' => null], 'away' => ['elo' => 1500, 'metrics' => null]];
    if ($version !== '1.0.0') {
        $inputs['established_model'] = ['version' => WcbbFullModelReleaseDefinition::FORECAST_SOURCE,
            'model_version' => 'synthetic-stored-v1', 'outputs' => ['predicted_spread' => 2.0, 'predicted_total' => 130.0,
                'win_probability' => 0.55, 'confidence_score' => 60.0]];
    }
    $snapshot = new EventInputSnapshotData($release->inputSchemaVersion, $inputs, now()->toImmutable());
    $connection = DB::connection();
    $dispatcher = $connection->getEventDispatcher();
    $connection->setEventDispatcher(clone $dispatcher);
    $queries = 0;
    $connection->listen(function () use (&$queries): void {
        $queries++;
        throw new RuntimeException('Stored replay may not query current records.');
    });
    try {
        $calculator = app(WcbbCalculator::class);
        $first = $calculator->calculate($snapshot, $release);
        config(['wcbb.prediction' => []]);
        expect($calculator->calculate($snapshot, $release))->toEqual($first)->and($queries)->toBe(0);
    } finally {
        $connection->setEventDispatcher($dispatcher);
    }
})->with(['1.0.0', '1.1.0', '1.1.1']);

it('rejects incomplete or inconsistent prospective release bindings before capture or calculation', function (string $kind): void {
    [$event] = metricPolicyFixture();
    $model = app(WcbbCalculationReleaseRegistrar::class)->register('1.2.0', approve: false);
    $configuration = $model->configuration;
    $version = $model->semantic_version;
    if ($kind === 'missing_marker') {
        unset($configuration['inputs']['team_metric_policy']);
    } elseif ($kind === 'unknown_marker') {
        $configuration['inputs']['team_metric_policy'] = 'unreviewed-v2';
    } elseif ($kind === 'missing_frozen_marker') {
        unset($configuration['forecast']['configuration']['wcbb.prediction']['team_metric_policy']);
    } elseif ($kind === 'fallback_disagreement') {
        $configuration['forecast']['configuration']['wcbb.prediction']['use_previous_season_metrics_fallback'] = ! $configuration['inputs']['use_previous_season_metrics_fallback'];
    } elseif ($kind === 'wrong_version') {
        $version = '1.1.1';
    } else {
        $configuration['forecast']['source'] = 'unreviewed-model';
    }
    $release = new CalculationReleaseData($model->public_id, 'wcbb', 'pregame', $model->calculator_name, 'rules',
        $version, $model->code_revision, $model->configuration_hash, $model->input_schema_version, $configuration);
    $snapshot = new EventInputSnapshotData($release->inputSchemaVersion, [], now()->toImmutable());
    expect(fn () => app(WcbbInputSnapshotBuilder::class)->build($event, $release))->toThrow(PredictionLifecycleException::class);
    expect(fn () => app(WcbbCalculator::class)->calculate($snapshot, $release))->toThrow(PredictionLifecycleException::class);
})->with(['missing_marker', 'unknown_marker', 'missing_frozen_marker', 'fallback_disagreement', 'wrong_version', 'wrong_source']);

it('restores nested policy selection after failure and does not retain future metric choices', function (): void {
    [, $game, $home] = metricPolicyFixture();
    TeamMetric::query()->where('team_id', $home->id)->update(['updated_at' => now()->addDay()]);
    $generator = app(GeneratePrediction::class);
    expect($generator->selectedMetricsForGame($game)['home'])->toBeNull();
    $generator->usingSeasonMetricPolicy(false, function () use ($generator, $game): void {
        $old = $generator->selectedMetricsForGame($game)['home'];
        expect($old)->not->toBeNull();
        try {
            $generator->usingSeasonMetricPolicy(true, function () use ($generator, $game): void {
                expect($generator->selectedMetricsForGame($game)['home'])->toBeNull();
                throw new RuntimeException('Synthetic nested policy failure.');
            });
        } catch (RuntimeException $error) {
            expect($error->getMessage())->toBe('Synthetic nested policy failure.');
        }
        expect($generator->selectedMetricsForGame($game)['home']->id)->toBe($old->id);
    });
    expect($generator->selectedMetricsForGame($game)['home'])->toBeNull();
});

it('rebuilds fresh capture evidence after a failed capture on the same builder', function (): void {
    [$event, , , $away] = metricPolicyFixture(false);
    $release = CalculationReleaseData::fromModel(app(WcbbCalculationReleaseRegistrar::class)->register('1.2.0', approve: false));
    $builder = app(WcbbInputSnapshotBuilder::class);
    expect(fn () => $builder->build($event, $release))->toThrow(PredictionLifecycleException::class, 'away');
    metricPolicyRow($away);
    expect(data_get($builder->build($event, $release)->inputs, 'away.metrics.wins'))->toBe(3);
});

it('uses one capture-local metric world for snapshot and arithmetic then observes new rows in the next capture', function (): void {
    [$event, $game, $home] = metricPolicyFixture();
    $release = CalculationReleaseData::fromModel(app(WcbbCalculationReleaseRegistrar::class)->register('1.2.0', approve: false));
    $generator = new class extends GeneratePrediction
    {
        public ?Closure $beforePreview = null;

        public function preview(Game $game): ?array
        {
            ($this->beforePreview ?? static fn () => null)();

            return parent::preview($game);
        }
    };
    $expected = $generator->preview($game);
    app()->instance(GeneratePrediction::class, $generator);
    $generator->beforePreview = function () use ($home, $generator): void {
        $generator->beforePreview = null;
        TeamMetric::query()->where('team_id', $home->id)->update(['offensive_efficiency' => 110, 'net_rating' => 11]);
    };
    $builder = app(WcbbInputSnapshotBuilder::class);
    $first = $builder->build($event, $release);
    expect(data_get($first->inputs, 'home.metrics.offensive_efficiency'))->toBe(101.0)
        ->and(data_get($first->inputs, 'established_model.outputs.predicted_spread'))->toBe($expected['predicted_spread']);
    $second = $builder->build($event, $release);
    expect(data_get($second->inputs, 'home.metrics.offensive_efficiency'))->toBe(110.0)
        ->and(data_get($second->inputs, 'established_model.outputs.predicted_spread'))
        ->not->toBe(data_get($first->inputs, 'established_model.outputs.predicted_spread'));
});

it('keeps primed batch readiness isolated across games and old or prospective policy calls', function (): void {
    [, $known] = metricPolicyFixture();
    [, $missing, $home] = metricPolicyFixture(false);
    TeamMetric::query()->where('team_id', $home->id)->delete();
    $registrar = app(WcbbCalculationReleaseRegistrar::class);
    $old = $registrar->register('1.1.1', approve: false);
    $new = $registrar->register('1.2.0', approve: false);
    $service = app(WcbbPregameInputReadiness::class);
    foreach ([$old, $new, $old, $new] as $release) {
        $result = $service->forGames(collect([$known, $missing]), $release);
        expect($result[$known->id]['holds'])->toBe([])
            ->and(array_column($result[$missing->id]['holds'], 'reason'))->toBe(['missing_team_metrics', 'missing_team_metrics'])
            ->and($result[$missing->id]['metrics'])->toBe(['home' => null, 'away' => null]);
    }
});

it('preserves legacy configuration-only readiness projections and refuses incomplete prospective identities', function (bool $storedPrototype): void {
    [, $game] = metricPolicyFixture();
    $old = new CalculationRelease(['configuration' => ['forecast' => [
        'source' => WcbbFullModelReleaseDefinition::FORECAST_SOURCE,
        'configuration' => ['wcbb.prediction' => ['recover_invalid_team_metrics' => true]],
    ]]]);
    $service = app(WcbbPregameInputReadiness::class);
    expect($service->holds($game, $old))->toBe([]);
    $new = new CalculationRelease(['semantic_version' => '1.2.0',
        'configuration' => (new WcbbSeasonMetricReleaseDefinition)->configuration()]);
    $new->exists = $storedPrototype;
    expect(fn () => $service->holds($game, $new))->toThrow(PredictionLifecycleException::class, 'complete stored release identity');
})->with([false, true]);
