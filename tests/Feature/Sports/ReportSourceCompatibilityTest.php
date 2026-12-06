<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

it('rejects conflicting new and deployed source flags before reading forecasts', function (string $command) {
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    expect(Artisan::call($command, ['--source' => 'canonical', '--forecast-source' => 'legacy']))->toBe(1);
    expect(Artisan::output())->toContain('Source options must agree when both are supplied.')
        ->and(collect($queries)->filter(fn (string $sql): bool => str_contains($sql, 'predictions')))->toBeEmpty();
})->with([
    'nba:backtest-spreads', 'nba:backtest-totals', 'cbb:backtest-spreads',
    'cbb:backtest-totals', 'wnba:backtest-spreads', 'wnba:report-calibration',
]);
