<?php

use App\Exceptions\EloAdmissionRefused;
use App\Models\CommandHeartbeat;
use App\Services\Predictions\PredictionDeliverySource;
use App\Services\Sports\PipelineCommandRunner;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

it('records canonical CBB generation success without recording a failed command', function () {
    Event::dispatch(new CommandFinished('cbb:generate-canonical-predictions', new ArrayInput([]), new BufferedOutput, 1));
    expect(CommandHeartbeat::query()->count())->toBe(0);

    Event::dispatch(new CommandFinished('cbb:generate-canonical-predictions', new ArrayInput([]), new BufferedOutput, 0));
    expect(CommandHeartbeat::query()->sole()->command)->toBe('cbb:generate-canonical-predictions')
        ->and(CommandHeartbeat::query()->sole()->sport)->toBe('cbb');
});

it('reports an allowlisted Elo refusal while keeping subsequent pipeline writers stopped', function (string|EloAdmissionRefused $output, string $expected) {
    config()->set('prediction_lifecycle.canonical_reads.cbb', true);
    config()->set('prediction_lifecycle.canonical_pipeline.cbb', true);
    $runner = Mockery::mock(PipelineCommandRunner::class);
    foreach (['espn:sync-cbb-games-scoreboard', 'espn:sync-cbb-game-details', 'cbb:grade-predictions'] as $command) {
        $runner->shouldReceive('call')->once()->with($command, Mockery::type('array'))->andReturn(0);
    }
    $elo = $runner->shouldReceive('call')->once()->with('cbb:calculate-elo', Mockery::type('array'));
    $output instanceof EloAdmissionRefused ? $elo->andThrow($output) : $elo->andReturn(1);
    $runner->shouldNotReceive('call')->with('cbb:calculate-team-metrics', Mockery::any());
    $runner->shouldNotReceive('call')->with('cbb:generate-canonical-predictions', Mockery::any());
    app()->instance(PipelineCommandRunner::class, $runner);
    $kernel = Mockery::mock(Artisan::getFacadeRoot())->makePartial();
    if (is_string($output)) {
        $kernel->shouldReceive('output')->once()->andReturn($output);
    } else {
        $kernel->shouldNotReceive('output');
    }
    Artisan::swap($kernel);

    $this->artisan('cbb:run-pregame-pipeline', ['--season' => 2027])
        ->expectsOutputToContain('CBB Elo failure reason: '.$expected)
        ->doesntExpectOutputToContain('private.example')
        ->assertFailed();
})->with([
    'known refusal' => ['{"reason":"legacy_unreceipted_lineage_requires_cutover","evidence":{"url":"https://private.example"}}', 'legacy_unreceipted_lineage_requires_cutover'],
    'unrecorded predecessor' => ['{"reason":"legacy_unrecorded_predecessor_requires_cutover"}', 'legacy_unrecorded_predecessor_requires_cutover'],
    'bounded trailing refusal' => [str_repeat('x', 20000).'{"reason":"legacy_unrecorded_predecessor_requires_cutover"}', 'legacy_unrecorded_predecessor_requires_cutover'],
    'typed initializer refusal' => [new EloAdmissionRefused('cbb_initialization_owner_changed', [], []), 'cbb_initialization_owner_changed'],
    'untrusted output' => ['{"reason":"private_source_token","url":"https://private.example"}', 'unclassified_elo_failure'],
]);

it('forwards the pipeline horizon only to canonical generation', function (bool $retired, bool $canonical, ?int $requested, int $expected) {
    $delivery = Mockery::mock(PredictionDeliverySource::class);
    $delivery->shouldReceive('legacyWriterRetired')->with('cbb')->andReturn($retired);
    app()->instance(PredictionDeliverySource::class, $delivery);
    config()->set('prediction_lifecycle.canonical_pipeline.cbb', $canonical);
    $runner = Mockery::mock(PipelineCommandRunner::class);
    foreach (['espn:sync-cbb-games-scoreboard', 'espn:sync-cbb-game-details', 'cbb:grade-predictions', 'cbb:calculate-elo', 'cbb:calculate-team-metrics'] as $command) {
        $runner->shouldReceive('call')->once()->with($command, Mockery::type('array'))->andReturn(0);
    }
    $arguments = ['--season' => 2027, '--no-interaction' => true];
    if (! $retired) {
        $runner->shouldReceive('call')->once()->with('cbb:generate-predictions', $arguments)->andReturn(0);
    }
    if ($retired || $canonical) {
        $runner->shouldReceive('call')->once()->with('cbb:generate-canonical-predictions', ['--season' => 2027, '--days-forward' => $expected, '--no-interaction' => true])->andReturn(0);
    } else {
        $runner->shouldNotReceive('call')->with('cbb:generate-canonical-predictions', Mockery::any());
    }
    app()->instance(PipelineCommandRunner::class, $runner);
    $this->artisan('cbb:run-pregame-pipeline', ['--season' => 2027, ...($requested === null ? [] : ['--days-forward' => $requested])])->assertSuccessful();
})->with([
    'retired default' => [true, false, null, 2],
    'retired explicit' => [true, false, 4, 4],
    'optional canonical default' => [false, true, null, 2],
    'optional canonical explicit' => [false, true, 4, 4],
    'legacy only unchanged' => [false, false, 4, 4],
    'existing upper bound' => [true, false, 20, 7],
    'same day horizon' => [true, false, 0, 0],
]);
