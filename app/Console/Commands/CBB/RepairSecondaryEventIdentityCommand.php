<?php

namespace App\Console\Commands\CBB;

use App\Services\CBB\Data\CbbSecondaryIdentityRepair;
use Illuminate\Console\Command;
use Throwable;

class RepairSecondaryEventIdentityCommand extends Command
{
    protected $signature = 'cbb:repair-secondary-event-identity
        {--apply : Apply the separately reviewed two-edge correction}
        {--restore : Restore its exact original projection, under separate review}
        {--plan= : Base64 exact inspect JSON; required for mutations}
        {--fingerprint= : Exact reviewed inspect fingerprint}';

    protected $description = 'Inspect one reviewed CBB secondary-provider identity correction; no provider requests';

    public function handle(CbbSecondaryIdentityRepair $repair): int
    {
        $attempted = false;
        try {
            if (! $this->option('apply') && ! $this->option('restore')) {
                if ($this->option('plan') !== null || $this->option('fingerprint') !== null) {
                    throw new \RuntimeException('Mutation-only options supplied to inspect.');
                }
                $result = $repair->inspect();
            } else {
                if ((bool) $this->option('apply') === (bool) $this->option('restore')) {
                    throw new \RuntimeException('Exactly one reviewed operation required.');
                }
                $encoded = $this->option('plan');
                if (! is_string($encoded) || strlen($encoded) > 32768) {
                    throw new \RuntimeException('Bounded reviewed plan required.');
                }
                $raw = base64_decode($encoded, true);
                if (! is_string($raw) || strlen($raw) > 24576) {
                    throw new \RuntimeException('Invalid reviewed plan encoding.');
                }
                $plan = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
                $fingerprint = $this->option('fingerprint');
                if (! is_array($plan) || ! is_string($fingerprint) || preg_match('/\A[a-f0-9]{64}\z/D', $fingerprint) !== 1) {
                    throw new \RuntimeException('Exact reviewed fingerprint required.');
                }
                $attempted = true;
                $result = $this->option('restore') ? $repair->restore($plan, $fingerprint) : $repair->apply($plan, $fingerprint);
            }
            $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            return ($result['cache_invalidation'] ?? null) === 'failed_after_commit_no_repair_retry' ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $error) {
            $this->line(json_encode(['refused' => true, 'operation_entered' => $attempted,
                'refusal_kind' => match (true) {
                    str_starts_with($error->getMessage(), 'Actual transaction') || str_starts_with($error->getMessage(), 'Actual active transaction') => 'actual_transaction_profile_held_no_grants',
                    str_starts_with($error->getMessage(), 'Commit acknowledgement uncertain') => 'commit_uncertain_independent_readback_required',
                    $error->getMessage() === 'Prior audit authority differs.' => 'original_execution_target_or_policy_requires_new_review',
                    $error->getMessage() === 'Prior committed postimage drifted.' => 'committed_case_postimage_changed_requires_new_review',
                    default => 'reviewed_operation_refused',
                },
                'class_sha256' => hash('sha256', $error::class), 'reason_sha256' => hash('sha256', $error->getMessage()),
                'no_automatic_retry' => true], JSON_THROW_ON_ERROR));

            return self::FAILURE;
        }
    }
}
