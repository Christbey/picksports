<?php

namespace App\Console\Commands\CBB;

use App\Exceptions\EloAdmissionRefused;
use App\Services\Predictions\PredictionDeliverySource;
use App\Services\Sports\PipelineCommandRunner;
use App\Support\BasketballSeason;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Throwable;

class RunPregamePipelineCommand extends Command
{
    protected $signature = 'cbb:run-pregame-pipeline {--season=} {--days-forward=2} {--detail-limit=25}';

    protected $description = 'Run bounded CBB ingest, grading, ratings, metrics, and pregame generation in dependency order';

    public function handle(PipelineCommandRunner $runner): int
    {
        $lock = Cache::lock('cbb-pregame-pipeline', 1800);
        if (! $lock->get()) {
            $this->warn('CBB pregame pipeline is already running.');

            return self::FAILURE;
        }
        try {
            $season = (int) ($this->option('season') ?: BasketballSeason::forDate());
            $days = min(7, max(0, (int) $this->option('days-forward')));
            $legacyRetired = app(PredictionDeliverySource::class)->legacyWriterRetired('cbb');
            $steps = [
                ['espn:sync-cbb-games-scoreboard', ['--sync' => true, '--from-date' => now('America/Chicago')->toDateString(), '--to-date' => now('America/Chicago')->addDays($days)->toDateString()]],
                ['espn:sync-cbb-game-details', ['--sync' => true, '--lookback-days' => 7, '--days-forward' => 0, '--limit' => min(100, max(1, (int) $this->option('detail-limit'))), '--latest' => true]],
                ['cbb:grade-predictions', ['--season' => $season]],
                ['cbb:calculate-elo', ['--season' => $season]],
                ['cbb:calculate-team-metrics', ['--season' => $season]],
                [$legacyRetired ? 'cbb:generate-canonical-predictions' : 'cbb:generate-predictions', ['--season' => $season, ...($legacyRetired ? ['--days-forward' => $days] : [])]],
            ];
            if (config('prediction_lifecycle.canonical_pipeline.cbb') && ! $legacyRetired) {
                $steps[] = ['cbb:generate-canonical-predictions', ['--season' => $season, '--days-forward' => $days]];
            }
            $detailFailure = false;
            foreach ($steps as [$command, $arguments]) {
                $this->line($command);
                $refusal = null;
                try {
                    $exitCode = $runner->call($command, [...$arguments, '--no-interaction' => true]);
                    if ($exitCode !== self::SUCCESS && $command === 'cbb:calculate-elo') {
                        $output = substr(Artisan::output(), -16384);
                        if (preg_match('/"reason"\s*:\s*"([a-z_]{1,100})"/', $output, $match) === 1) {
                            $refusal = $match[1];
                        }
                    }
                } catch (Throwable $exception) {
                    $refusal = $exception instanceof EloAdmissionRefused ? $exception->reason : null;
                    report($exception);
                    $exitCode = self::FAILURE;
                }
                if ($exitCode !== self::SUCCESS) {
                    $this->error('CBB pipeline step failed: '.$command);
                    if ($command === 'cbb:calculate-elo') {
                        $allowed = ['legacy_unreceipted_lineage_requires_cutover', 'legacy_unreceipted_history_requires_cutover',
                            'legacy_unrecorded_predecessor_requires_cutover', 'legacy_history_pair_invalid', 'legacy_calendar_source_requires_review',
                            'durable_elo_admission_disabled', 'elo_command_requires_standalone_entry',
                            'cbb_initialization_team_budget', 'cbb_initialization_mode_changed',
                            'cbb_initialization_owner_changed', 'cbb_initialization_prior_source_changed'];
                        $this->error('CBB Elo failure reason: '.(in_array($refusal, $allowed, true) ? $refusal : 'unclassified_elo_failure'));
                    }
                    if ($command === 'espn:sync-cbb-game-details') {
                        $detailFailure = true;

                        continue;
                    }

                    return self::FAILURE;
                }
            }

            return $detailFailure ? self::FAILURE : self::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}
