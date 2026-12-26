<?php

use App\Exceptions\EloAdmissionRefused;
use App\Models\CommandHeartbeat;
use App\Services\Validation\HeartbeatHealthService;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;

function cbbModelHealth(): array
{
    return collect(app(HeartbeatHealthService::class)->evaluate(['cbb']))->firstWhere('check_type', 'heartbeat_model_pipeline');
}

function cbbModelCompletion(string $command, int $exitCode): void
{
    $output = new BufferedOutput;
    $output->write('private.example/source?token=must-not-be-recorded');
    Event::dispatch(new CommandFinished($command, new ArrayInput(['--season' => 2027], new InputDefinition([new InputOption('season', null, InputOption::VALUE_REQUIRED)])), $output, $exitCode));
}

/** Register synthetic commands over the real names; never invoke source/model producers. */
function cbbSyntheticPipeline(array $results, array &$called): void
{
    $kernel = app(Kernel::class);
    $kernel->rerouteSymfonyCommandEvents();
    $console = (new ReflectionProperty($kernel, 'artisan'))->getValue($kernel);
    if ($console !== null) {
        $console->setDispatcher((new ReflectionProperty($kernel, 'symfonyDispatcher'))->getValue($kernel));
    }
    $signatures = [
        'espn:sync-cbb-games-scoreboard' => '{--sync} {--from-date=} {--to-date=}',
        'espn:sync-cbb-game-details' => '{--sync} {--lookback-days=} {--days-forward=} {--limit=} {--latest}',
        'cbb:grade-predictions' => '{--season=}',
        'cbb:calculate-elo' => '{--season=}',
        'cbb:calculate-team-metrics' => '{--season=}',
        'cbb:generate-canonical-predictions' => '{--season=} {--days-forward=8}',
    ];
    foreach ($signatures as $name => $options) {
        Artisan::command($name.' '.$options, function () use ($name, $results, &$called): int {
            $called[] = $name;
            $result = $results[$name] ?? 0;
            if ($result instanceof Throwable) {
                throw $result;
            }

            return $result;
        });
    }
}

beforeEach(function (): void {
    config([
        'prediction_lifecycle.canonical_reads.cbb' => true,
        'prediction_lifecycle.canonical_pipeline.cbb' => true,
        'healthchecks.season_months.cbb' => [12],
    ]);
    $this->travelTo('2026-12-06 12:00:00');
});

afterEach(function (): void {
    $this->travelBack();
});

it('records successful CBB model components with honest listener provenance', function (string $command): void {
    cbbModelCompletion($command, 0);
    $row = CommandHeartbeat::query()->sole();
    $metadata = $row->metadata;
    ksort($metadata);
    expect($row->command)->toBe($command.' --season=2027')
        ->and($row->sport)->toBe('cbb')
        ->and($row->status)->toBe('success')
        ->and($row->source)->toBe('manual')
        ->and($metadata)->toBe(['exit_code' => 0, 'recorded_by' => 'command_finished_listener']);
})->with(['cbb:calculate-elo', 'cbb:calculate-team-metrics']);

it('records a failed component without exporting its output', function (string $command, int $exitCode): void {
    cbbModelCompletion($command, $exitCode);
    $row = CommandHeartbeat::query()->sole();
    $metadata = $row->metadata;
    ksort($metadata);
    expect($row->status)->toBe('failure')
        ->and($row->source)->toBe('manual')
        ->and($row->error)->toBe('Model dependency command exited unsuccessfully.')
        ->and($metadata)->toBe(['exit_code' => $exitCode, 'recorded_by' => 'command_finished_listener'])
        ->and(json_encode($row->getAttributes()))->not->toContain('private.example', 'must-not-be-recorded');
})->with([['cbb:calculate-elo', 1], ['cbb:calculate-team-metrics', 2]]);

it('does not expand recording to command-name prefixes or unrelated failures', function (): void {
    foreach (['cbb:calculate-elo-shadow', 'cbb:calculate-team-metrics-extra'] as $command) {
        cbbModelCompletion($command, 0);
        cbbModelCompletion($command, 1);
    }
    cbbModelCompletion('cbb:generate-canonical-predictions', 1);
    expect(CommandHeartbeat::query()->count())->toBe(0);
});

it('records both components through a fully completed synthetic nested pipeline', function (): void {
    $called = [];
    cbbSyntheticPipeline([], $called);
    expect(Artisan::call('cbb:run-pregame-pipeline', ['--season' => 2027]))->toBe(0);
    foreach (['cbb:calculate-elo', 'cbb:calculate-team-metrics'] as $command) {
        $row = CommandHeartbeat::query()->where('command', 'like', $command.'%')->sole();
        expect($row->command)->toBe($command.' --season=2027')
            ->and($row->status)->toBe('success')
            ->and($row->source)->toBe('manual');
    }
    expect($called)->toHaveCount(6)->and($called)->toContain('cbb:generate-canonical-predictions');
});

