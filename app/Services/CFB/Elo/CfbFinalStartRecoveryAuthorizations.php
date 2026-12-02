<?php

namespace App\Services\CFB\Elo;

use App\Exceptions\EloAdmissionRefused;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Sports\Elo\EloSqlClockPolicy;
use App\Services\Sports\Elo\EloWriteTargetIdentity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PDO;

/** Explicit clock-authorization requests only. Never approves a scientific release or changes source clocks. */
final class CfbFinalStartRecoveryAuthorizations
{
    public function __construct(private readonly CfbFinalStartPreviewAdmission $previews,
        private readonly CfbFinalStartPlanAdmission $plans,
        private readonly CfbCurrentReleaseAuthority $authority,
        private readonly EloSqlClockPolicy $clocks,
        private readonly EloWriteTargetIdentity $targets,
        private readonly CanonicalPayloadHasher $hasher,
        private readonly CfbFinalStartRecoveryStore $records) {}

    public function authorize(array $preview, string $expectedHash, array $releaseExpectation, string $actor, string $reason): array
    {
        $actor = trim($actor);
        $reason = trim($reason);
        if ($actor === '' || strlen($actor) > 100 || $reason === '' || strlen($reason) > 2000) {
            $this->refuse();
        }
        $preview = $this->previews->validateFresh($preview, $expectedHash);
        $expected = CfbCurrentReleaseExpectation::fromArray($releaseExpectation)->toArray();
        if ($expected['write_target_fingerprint'] !== $preview['linked_review']['write_target']['fingerprint']) {
            $this->refuse();
        }
        $connection = DB::connection();
        $pdo = $connection->getPdo();
        $clock = $this->clocks->capturePrimary($connection);
        $prepared = $this->authority->prepare($expected, CfbEloExecutionProfile::prospectiveFinalRecovery());

        return $this->authority->runPrepared($prepared, function () use ($preview, $expectedHash, $expected, $actor, $reason, $connection, $pdo, $clock): array {
            $assertOwner = function () use ($connection, $pdo, $clock, $expected): void {
                if (DB::connection() !== $connection || $connection->getRawPdo() !== $pdo
                    || $connection->transactionLevel() !== 1 || ! $pdo->inTransaction()
                    || $this->targets->describeOwned($connection, $pdo)['fingerprint'] !== $expected['write_target_fingerprint']) {
                    $this->refuse();
                }
                $this->clocks->assertUnchanged($clock, $connection);
            };
            $assertOwner();
            $plan = $preview['linked_review']['original_plan'];
            $this->plans->validate($plan, $plan['plan_hash']);
            $payload = ['policy' => 'independent-final-start-clock-authorization-v1',
                'actor' => $actor, 'reason' => $reason, 'release_expectation' => $expected, 'preview' => $preview];
            $query = $connection->table('cfb_final_start_recovery_records')->select(['id', 'record_hash', 'authorization_id', 'created_at_utc'])
                ->selectRaw('CASE WHEN '.($connection->getDriverName() === 'mysql' ? 'OCTET_LENGTH(payload)' : 'length(CAST(payload AS BLOB))').' <= 524288 THEN payload ELSE NULL END AS payload')
                ->where('preview_hash', $expectedHash)->where('record_kind', 'authorization')->lockForUpdate()->limit(2);
            $statement = $pdo->prepare($query->toSql());
            $statement->execute($connection->prepareBindings($query->getBindings()));
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
            $assertOwner();
            if (count($rows) > 1) {
                $this->refuse();
            }
            if ($rows !== []) {
                $stored = $this->decode($rows[0]['payload']);
                if ($rows[0]['authorization_id'] !== null || ! is_string($stored['recorded_at_utc'] ?? null)
                    || CarbonImmutable::parse($rows[0]['created_at_utc'], 'UTC')->format('Y-m-d\TH:i:s.u\Z') !== $stored['recorded_at_utc']
                    || ! hash_equals($rows[0]['record_hash'], $this->recordHash($expectedHash, $stored))
                    || $this->hasher->encode(array_diff_key($stored, ['recorded_at_utc' => true])) !== $this->hasher->encode($payload)) {
                    $this->refuse();
                }

                $this->plans->validate($plan, $plan['plan_hash']);
                $assertOwner();

                return ['id' => (int) $rows[0]['id'], 'record_hash' => $rows[0]['record_hash'], 'payload' => json_decode($this->hasher->encode($stored), true, 32, JSON_THROW_ON_ERROR)];
            }
            $now = CarbonImmutable::now('UTC');
            $payload['recorded_at_utc'] = $now->format('Y-m-d\TH:i:s.u\Z');
            $encoded = $this->hasher->encode($payload);
            if (strlen($encoded) > 524288) {
                $this->refuse();
            }
            $hash = $this->recordHash($expectedHash, $payload);
            $statement = $pdo->prepare('INSERT INTO '.$connection->getQueryGrammar()->wrapTable('cfb_final_start_recovery_records')
                .' (preview_hash,record_kind,authorization_id,record_hash,payload,created_at_utc) VALUES (?,?,?,?,?,?)');
            if ($statement->execute([$expectedHash, 'authorization', null, $hash, $encoded, $now->format('Y-m-d H:i:s.u')]) !== true
                || $statement->rowCount() !== 1) {
                $this->refuse();
            }
            $id = (int) $pdo->lastInsertId();
            $assertOwner();
            // Reuse the bounded physical reader, including its stored UTC timestamp/hash checks.
            $record = $this->records->read($connection, $pdo, $id, 'shared', $assertOwner);
            if ($record === null || $record['preview_hash'] !== $expectedHash || $record['record_kind'] !== 'authorization'
                || $record['authorization_id'] !== null || $record['record_hash'] !== $hash
                || $this->hasher->encode($record['payload']) !== $encoded) {
                $this->refuse();
            }
            $this->plans->validate($plan, $plan['plan_hash']);
            $assertOwner();

            return ['id' => $record['id'], 'record_hash' => $record['record_hash'], 'payload' => $record['payload']];
        });
    }

    private function decode(mixed $value): array
    {
        if (! is_string($value) || strlen($value) > 524288) {
            $this->refuse();
        }
        $decoded = json_decode($value, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            $this->refuse();
        }

        return $decoded;
    }

    private function recordHash(string $previewHash, array $payload): string
    {
        return $this->hasher->hash(['record_kind' => 'authorization', 'preview_hash' => $previewHash,
            'authorization_id' => null, 'payload' => $payload]);
    }

    private function refuse(): never
    {
        throw new EloAdmissionRefused('cfb_final_start_authorization_refused', [], []);
    }
}
