<?php

namespace App\Services\NFL\Predictions;

use App\Application\Predictions\Data\CalculationReleaseData;
use App\Models\CalculationRelease;
use App\Models\DatasetExportManifest;
use App\Models\FeatureSchema;
use App\Models\ModelArtifact;
use App\Models\ModelRun;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Predictions\PredictionPersistenceChecks;
use App\Services\Sports\Elo\EloWriteTargetIdentity;
use App\Support\Json\JsonAllocationBudget;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;
use RuntimeException;

/** Explicit reviewed transitions only. No scheduler, artifact promotion, provider call or customer message. */
final class NflTabularReleaseTransitions
{
    public const RECEIPTS = 'nfl_release_transition_receipts';

    public function __construct(private readonly NflTabularActivationPlan $reviews, private readonly NflTabularReleaseRegistrar $registered,
        private readonly NflTabularLiveWitnesses $live, private readonly NflPregameReleaseAuthority $authority,
        private readonly NflBaselineRecoveryRuntime $runtime, private readonly CanonicalPayloadHasher $hashes) {}

    public function inspectActivation(int $candidateId, int $recoveryId): array
    {
        $state = $this->prepareActivation($candidateId, $recoveryId);

        return $this->review($state);
    }

    public function activate(int $candidateId, int $recoveryId, string $expectedPlanHash, string $actor, string $reason, string $approvalReference): array
    {
        $this->assertRequest($expectedPlanHash, $actor, $reason, $approvalReference);
        if (! $this->activationEnabled()) {
            throw new RuntimeException('NFL activation requires an explicitly enabled, exact qualified code revision.');
        }
        $state = $this->prepareActivation($candidateId, $recoveryId);
        if (! $state['plan']['eligible']) {
            throw new RuntimeException('NFL activation retains unmet selected-market offline, promotion or genuine live evidence gates.');
        }

        return $this->apply($state, $expectedPlanHash, $actor, $reason, $approvalReference);
    }

    public function inspectRecovery(): array
    {
        return $this->review($this->prepareRecovery());
    }

    /** Verified read-only receipt for the current managed generation; no candidate materialization. */
    public function currentReceipt(): array
    {
        $authority = $this->readAuthority();
        if ((int) $authority['managed'] !== 1) {
            throw new RuntimeException('NFL publication requires an existing managed transition receipt.');
        }

        return $this->receiptForGeneration((int) $authority['generation']);
    }

    public function recover(string $expectedPlanHash, string $actor, string $reason, string $approvalReference): array
    {
        $this->assertRequest($expectedPlanHash, $actor, $reason, $approvalReference);

        // Recovery deliberately does not depend on candidate files, report storage, live counts or activation enablement.
        return $this->apply($this->prepareRecovery(), $expectedPlanHash, $actor, $reason, $approvalReference);
    }

