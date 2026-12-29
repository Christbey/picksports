<?php

namespace App\Console\Commands\CBB;

use App\Services\CBB\ReviewedScoreReconciliation;
use DomainException;
use Illuminate\Console\Command;

final class ReconcileReviewedScoresCommand extends Command
{
    protected $signature = 'cbb:reconcile-reviewed-scores
        {--dry-run : Preview the 2026 replay (default)}
        {--apply : Correct four scores and grades and record the historical replay}
        {--fingerprint= : Exact dry-run fingerprint}
        {--review= : Review reference}';

    protected $description = 'Reconcile CBB finals 2853, 997, 5320 and 5409 with a 2026-only Elo replay';

    public function handle(ReviewedScoreReconciliation $service): int
    {
        $apply = $this->option('apply');
        if ($apply && ($this->option('dry-run') || blank($this->option('fingerprint')) || blank($this->option('review')))) {
            $this->error('Recording requires --fingerprint and --review and excludes --dry-run.');

            return self::INVALID;
        }
        try {
            $report = $service->run($apply ? $this->option('fingerprint') : null, $this->option('review'));
            $this->line(json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        } catch (DomainException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
