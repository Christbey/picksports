<?php

namespace App\Services\NFL\Predictions;

use App\Models\CalculationRelease;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Predictions\CanonicalRulesReleaseRegistrar;
use App\Services\Predictions\ModelRunRecorder;
use App\Services\Predictions\PredictionPersistenceChecks;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;

/** Register a neutral, source-bound recovery draft before activation. No approval or selection mutation. */
final class NflBaselineRecoveryRegistrar
{
    public function __construct(private readonly NflTabularReleaseRegistrar $tabular, private readonly CanonicalRulesReleaseRegistrar $rules,
        private readonly CanonicalPayloadHasher $hashes, private readonly ModelRunRecorder $runs) {}

    public function inspect(int $candidateId, string $version = '1.5.0'): array
    {
        $state = $this->prepare($candidateId, $version);

        return ['status' => 'recovery_draft_inspection_only', 'plan' => $state['plan'], 'plan_sha256' => $state['hash'],
            'existing_release_id' => $state['existing']?->id, 'approved' => false];
    }

    public function register(int $candidateId, string $expectedPlanHash, string $version = '1.5.0'): array
    {
        $state = $this->prepare($candidateId, $version);
        if (! preg_match('/\A[a-f0-9]{64}\z/D', $expectedPlanHash) || ! hash_equals($state['hash'], $expectedPlanHash)) {
            throw new RuntimeException('NFL recovery draft inspected source changed.');
        }
        $connection = DB::connection();
        $checks = new PredictionPersistenceChecks($connection);
        $checks->guardContext($state['assert_context']);
        $final = (object) ['complete' => false, 'release_id' => null];
        $query = $connection->table('calculation_release_components')->where('calculation_release_id', 0)->limit(1)->select('id')->lockForUpdate();
        $sql = $query->toSql();
        $checks->guardCommit(function (PDO $pdo) use ($final, $sql): void {
            if (! $final->complete || ! is_int($final->release_id)) {
                throw new RuntimeException('NFL recovery draft cannot commit an incomplete cohort.');
            }
            $statement = $pdo->prepare($sql);
            $statement->execute([$final->release_id]);
            if ($statement->fetch(PDO::FETCH_ASSOC) !== false) {
                throw new RuntimeException('NFL full-model recovery cannot acquire unexpected components.');
            }
        });

        return $checks->transaction(function (int $depth) use ($connection, $state, $checks, $version, $final): array {
            $authority = app(NflPregameReleaseAuthority::class)->lock($connection);
            if ($this->hashes->hash($authority) !== $this->hashes->hash($state['authority'])) {
                throw new RuntimeException('NFL recovery authority changed; inspect again.');
            }
            // Registration has no lifecycle effect; its sources are locked after the shared authority.
            $sources = [$state['candidate'], $state['baseline']];
            usort($sources, fn ($left, $right) => $left->id <=> $right->id);
            foreach ($sources as $expected) {
                $row = $this->row($expected->id, $checks, true);
                if ($this->hashes->hash($row->getRawOriginal()) !== $this->hashes->hash($expected->getRawOriginal())) {
                    throw new RuntimeException('NFL recovery locked source changed.');
                }
                $checks->watch($checks->planExisting($row), $row, $depth);
            }
            $existing = $this->existing($version, $checks, true);
            if ($this->hashes->hash($existing?->getRawOriginal()) !== $this->hashes->hash($state['existing']?->getRawOriginal())) {
                throw new RuntimeException('NFL recovery draft appeared or changed; inspect again.');
            }
            $release = $existing ?? $this->rules->register($state['definition'], NflCalculator::class, NflInputSnapshotBuilder::class,
                $version, approve: false, metadata: $state['metadata']);
            if ($release->status !== 'draft' || $release->configuration_hash !== $state['plan']['baseline_configuration_sha256']) {
                throw new RuntimeException('NFL recovery registration did not preserve its neutral frozen baseline.');
            }
            $checks->watch($checks->planExisting($release), $release, $depth);
            $final->release_id = $release->id;
            $final->complete = true;

            return ['status' => $existing === null ? 'registered_recovery_draft' : 'retained', 'release_id' => $release->id,
                'release_public_id' => $release->public_id, 'plan_sha256' => $state['hash'], 'approved' => false, 'selected' => false];
        });
    }