    private function prepareActivation(int $candidateId, int $recoveryId): array
    {
        $target = $this->target();
        $review = $this->reviews->inspect($candidateId, $recoveryId);
        $checks = new PredictionPersistenceChecks(DB::connection());
        $candidate = $this->row(new CalculationRelease, $candidateId, $checks);
        $recovery = $this->row(new CalculationRelease, $recoveryId, $checks);
        $binding = data_get($candidate->configuration, 'forecast.tabular');
        $baseline = $this->publicRow(new CalculationRelease, $binding['baseline_release_public_id'], $checks);
        $artifact = $this->row(new ModelArtifact, $binding['artifact_id'], $checks);
        $training = $this->row(new ModelRun, $binding['training_run_id'], $checks);
        $schema = $this->publicRow(new FeatureSchema, $binding['feature_schema_public_id'], $checks);
        $dataset = $this->publicRow(new DatasetExportManifest, $binding['dataset_manifest_public_id'], $checks);
        $inspection = $this->registered->inspectRegistered($candidateId);
        if ($inspection['plan_sha256'] !== $review['plan']['assessment']['inspection_plan_sha256']
            || $inspection['plan']['source_fingerprint'] !== $this->hashes->hash(array_map(fn ($row) => $row->getRawOriginal(), [$baseline, $training, $artifact, $schema, $dataset]))) {
            throw new RuntimeException('NFL activation registered source changed after review.');
        }
        if ($candidate->status !== 'draft' || $recovery->status !== 'draft' || $baseline->status !== 'approved') {
            throw new RuntimeException('NFL activation requires neutral targets and the currently approved baseline.');
        }
        $this->runtime->assertCurrent(CalculationReleaseData::fromModel($recovery));
        $authority = $this->readAuthority();
        if ((int) $authority['managed'] === 1 && (int) $authority['calculation_release_id'] !== $baseline->id) {
            throw new RuntimeException('NFL activation baseline differs from current managed authority.');
        }
        $witnesses = $review['eligible_for_promotion_review']
            ? $this->live->prepare($artifact->id, $binding['markets'], $review['plan']['assessment']['criteria']) : [];
        $components = $this->components([$baseline->id, $candidateId, $recoveryId]);
        $sources = [$baseline, $candidate, $recovery, $training, $artifact, $schema, $dataset];
        $plan = ['operation' => 'activation', 'from_release_id' => $baseline->id, 'to_release_id' => $candidateId,
            'recovery_release_id' => $recoveryId, 'authority' => $authority, 'qualified_code_revision' => config('app.code_version'),
            'eligible' => $review['eligible_for_activation_review'], 'activation_enabled' => $this->activationEnabled(),
            'eligible_for_promotion_review' => $review['eligible_for_promotion_review'],
            'database_target' => $target['identity'],
            'review' => $review['plan'], 'source_sha256' => $this->fingerprint($sources),
            'components_sha256' => $this->hashes->hash($components), 'live_witnesses' => $this->live->receipt($witnesses)];
        ($target['assert'])();

        return compact('target', 'sources', 'plan', 'components', 'witnesses') + ['from' => $baseline, 'to' => $candidate,
            'authority' => $authority, 'hash' => $this->hashes->hash($plan)];
    }

    private function prepareRecovery(): array
    {
        $target = $this->target();
        $authority = $this->readAuthority();
        if ((int) $authority['managed'] !== 1) {
            throw new RuntimeException('NFL recovery requires existing managed authority.');
        }
        $receipt = $this->receiptForGeneration((int) $authority['generation']);
        if ($receipt['operation'] !== 'activation' || (int) $receipt['to_release_id'] !== (int) $authority['calculation_release_id']) {
            throw new RuntimeException('NFL recovery requires the current immutable activation receipt.');
        }
        $checks = new PredictionPersistenceChecks(DB::connection());
        $from = $this->row(new CalculationRelease, (int) $authority['calculation_release_id'], $checks);
        $to = $this->row(new CalculationRelease, (int) $receipt['recovery_release_id'], $checks);
        $baseline = $this->row(new CalculationRelease, (int) $receipt['from_release_id'], $checks);
        $this->runtime->assertCurrent(CalculationReleaseData::fromModel($to));
        if ($from->sport !== 'nfl' || $from->phase !== 'pregame' || ! in_array($from->status, ['approved', 'retired', 'invalidated'], true)
            || $to->status !== 'draft' || data_get($to->metadata, 'recovery.candidate_public_id') !== $from->public_id
            || data_get($to->metadata, 'recovery.baseline_public_id') !== $baseline->public_id
            || $to->configuration_hash !== $baseline->configuration_hash || $baseline->invalidated_at !== null || $baseline->invalidated_at_utc !== null) {
            throw new RuntimeException('NFL recovery target or original baseline differs from the approved activation receipt.');
        }
        if ($this->components([$to->id]) !== []) {
            throw new RuntimeException('NFL full-model recovery has unexpected components.');
        }
        $sources = [$from, $to, $baseline];
        $components = $this->components([$from->id, $to->id]);
        $witnesses = [];
        $plan = ['operation' => 'recovery', 'from_release_id' => $from->id, 'to_release_id' => $to->id, 'recovery_release_id' => $to->id,
            'authority' => $authority, 'qualified_code_revision' => config('app.code_version'), 'eligible' => true,
            'database_target' => $target['identity'],
            'activation_receipt_sha256' => $receipt['receipt_sha256'], 'source_sha256' => $this->fingerprint($sources),
            'components_sha256' => $this->hashes->hash($components), 'retain_managed_authority' => true];
        ($target['assert'])();

        return compact('target', 'sources', 'plan', 'components', 'witnesses', 'from', 'to', 'authority') + ['hash' => $this->hashes->hash($plan)];
    }

