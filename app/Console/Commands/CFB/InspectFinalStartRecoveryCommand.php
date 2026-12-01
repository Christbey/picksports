<?php

namespace App\Console\Commands\CFB;

use App\Services\CFB\Elo\CfbFinalStartRecoveryPlanFile;
use App\Services\CFB\Elo\CfbFinalStartRecoveryPlanner;
use Illuminate\Console\Command;
use Throwable;

/** Explicit operator preview only: never scheduled and has no apply/approve switch. */
final class InspectFinalStartRecoveryCommand extends Command
{
    protected $signature = 'cfb:inspect-final-start-recovery {ids* : One to ten explicit existing Game IDs}
        {--fetch : Explicitly acquire fresh bounded final summaries and construct a review plan}
        {--output-directory= : Existing owned private 0700 directory, required with --fetch}';

    protected $description = 'Inspect missing CFB final-start facts or prepare a private review plan; never apply or approve it';

    public function handle(CfbFinalStartRecoveryPlanner $planner, CfbFinalStartRecoveryPlanFile $files): int
    {
        try {
            if (! $this->option('fetch')) {
                $this->line(json_encode($planner->inspect($this->argument('ids')), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

                return self::SUCCESS;
            }
            $directory = $this->option('output-directory');
            if (! is_string($directory) || $directory === '') {
                throw new \InvalidArgumentException('--fetch requires an existing private --output-directory.');
            }
            $directory = $files->validateDirectory($directory);
            $result = $files->write($planner->fetchPlan($this->argument('ids'), true), $directory);
            $this->line(json_encode(['status' => 'review_required_no_apply_available', ...$result], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
    }
}