    private function prepare(int $candidateId, string $version): array
    {
        $connection = DB::connection();
        $pdo = $connection->getPdo();
        $code = config('app.code_version');
        if ($connection->transactionLevel() !== 0 || $pdo->inTransaction() || ! is_string($code)
            || preg_match('/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/D', $code) !== 1) {
            throw new RuntimeException('NFL recovery draft requires standalone preparation and an explicit source revision.');
        }
        $context = [$connection->getConfig(), $connection->getTablePrefix(), DB::getDefaultConnection(), $code, $this->runs->configHash('nfl')];
        $assertContext = function () use ($connection, $pdo, $context): void {
            if (DB::connection() !== $connection || $connection->getRawPdo() !== $pdo
                || $context !== [$connection->getConfig(), $connection->getTablePrefix(), DB::getDefaultConnection(), config('app.code_version'), $this->runs->configHash('nfl')]) {
                throw new RuntimeException('NFL recovery source target or runtime configuration changed.');
            }
        };
        $checks = new PredictionPersistenceChecks($connection);
        $candidate = $this->row($candidateId, $checks);
        if ($candidate->status !== 'draft' || ! NflTabularReleaseReadiness::marked($candidate)) {
            throw new RuntimeException('NFL recovery must be prepared against the explicit candidate draft before activation.');
        }
        $inspection = $this->tabular->inspectRegistered($candidateId);
        $baselineId = data_get($candidate->configuration, 'forecast.tabular.baseline_release_public_id');
        $baselineKey = CalculationRelease::query()->useWritePdo()->where('public_id', $baselineId)->soleValue('id');
        $baseline = $this->row($baselineKey, $checks);
        $definition = new NflBaselineRecoveryReleaseDefinition($baseline->configuration, $version);
        if ($baseline->configuration_hash !== $this->hashes->hash($baseline->configuration)
            || $baseline->configuration_hash !== data_get($candidate->configuration, 'forecast.baseline.configuration_sha256')) {
            throw new RuntimeException('NFL recovery baseline configuration differs from the candidate binding.');
        }
        $metadata = ['registration_authority' => NflBaselineRecoveryReleaseDefinition::AUTHORITY,
            'recovery' => ['version' => 1, 'candidate_public_id' => $candidate->public_id, 'baseline_public_id' => $baseline->public_id,
                'baseline_configuration_sha256' => $baseline->configuration_hash,
                'runtime_configuration_sha256' => $this->runs->configHash('nfl'), 'producer_sha256' => NflPrivateShadowCollector::producerHash()]];
        $existing = $this->existing($version, $checks);
        if ($existing !== null) {
            if ($connection->table('calculation_release_components')->useWritePdo()->where('calculation_release_id', $existing->id)->limit(1)->exists()) {
                throw new RuntimeException('NFL full-model recovery contains unexpected components.');
            }
            if ($existing->status !== 'draft' || $existing->release_type !== 'rules'
                || $existing->input_schema_version !== $definition->inputSchemaVersion()
                || $existing->configuration_hash !== $baseline->configuration_hash
                || $this->hashes->hash($existing->configuration) !== $baseline->configuration_hash
                || preg_match('/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/D', $existing->code_revision) !== 1) {
                throw new RuntimeException('NFL recovery existing immutable definition conflicts.');
            }
            foreach ([...$metadata, 'calculator_class' => NflCalculator::class, 'snapshot_builder_class' => NflInputSnapshotBuilder::class] as $key => $value) {
                if ($this->hashes->hash(data_get($existing->metadata, $key)) !== $this->hashes->hash($value)) {
                    throw new RuntimeException('NFL recovery existing source metadata conflicts.');
                }
            }
            foreach (['effective_at', 'approved_at', 'retired_at', 'invalidated_at', 'effective_at_utc', 'approved_at_utc', 'retired_at_utc', 'invalidated_at_utc', 'approved_by', 'approval_reason', 'invalidation_reason'] as $key) {
                if ($existing->getAttribute($key) !== null) {
                    throw new RuntimeException('NFL recovery draft cannot carry lifecycle approval facts.');
                }
            }
        }
        $authority = (array) $connection->table(NflPregameReleaseAuthority::TABLE)->useWritePdo()->where('id', 1)->first();
        if ($authority === []) {
            throw new RuntimeException('NFL recovery authority singleton is missing.');
        }
        $plan = ['kind' => NflBaselineRecoveryReleaseDefinition::AUTHORITY, 'candidate_public_id' => $candidate->public_id,
            'baseline_public_id' => $baseline->public_id, 'semantic_version' => $version, 'configuration' => $definition->configuration(),
            'baseline_configuration_sha256' => $baseline->configuration_hash, 'metadata' => $metadata, 'code_revision' => $code,
            'source_sha256' => $this->hashes->hash([$candidate->getRawOriginal(), $baseline->getRawOriginal()]),
            'compiled_source_plan_sha256' => $inspection['plan_sha256'], 'authority_sha256' => $this->hashes->hash($authority),
            'existing_recovery_sha256' => $this->hashes->hash($existing?->getRawOriginal())];
        $assertContext();

        return ['plan' => $plan, 'hash' => $this->hashes->hash($plan), 'candidate' => $candidate, 'baseline' => $baseline,
            'definition' => $definition, 'metadata' => $metadata, 'existing' => $existing, 'authority' => $authority, 'assert_context' => $assertContext];
    }

    private function existing(string $version, PredictionPersistenceChecks $checks, bool $lock = false): ?CalculationRelease
    {
        $ids = CalculationRelease::query()->useWritePdo()->where('sport', 'nfl')->where('phase', 'pregame')
            ->where('calculator_name', NflCalculationReleaseDefinition::CALCULATOR_NAME)->where('semantic_version', $version)->limit(2)->pluck('id')->all();
        if (count($ids) > 1) {
            throw new RuntimeException('NFL recovery draft identity is ambiguous.');
        }

        return $ids === [] ? null : $this->row($ids[0], $checks, $lock);
    }

    private function row(int $id, PredictionPersistenceChecks $checks, bool $lock = false): CalculationRelease
    {
        $row = CalculationRelease::query()->useWritePdo()->whereKey($id)->select($checks->existingSelection(new CalculationRelease))
            ->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail();
        $checks->assertHydrated($row);

        return $row;
    }
}