    private function apply(array $state, string $expectedHash, string $actor, string $reason, string $approvalReference): array
    {
        if (! hash_equals($state['hash'], $expectedHash)) {
            throw new RuntimeException('NFL transition inspected plan changed; review the current exact plan.');
        }
        $connection = DB::connection();
        $checks = new PredictionPersistenceChecks($connection);
        $checks->guardContext($state['target']['assert']);
        $final = (object) ['complete' => false, 'authority' => null, 'receipt_id' => null, 'receipt_sha256' => null];
        $authorityQuery = $connection->table(NflPregameReleaseAuthority::TABLE)->orderBy('id')->limit(2)->lockForUpdate();
        $componentQuery = $this->componentQuery([$state['from']->id, $state['to']->id, $state['plan']['recovery_release_id']])->lockForUpdate();
        $authoritySql = [$authorityQuery->toSql(), $connection->prepareBindings($authorityQuery->getBindings())];
        $componentSql = [$componentQuery->toSql(), $connection->prepareBindings($componentQuery->getBindings())];
        $receiptQuery = $connection->table(self::RECEIPTS)->where('id', 0)->limit(2)->lockForUpdate();
        $receiptSql = $receiptQuery->toSql();
        $currentSql = $this->currentWindowSql();
        $checks->guardCommit(function (PDO $pdo) use ($state, $final, $authoritySql, $componentSql, $receiptSql, $currentSql): void {
            if (! $final->complete) {
                throw new RuntimeException('NFL transition cannot physically commit an incomplete lifecycle/authority/receipt cohort.');
            }
            $rows = [];
            foreach ([$authoritySql, $componentSql] as [$sql, $bindings]) {
                $statement = $pdo->prepare($sql);
                $statement->execute($bindings);
                $rows[] = $statement->fetchAll(PDO::FETCH_ASSOC);
            }
            if (count($rows[0]) !== 1 || $rows[0][0] != $final->authority || $this->hashes->hash($rows[1]) !== $state['plan']['components_sha256']) {
                throw new RuntimeException('NFL transition authority or closed component cohort changed at physical commit.');
            }
            $this->live->assertCurrent($pdo, $state['witnesses']);
            if ($this->currentIds($pdo, $currentSql) !== [$state['to']->id]) {
                throw new RuntimeException('NFL transition requires the unique current release at physical commit.');
            }
            $statement = $pdo->prepare($receiptSql);
            $statement->execute([$final->receipt_id]);
            $receipts = $statement->fetchAll(PDO::FETCH_ASSOC);
            if (count($receipts) !== 1 || $this->receiptHash($receipts[0]) !== $final->receipt_sha256
                || $receipts[0]['receipt_sha256'] !== $final->receipt_sha256) {
                throw new RuntimeException('NFL immutable transition receipt changed at physical commit.');
            }
        });

        return $checks->transaction(function (int $depth) use ($state, $checks, $connection, $final, $actor, $reason, $approvalReference): array {
            $authority = $this->authority->lock($connection);
            if ($this->hashes->hash($authority) !== $this->hashes->hash($state['authority'])) {
                throw new RuntimeException('NFL transition authority changed during preparation.');
            }
            $sources = $state['sources'];
            // All transitions and publications hold authority before any release or source lock.
            $order = ['calculation_releases' => 0, 'model_runs' => 1, 'model_artifacts' => 2, 'feature_schemas' => 3, 'dataset_export_manifests' => 4];
            usort($sources, fn ($left, $right) => [$order[$left->getTable()], (string) $left->getKey()] <=> [$order[$right->getTable()], (string) $right->getKey()]);
            $locked = [];
            foreach ($sources as $expected) {
                $row = $this->row($expected->newInstance(), $expected->getKey(), $checks, true);
                if ($this->hashes->hash($row->getRawOriginal()) !== $this->hashes->hash($expected->getRawOriginal())) {
                    throw new RuntimeException('NFL transition protected source changed before locking.');
                }
                $locked[$row->getTable().':'.$row->getKey()] = $row;
                if ($row->getTable() !== 'calculation_releases' || ! in_array($row->id, [$state['from']->id, $state['to']->id], true)) {
                    $checks->watch($checks->planExisting($row), $row, $depth);
                }
            }
            if ($this->hashes->hash($this->components([$state['from']->id, $state['to']->id, $state['plan']['recovery_release_id']], true)) !== $state['plan']['components_sha256']) {
                throw new RuntimeException('NFL transition component cohort changed before mutation.');
            }
            $this->live->assertCurrent($connection->getPdo(), $state['witnesses']);
            $currentIds = $this->currentIds($connection->getPdo(), $this->currentWindowSql());
            if ($state['plan']['operation'] === 'activation' ? $currentIds !== [$state['from']->id]
                : ($currentIds !== [] && $currentIds !== [$state['from']->id])) {
                throw new RuntimeException('NFL transition current release window changed before mutation.');
            }
            $from = $locked['calculation_releases:'.$state['from']->id];
            $to = $locked['calculation_releases:'.$state['to']->id];
            $now = CarbonImmutable::now('UTC');
            $local = $now->setTimezone((string) config('app.timezone', 'UTC'));
            if ($from->status === 'approved') {
                $from = $this->persist($from, ['status' => 'retired', 'retired_at' => $local, 'retired_at_utc' => $now], $checks, $depth);
            } else {
                $checks->watch($checks->planExisting($from), $from, $depth);
            }
            $to = $this->persist($to, ['status' => 'approved', 'effective_at' => $local, 'effective_at_utc' => $now,
                'approved_at' => $local, 'approved_at_utc' => $now, 'approved_by' => $actor, 'approval_reason' => $reason], $checks, $depth);
            $generation = (int) $authority['generation'] + 1;
            if ($generation > 4294967295) {
                throw new RuntimeException('NFL managed authority generation is exhausted.');
            }
            $next = ['id' => 1, 'managed' => 1, 'generation' => $generation, 'calculation_release_id' => $to->id,
                'changed_at_utc' => $now->format('Y-m-d H:i:s.u'), 'actor' => $actor, 'reason' => $reason];
            if ($connection->table(NflPregameReleaseAuthority::TABLE)->where('id', 1)->update(array_diff_key($next, ['id' => true])) !== 1) {
                throw new RuntimeException('NFL transition authority update was not acknowledged.');
            }
            $receipt = ['public_id' => (string) Str::ulid(), 'operation' => $state['plan']['operation'], 'generation' => $generation,
                'from_release_id' => $from->id, 'to_release_id' => $to->id, 'recovery_release_id' => $state['plan']['recovery_release_id'],
                'plan_sha256' => $state['hash'], 'source_revision' => config('app.code_version'), 'approval_reference' => $approvalReference,
                'actor' => $actor, 'reason' => $reason, 'occurred_at_utc' => $now->format('Y-m-d H:i:s.u'),
                'evidence' => $this->hashes->encode(['format' => 'nfl-transition-evidence-json-v1', 'sha256' => $state['hash'],
                    'document_json' => $this->hashes->encode($state['plan'])])];
            $receipt['receipt_sha256'] = $this->receiptHash($receipt);
            $receiptId = $connection->table(self::RECEIPTS)->insertGetId($receipt);
            $final->receipt_id = $receiptId;
            $final->receipt_sha256 = $receipt['receipt_sha256'];
            $final->authority = $next;
            $final->complete = true;

            return ['status' => 'applied_'.$state['plan']['operation'], 'generation' => $generation, 'active_release_id' => $to->id,
                'receipt_id' => $receiptId, 'receipt_public_id' => $receipt['public_id'], 'receipt_sha256' => $receipt['receipt_sha256'],
                'plan_sha256' => $state['hash'], 'artifact_promotion_changed' => false, 'customer_messages_sent' => false];
        });
    }