it('records an actual nested Elo refusal exactly once and stops later writers', function (int|EloAdmissionRefused $refusal): void {
    $called = [];
    cbbSyntheticPipeline(['cbb:calculate-elo' => $refusal], $called);
    expect(Artisan::call('cbb:run-pregame-pipeline', ['--season' => 2027]))->toBe(1);
    $rows = CommandHeartbeat::query()->where('command', 'like', 'cbb:calculate-elo%')->get();
    expect($rows)->toHaveCount(1)
        ->and($rows->sole()->status)->toBe('failure')
        ->and($rows->sole()->source)->toBe('manual')
        ->and(json_encode($rows->sole()->getAttributes()))->not->toContain('private.example', 'private_source')
        ->and($called)->not->toContain('cbb:calculate-team-metrics', 'cbb:generate-canonical-predictions')
        ->and(CommandHeartbeat::query()->where('command', 'like', 'cbb:calculate-team-metrics%')->exists())->toBeFalse();
})->with([1, new EloAdmissionRefused('legacy_unreceipted_history_requires_cutover', [], ['private_source' => 'private.example'])]);

it('retains nested Elo success and metrics failure while stopping generation', function (): void {
    $called = [];
    cbbSyntheticPipeline(['cbb:calculate-team-metrics' => 1], $called);
    expect(Artisan::call('cbb:run-pregame-pipeline', ['--season' => 2027]))->toBe(1);
    expect(CommandHeartbeat::query()->where('command', 'like', 'cbb:calculate-elo%')->sole()->status)->toBe('success')
        ->and(CommandHeartbeat::query()->where('command', 'like', 'cbb:calculate-team-metrics%')->sole()->status)->toBe('failure')
        ->and($called)->not->toContain('cbb:generate-canonical-predictions')
        ->and(cbbModelHealth()['status'])->toBe('failing');
});

it('retains genuine model completions when a separate pipeline step fails', function (string $failedStep): void {
    $called = [];
    cbbSyntheticPipeline([$failedStep => 1], $called);
    expect(Artisan::call('cbb:run-pregame-pipeline', ['--season' => 2027]))->toBe(1);
    foreach (['cbb:calculate-elo', 'cbb:calculate-team-metrics'] as $command) {
        expect(CommandHeartbeat::query()->where('command', 'like', $command.'%')->sole()->status)->toBe('success');
    }
    // Component completion is not a successful full pipeline or source-quality verdict.
    expect(CommandHeartbeat::query()->where('command', 'like', 'cbb:run-pregame-pipeline%')->where('status', 'success')->exists())->toBeFalse();
})->with(['espn:sync-cbb-game-details', 'cbb:generate-canonical-predictions']);

it('keeps component failures dominant over metrics and outer pipeline successes', function (): void {
    cbbModelCompletion('cbb:calculate-elo', 0);
    cbbModelCompletion('cbb:calculate-team-metrics', 0);
    expect(cbbModelHealth()['status'])->toBe('passing');
    // Same-second ID ordering must preserve a later failure.
    cbbModelCompletion('cbb:calculate-elo', 1);
    CommandHeartbeat::create(['sport' => 'cbb', 'command' => 'cbb:run-pregame-pipeline --season=2027', 'source' => 'worker', 'status' => 'success', 'ran_at' => now(), 'metadata' => ['state' => 'complete']]);
    cbbModelCompletion('cbb:calculate-team-metrics', 0);
    expect(cbbModelHealth()['status'])->toBe('failing');
    $this->travel(1)->minutes();
    cbbModelCompletion('cbb:calculate-elo', 0);
    expect(cbbModelHealth()['status'])->toBe('passing');
});

it('requires both separate component completions rather than an outer receipt', function (): void {
    cbbModelCompletion('cbb:calculate-team-metrics', 0);
    CommandHeartbeat::create(['sport' => 'cbb', 'command' => 'cbb:run-pregame-pipeline --season=2027', 'source' => 'worker', 'status' => 'success', 'ran_at' => now()]);
    expect(cbbModelHealth()['status'])->toBe('failing');
});

it('does not weaken the genuine completed CFB worker requirement', function (): void {
    config(['prediction_lifecycle.canonical_pipeline.cfb' => true, 'healthchecks.season_months.cfb' => [12]]);
    $base = ['sport' => 'cfb', 'command' => 'cfb:run-pregame-pipeline --season=2026', 'status' => 'success', 'ran_at' => now()];
    foreach ([['manual', 'complete'], ['schedule', 'queued'], ['worker', 'queued']] as [$source, $state]) {
        CommandHeartbeat::create([...$base, 'source' => $source, 'metadata' => ['state' => $state]]);
    }
    $check = fn () => collect(app(HeartbeatHealthService::class)->evaluate(['cfb']))->firstWhere('check_type', 'heartbeat_model_pipeline');
    expect($check()['status'])->toBe('failing');
    CommandHeartbeat::create([...$base, 'source' => 'worker', 'metadata' => ['state' => 'complete']]);
    expect($check()['status'])->toBe('passing');
});
