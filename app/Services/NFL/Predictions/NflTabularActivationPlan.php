<?php

namespace App\Services\NFL\Predictions;

use App\Models\CalculationRelease;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Predictions\PredictionPersistenceChecks;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Concrete read-only transition review. It grants no approval, promotion or publication capability. */
final class NflTabularActivationPlan
{
    public function __construct(private readonly NflTabularReleaseReadiness $readiness, private readonly NflBaselineRecoveryRegistrar $recovery,
        private readonly CanonicalPayloadHasher $hashes) {}

    public function inspect(int $candidateId, int $recoveryId): array
    {
        $connection = DB::connection();
        $pdo = $connection->getPdo();
        $context = [$connection->getConfig(), $connection->getTablePrefix(), DB::getDefaultConnection(), config('app.code_version'),
            config('ml.promotion'), config('nfl')];
        $assessment = $this->readiness->assess($candidateId);
        $checks = new PredictionPersistenceChecks(DB::connection());
        $candidate = CalculationRelease::query()->useWritePdo()->whereKey($candidateId)->select($checks->existingSelection(new CalculationRelease))->firstOrFail();
        $target = CalculationRelease::query()->useWritePdo()->whereKey($recoveryId)->select($checks->existingSelection(new CalculationRelease))->firstOrFail();
        $checks->assertHydrated($candidate);
        $checks->assertHydrated($target);
        if ($candidate->status !== 'draft' || $target->status !== 'draft') {
            throw new RuntimeException('NFL activation review requires independently identified neutral candidate and recovery drafts.');
        }
        $recovery = $this->recovery->inspect($candidateId, $target->semantic_version);
        if ($recovery['existing_release_id'] !== $recoveryId
            || $assessment['inspection_plan_sha256'] !== $recovery['plan']['compiled_source_plan_sha256']) {
            throw new RuntimeException('NFL activation recovery identity does not match its registered bound definition.');
        }
        foreach ([$candidate, $target] as $expected) {
            $fresh = CalculationRelease::query()->useWritePdo()->whereKey($expected->id)
                ->select($checks->existingSelection(new CalculationRelease))->firstOrFail();
            $checks->assertHydrated($fresh);
            if ($this->hashes->hash($fresh->getRawOriginal()) !== $this->hashes->hash($expected->getRawOriginal())) {
                throw new RuntimeException('NFL activation review source changed during preparation.');
            }
        }
        if (DB::connection() !== $connection || $connection->getRawPdo() !== $pdo || $connection->transactionLevel() !== 0 || $pdo->inTransaction()
            || $context !== [$connection->getConfig(), $connection->getTablePrefix(), DB::getDefaultConnection(), config('app.code_version'),
                config('ml.promotion'), config('nfl')]) {
            throw new RuntimeException('NFL activation review target or qualification policy changed.');
        }
        $observed = $assessment['observed_at_utc'];
        unset($assessment['observed_at_utc']);
        $plan = ['version' => 'nfl-tabular-activation-plan-v1', 'candidate_public_id' => $candidate->public_id,
            'recovery_public_id' => $target->public_id, 'baseline_public_id' => data_get($candidate->configuration, 'forecast.tabular.baseline_release_public_id'),
            'selected_markets' => data_get($candidate->configuration, 'forecast.tabular.markets'),
            'assessment' => $assessment, 'recovery_draft_plan_sha256' => $recovery['plan_sha256'],
            'artifact_promotion' => ['artifact_id' => $assessment['artifact_id'],
                'markets' => data_get($candidate->configuration, 'forecast.tabular.markets'), 'requires_explicit_user_approval' => true,
                'performed' => false],
            'activation' => ['approve' => $candidate->public_id, 'retire' => data_get($candidate->configuration, 'forecast.tabular.baseline_release_public_id'),
                'enable_managed_authority' => true],
            'recovery' => ['approve' => $target->public_id, 'retire' => $candidate->public_id, 'retain_managed_authority' => true, 'increment_generation' => true],
            'requires_explicit_user_approval' => true, 'approval_granted' => false];

        return ['status' => 'activation_transition_review_only', 'assessment_observed_at_utc' => $observed,
            'plan' => $plan, 'plan_sha256' => $this->hashes->hash($plan),
            'eligible_for_activation_review' => $assessment['eligible_for_activation_review'], 'mutations' => false,
            'eligible_for_promotion_review' => $assessment['eligible_for_promotion_review'],
            'apply_implemented' => true, 'apply_service' => NflTabularReleaseTransitions::class, 'public_activation_performed' => false];
    }
}