    private function persist(CalculationRelease $release, array $changes, PredictionPersistenceChecks $checks, int $depth): CalculationRelease
    {
        $release->fill($changes);
        $expected = $release->getAttributes();
        unset($expected['updated_at']);
        if ($release->save() !== true) {
            throw new RuntimeException('NFL coordinated lifecycle write was cancelled.');
        }
        $fresh = $this->row(new CalculationRelease, $release->id, $checks, true);
        $actual = $fresh->getRawOriginal();
        unset($actual['updated_at']);
        if ($actual !== $expected) {
            throw new RuntimeException('NFL coordinated lifecycle write changed its frozen definition or intended clocks.');
        }
        $checks->watch($checks->planExisting($fresh), $fresh, $depth);

        return $fresh;
    }

    private function target(): array
    {
        $connection = DB::connection();
        $pdo = $connection->getPdo();
        if ($connection->transactionLevel() !== 0 || $pdo->inTransaction() || ! in_array($connection->getDriverName(), ['mysql', 'sqlite'], true)
            || preg_match('/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/D', (string) config('app.code_version')) !== 1) {
            throw new RuntimeException('NFL transition requires standalone preparation on a qualified supported primary source.');
        }
        $context = [$connection->getConfig(), $connection->getTablePrefix(), DB::getDefaultConnection(), config('app.code_version'),
            config('app.timezone'), config('ml.promotion'), config('nfl'), config('nfl_ml.canonical_activation')];
        $identityService = app(EloWriteTargetIdentity::class);
        $identity = $identityService->describeOwned($connection, $pdo);
        $clock = $connection->getDriverName() === 'mysql'
            ? $pdo->query('SELECT @@session.time_zone AS tz, @@session.transaction_isolation AS isolation_mode')->fetch(PDO::FETCH_ASSOC) : null;
        $assert = function () use ($connection, $pdo, $context, $identityService, $identity, $clock): void {
            if (DB::connection() !== $connection || $connection->getRawPdo() !== $pdo
                || $context !== [$connection->getConfig(), $connection->getTablePrefix(), DB::getDefaultConnection(), config('app.code_version'),
                    config('app.timezone'), config('ml.promotion'), config('nfl'), config('nfl_ml.canonical_activation')]) {
                throw new RuntimeException('NFL transition qualification policy, SQL target or clock context changed.');
            }
            if ($identityService->describeOwned($connection, $pdo) !== $identity || ($clock !== null
                && $pdo->query('SELECT @@session.time_zone AS tz, @@session.transaction_isolation AS isolation_mode')->fetch(PDO::FETCH_ASSOC) !== $clock)) {
                throw new RuntimeException('NFL transition physical database identity or SQL clock session changed.');
            }
        };

        return compact('assert', 'identity');
    }

