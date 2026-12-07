<?php

use App\Exceptions\EloAdmissionRefused;
use App\Services\Sports\Elo\EloAdmissionMode;
use App\Services\Sports\Elo\EloRefusalDiagnostic;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

uses(TestCase::class);

it('binds a typed command refusal to the exact supported sport despite buffered console output', function (string $sport): void {
    $reason = 'legacy_unrecorded_predecessor_requires_cutover';
    $this->mock(EloAdmissionMode::class)->shouldReceive('managed')->once()->with($sport, Mockery::type(Connection::class))
        ->andThrow(new EloAdmissionRefused($reason, [], [], ['private' => 'not-in-diagnostic']));
    Log::shouldReceive('warning')->once()->with('elo.command.refused', [
        'schema' => 'elo-command-refusal-v1',
        'sport' => $sport,
        'command' => $sport.':calculate-elo',
        'reason' => $reason,
        'exit_code' => 1,
    ]);

    expect(Artisan::call($sport.':calculate-elo'))->toBe(1);
    // Existing console contract remains unchanged; the new log never copies this context.
    expect(Artisan::output())->toContain($reason)->toContain('not-in-diagnostic');
})->with(['nba', 'wnba', 'wcbb', 'nfl', 'mlb']);

it('does not publish unknown sensitive reason values in the new diagnostic', function (): void {
    $sensitive = 'https://private.invalid/?token=secret'."\n".str_repeat('source prose', 1000);
    $this->mock(EloAdmissionMode::class)->shouldReceive('managed')->once()
        ->andThrow(new EloAdmissionRefused($sensitive, ['secret' => $sensitive], [], ['private' => $sensitive]));
    Log::shouldReceive('warning')->once()->with('elo.command.refused', [
        'schema' => 'elo-command-refusal-v1',
        'sport' => 'wcbb',
        'command' => 'wcbb:calculate-elo',
        'reason' => 'admission_refused_unknown',
        'exit_code' => 1,
    ]);

    expect(Artisan::call('wcbb:calculate-elo'))->toBe(1);
});

it('does not publish an unrecognized or mismatched sport command pair', function (string $sport, string $command): void {
    Log::shouldReceive('warning')->once()->with('elo.command.refused', [
        'schema' => 'elo-command-refusal-v1',
        'sport' => 'unknown',
        'command' => 'unknown',
        'reason' => 'admission_refused_unknown',
        'exit_code' => 1,
    ]);

    EloRefusalDiagnostic::record($sport, $command, 'private-token');
})->with([
    ['WCBB', 'nfl:calculate-elo'],
    ['https://private.invalid?token=secret', "secret\ncommand"],
    ['wcbb', 'wcbb:calculate-elo'],
]);

it('keeps refusal output and failure exit when diagnostic logging throws', function (): void {
    $reason = 'durable_elo_admission_disabled';
    $this->mock(EloAdmissionMode::class)->shouldReceive('managed')->once()
        ->andThrow(new EloAdmissionRefused($reason, [], []));
    Log::shouldReceive('warning')->once()->andThrow(new RuntimeException('logging unavailable'));

    expect(Artisan::call('wcbb:calculate-elo'))->toBe(1);
    expect(Artisan::output())->toContain($reason);
});

it('does not label an unrelated command failure as an admission refusal', function (): void {
    Log::shouldReceive('warning')->never();
    $this->mock(EloAdmissionMode::class)->shouldNotReceive('managed');

    expect(Artisan::call('wcbb:calculate-elo', ['--reset' => true]))->toBe(1);
});

it('projects the remaining supported command pairs with exact reason values', function (string $sport, string $command): void {
    Log::shouldReceive('warning')->once()->with('elo.command.refused', [
        'schema' => 'elo-command-refusal-v1',
        'sport' => strtolower($sport),
        'command' => $command,
        'reason' => 'legacy_rollover_explicit_season_required',
        'exit_code' => 1,
    ]);

    EloRefusalDiagnostic::record($sport, $command, 'legacy_rollover_explicit_season_required');
})->with([['CBB', 'cbb:calculate-elo'], ['CFB', 'cfb:calculate-elo']]);
