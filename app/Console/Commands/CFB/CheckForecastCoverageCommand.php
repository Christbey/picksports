<?php

namespace App\Console\Commands\CFB;

use App\Models\Healthcheck;
use App\Services\CFB\Predictions\CfbForecastCoverage;
use App\Services\CFB\Predictions\CfbForecastCoverageAlerts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

class CheckForecastCoverageCommand extends Command
{
    protected $signature = 'cfb:check-forecast-coverage {--season=} {--days-forward=8} {--max-age-hours=6} {--notify : Queue admin alerts for current coverage gaps}';

    protected $description = 'Check known upcoming CFB matchups for missing, stale or unsafe forecasts without refreshing providers';

    public function handle(CfbForecastCoverage $coverage, CfbForecastCoverageAlerts $alerts): int
    {
        $now = now('America/Chicago');
        $season = $this->option('season') ?? ($now->month <= 2 ? $now->year - 1 : $now->year);
        $options = ['season' => $season, 'days' => $this->option('days-forward'), 'age' => $this->option('max-age-hours')];
        if (Validator::make($options, ['season' => 'required|integer|min:2000|max:2100',
            'days' => 'required|integer|min:1|max:8', 'age' => 'required|integer|min:1|max:24'])->fails()) {
            $this->error('Provide a valid season, horizon (1–8 days), and freshness limit (1–24 hours).');

            return self::INVALID;
        }
        $report = $coverage->report((int) $season, (int) $options['days'], (int) $options['age']);
        Healthcheck::create(['sport' => 'cfb', 'check_type' => 'cfb_forecast_coverage',
            'status' => $report['ready'] ? 'passing' : 'failing',
            'message' => $report['issue_count'].' of '.$report['known_matchups'].' stored upcoming matchups need forecast attention.',
            'metadata' => $report, 'checked_at' => now()]);
        $report['notification'] = $this->option('notify') ? $alerts->notify($report) : 'not_requested';
        $this->line(json_encode($report, JSON_THROW_ON_ERROR));

        return $report['ready'] ? self::SUCCESS : self::FAILURE;
    }
}