    private function readAuthority(): array
    {
        $rows = DB::table(NflPregameReleaseAuthority::TABLE)->useWritePdo()->orderBy('id')->limit(2)->get()->map(fn ($row) => (array) $row)->all();
        if (count($rows) !== 1 || (int) $rows[0]['id'] !== 1) {
            throw new RuntimeException('NFL transition authority singleton is missing or ambiguous.');
        }
        $row = $rows[0];
        if ((int) $row['managed'] === 0) {
            if ((int) $row['generation'] !== 0 || $row['calculation_release_id'] !== null || DB::table(self::RECEIPTS)->useWritePdo()->exists()) {
                throw new RuntimeException('NFL transition cannot reset recorded managed authority to legacy mode.');
            }
        } else {
            $receipt = $this->receiptForGeneration((int) $row['generation']);
            if ((int) $receipt['to_release_id'] !== (int) $row['calculation_release_id']) {
                throw new RuntimeException('NFL managed authority differs from its immutable transition receipt.');
            }
        }

        return $row;
    }

    private function receiptForGeneration(int $generation): array
    {
        $query = DB::table(self::RECEIPTS)->useWritePdo()->where('generation', $generation);
        $length = DB::connection()->getDriverName() === 'mysql' ? 'OCTET_LENGTH(evidence)' : 'length(CAST(evidence AS BLOB))';
        $row = $query->whereRaw($length.' <= 2097152')->first();
        if ($row === null || $row->receipt_sha256 !== $this->receiptHash((array) $row)) {
            throw new RuntimeException('NFL transition receipt is missing, oversized or inconsistent.');
        }

        return (array) $row;
    }

    private function receiptHash(array $row): string
    {
        unset($row['id'], $row['receipt_sha256']);
        foreach (['generation', 'from_release_id', 'to_release_id', 'recovery_release_id'] as $key) {
            $row[$key] = (int) $row[$key];
        }
        JsonAllocationBudget::inspect($row['evidence'], 2097152, 50000, 32);
        $row['evidence'] = json_decode($row['evidence'], true, 32, JSON_THROW_ON_ERROR);
        $document = $row['evidence']['document_json'] ?? null;
        if (($row['evidence']['format'] ?? null) !== 'nfl-transition-evidence-json-v1' || ! is_string($document)
            || ($row['evidence']['sha256'] ?? null) !== $row['plan_sha256']
            || hash('sha256', $document) !== $row['plan_sha256']) {
            throw new RuntimeException('NFL transition receipt does not preserve the exact reviewed evidence document.');
        }
        JsonAllocationBudget::inspect($document, 2097152, 50000, 32);

        return $this->hashes->hash($row);
    }

    private function activationEnabled(): bool
    {
        return config('nfl_ml.canonical_activation.enabled', false) === true
            && config('nfl_ml.canonical_activation.qualified_code_revision') === config('app.code_version');
    }

    private function currentWindowSql(): array
    {
        $query = DB::table('calculation_releases')->where('sport', 'nfl')->where('phase', 'pregame')
            ->whereIn('status', ['approved', 'retired'])->whereNull('invalidated_at')->whereNull('invalidated_at_utc')
            ->whereRaw('((effective_at_utc IS NOT NULL AND effective_at_utc <= ?) OR (effective_at_utc IS NULL AND effective_at IS NOT NULL AND effective_at <= ?))', ['', ''])
            ->whereRaw('((retired_at_utc IS NOT NULL AND retired_at_utc > ?) OR (retired_at_utc IS NULL AND (retired_at IS NULL OR retired_at > ?)))', ['', ''])
            ->select('id')->orderBy('id')->limit(2)->lockForUpdate();

        return [$query->toSql(), DB::connection()->prepareBindings($query->getBindings())];
    }

    private function currentIds(PDO $pdo, array $query): array
    {
        $now = CarbonImmutable::now('UTC');
        $utc = $now->format('Y-m-d H:i:s.u');
        $local = $now->setTimezone((string) config('app.timezone', 'UTC'))->format('Y-m-d H:i:s');
        $bindings = $query[1];
        array_splice($bindings, -4, 4, [$utc, $local, $utc, $local]);
        $statement = $pdo->prepare($query[0]);
        $statement->execute($bindings);

        return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    private function assertRequest(string $hash, string $actor, string $reason, string $reference): void
    {
        if (preg_match('/\A[a-f0-9]{64}\z/D', $hash) !== 1) {
            throw new RuntimeException('NFL transition requires an exact reviewed plan hash.');
        }
        foreach ([[$actor, 255], [$reason, 1024], [$reference, 1024]] as [$value, $maximum]) {
            if (trim((string) $value) === '' || strlen((string) $value) > $maximum || ! mb_check_encoding((string) $value, 'UTF-8')) {
                throw new RuntimeException('NFL transition requires bounded actor, reason and explicit user approval reference.');
            }
        }
    }

    private function review(array $state): array
    {
        return ['status' => 'transition_inspection_only', 'plan' => $state['plan'], 'plan_sha256' => $state['hash'],
            'eligible' => $state['plan']['eligible'], 'mutations' => false, 'approval_granted' => false];
    }

    private function fingerprint(array $sources): string
    {
        return $this->hashes->hash(array_map(fn ($row) => [$row->getTable(), $row->getKey(), $row->getRawOriginal()], $sources));
    }

    private function row(Model $model, mixed $id, PredictionPersistenceChecks $checks, bool $lock = false): Model
    {
        $row = $model->newQuery()->useWritePdo()->whereKey($id)->select($checks->existingSelection($model))
            ->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail();
        $checks->assertHydrated($row);

        return $row;
    }

    private function publicRow(Model $model, string $publicId, PredictionPersistenceChecks $checks): Model
    {
        return $this->row($model, $model->newQuery()->useWritePdo()->where('public_id', $publicId)->soleValue('id'), $checks);
    }

    private function componentQuery(array $releaseIds): Builder
    {
        $length = DB::connection()->getDriverName() === 'mysql' ? 'OCTET_LENGTH(configuration)' : 'length(CAST(configuration AS BLOB))';

        return DB::table('calculation_release_components')->useWritePdo()->whereIn('calculation_release_id', array_values(array_unique($releaseIds)))
            ->select(['id', 'calculation_release_id', 'model_artifact_id', 'component_type', 'role', 'market_type', 'weight', 'created_at', 'updated_at'])
            ->selectRaw('CASE WHEN '.$length.' <= 65536 THEN configuration ELSE NULL END AS configuration')
            ->orderBy('calculation_release_id')->orderBy('id')->limit(5);
    }

    private function components(array $ids, bool $lock = false): array
    {
        $rows = $this->componentQuery($ids)->when($lock, fn ($query) => $query->lockForUpdate())->get()->map(fn ($row) => (array) $row)->all();
        if (count($rows) > 3 || collect($rows)->contains(fn ($row) => $row['configuration'] === null)) {
            throw new RuntimeException('NFL transition component inventory is unsupported or oversized.');
        }

        return $rows;
    }
}
