<?php

namespace App\Services\CFB\Elo;

use App\Exceptions\EloAdmissionRefused;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Sports\Elo\EloSqlClockPolicy;
use App\Services\Sports\Elo\EloWriteTargetIdentity;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PDO;
use Throwable;

/** Applies only an independently stored authorization; never approves, fetches, rebuilds or publishes. */
final class CfbFinalStartRecoveryApply
{
    public function __construct(private readonly CfbFinalStartRecoveryStore $records,
        private readonly CfbFinalStartRecoverySources $sources,
        private readonly CfbFinalStartPreviewAdmission $previews,
        private readonly CfbFinalStartObservation $observations,
        private readonly CfbCurrentReleaseAuthority $authority,
        private readonly EloSqlClockPolicy $clocks,
        private readonly EloWriteTargetIdentity $targets,
        private readonly CanonicalPayloadHasher $hasher) {}

    public function apply(int $authorizationId, string $expectedAuthorizationHash, string $actor, string $reason): array
    {
        [$actor, $reason] = $this->actor($actor, $reason);
        [$connection, $pdo, $clock] = $this->fresh();
        $outside = fn () => $this->owner($connection, $pdo, $clock, 0);
        $authorization = $this->authorization($this->records->read($connection, $pdo, $authorizationId, 'none', $outside), $expectedAuthorizationHash);
        $preview = $this->previews->validateStored($authorization['payload']['preview'], $authorization['preview_hash']);
        $expected = CfbCurrentReleaseExpectation::fromArray($authorization['payload']['release_expectation'])->toArray();
        if ($expected['write_target_fingerprint'] !== $preview['linked_review']['write_target']['fingerprint']) {
            $this->refuse();
        }
        $prepared = $this->authority->prepare($expected, CfbEloExecutionProfile::prospectiveFinalRecovery());

        return $this->authority->runPrepared($prepared, function () use ($connection, $pdo, $clock, $authorization, $preview, $expected, $actor, $reason): array {
            $owner = fn () => $this->owner($connection, $pdo, $clock, 1, $expected['write_target_fingerprint']);
            $owner();
            $this->previews->validateStored($preview, $authorization['preview_hash']);
            $locked = $this->authorization($this->records->read($connection, $pdo, $authorization['id'], 'shared', $owner), $authorization['record_hash']);
            if ($this->records->find($connection, $pdo, $locked['preview_hash'], 'revocation', 'shared', $owner) !== null) {
                $this->refuse();
            }
            $existing = $this->records->find($connection, $pdo, $locked['preview_hash'], 'applied', 'shared', $owner);
            if ($existing !== null) {
                if ($existing['authorization_id'] !== $locked['id']) {
                    $this->refuse();
                }

                $this->previews->validateStored($preview, $locked['preview_hash']);
                $owner();

                return ['status' => 'already_applied', 'receipt' => $existing];
            }
            $before = $this->sources->locked($connection, $pdo, $preview, $owner);
            $this->before($before, $preview);
            foreach ($preview['changes'] as $change) {
                if ($change['event']['before'] !== null) {
                    $this->sources->update($connection, $pdo, 'sport_events', (int) $change['event']['before']['id'], $change['event']['patch'], $owner);
                }
            }
            foreach ($preview['changes'] as $change) {
                $this->sources->update($connection, $pdo, 'cfb_games', $change['game_id'], $change['game']['patch'], $owner);
            }
            $after = $this->sources->locked($connection, $pdo, $preview, $owner);
            $this->after($after, $before, $preview);
            $receipt = $this->records->append($connection, $pdo, 'applied', $locked['preview_hash'], $locked['id'],
                ['policy' => 'owned-final-start-clock-apply-v1', 'authorization_record_hash' => $locked['record_hash'],
                    'actor' => $actor, 'reason' => $reason, 'release_expectation' => $expected,
                    'historical_pregame_availability' => false, 'before' => $before, 'after' => $after], $owner);
            // Audit triggers and same-transaction substitutions are checked before acknowledgment.
            $this->after($this->sources->locked($connection, $pdo, $preview, $owner), $before, $preview);
            $this->authorization($this->records->read($connection, $pdo, $locked['id'], 'shared', $owner), $locked['record_hash']);
            if ($this->records->find($connection, $pdo, $locked['preview_hash'], 'revocation', 'shared', $owner) !== null) {
                $this->refuse();
            }
            $this->previews->validateStored($preview, $locked['preview_hash']);
            $owner();

            return ['status' => 'applied', 'receipt' => $receipt];
        });
    }

    public function revoke(int $authorizationId, string $expectedAuthorizationHash, string $actor, string $reason): array
    {
        [$actor, $reason] = $this->actor($actor, $reason);
        [$connection, $pdo, $clock] = $this->fresh();
        try {
            $connection->beginTransaction();
            $owner = fn () => $this->owner($connection, $pdo, $clock, 1);
            $owner();
            $auth = $this->authorization($this->records->read($connection, $pdo, $authorizationId, 'exclusive', $owner), $expectedAuthorizationHash);
            if ($this->targets->describeOwned($connection, $pdo)['fingerprint'] !== $auth['payload']['release_expectation']['write_target_fingerprint']) {
                $this->refuse();
            }
            if ($this->records->find($connection, $pdo, $auth['preview_hash'], 'applied', 'shared', $owner) !== null) {
                $this->refuse();
            }
            $row = $this->records->find($connection, $pdo, $auth['preview_hash'], 'revocation', 'shared', $owner)
                ?? $this->records->append($connection, $pdo, 'revocation', $auth['preview_hash'], $auth['id'],
                    ['policy' => 'independent-final-start-clock-revocation-v1', 'authorization_record_hash' => $auth['record_hash'],
                        'actor' => $actor, 'reason' => $reason], $owner);
            if ($row['authorization_id'] !== $auth['id']) {
                $this->refuse();
            }
            $owner();
            $connection->commit();

            return $row;
        } catch (Throwable $error) {
            try {
                if ($connection->getRawPdo() === $pdo && $connection->transactionLevel() > 0) {
                    $connection->rollBack(0);
                } elseif ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            } catch (Throwable) {
                // Preserve the original failure; cleanup below owns only this fresh entry.
            }
            if ($connection->getRawPdo() !== $pdo || $connection->transactionLevel() !== 0 || $pdo->inTransaction()) {
                try {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    $connection->disconnect();
                    if (app()->bound('db.transactions')) {
                        app('db.transactions')->rollback($connection->getName(), 0);
                    }
                } catch (Throwable) {
                    // Never acknowledge an uncertain revocation outcome.
                }
            }
            throw $error;
        }
    }

    private function fresh(): array
    {
        $connection = DB::connection();
        $pdo = $connection->getPdo();
        if ($connection->transactionLevel() !== 0 || $pdo->inTransaction()) {
            $this->refuse();
        }
        $clock = $this->clocks->capturePrimary($connection);
        $this->owner($connection, $pdo, $clock, 0);

        return [$connection, $pdo, $clock];
    }

    private function owner(Connection $connection, PDO $pdo, object $clock, int $depth, ?string $target = null): void
    {
        if (DB::connection() !== $connection || $connection->getRawPdo() !== $pdo || $connection->getTablePrefix() !== ''
            || $connection->transactionLevel() !== $depth || $pdo->inTransaction() !== ($depth > 0)) {
            $this->refuse();
        }
        $this->clocks->assertUnchanged($clock, $connection);
        if ($target !== null && $this->targets->describeOwned($connection, $pdo)['fingerprint'] !== $target) {
            $this->refuse();
        }
    }

    private function authorization(?array $row, string $hash): array
    {
        if ($row === null || $row['record_kind'] !== 'authorization' || $row['authorization_id'] !== null
            || preg_match('/\A[a-f0-9]{64}\z/D', $hash) !== 1 || ! hash_equals($row['record_hash'], $hash)
            || ($row['payload']['policy'] ?? null) !== 'independent-final-start-clock-authorization-v1') {
            $this->refuse();
        }

        return $row;
    }

    private function before(array $rows, array $preview): void
    {
        foreach ($preview['linked_review']['original_plan']['items'] as $offset => $item) {
            $id = $item['source']['id'];
            if (! hash_equals($item['source_preimage_hash'], $this->hasher->hash($rows['games'][$id]))) {
                $this->refuse();
            }
            $event = $preview['linked_review']['event_sources'][$offset];
            $physical = $event['event_source'] === null ? null : ($rows['events'][$event['event_source']['id']] ?? null);
            if (! hash_equals($event['event_source_hash'], $this->hasher->hash($physical))) {
                $this->refuse();
            }
        }
    }

    private function after(array $rows, array $before, array $preview): void
    {
        if ($rows['game_timestamps'] !== $before['game_timestamps']) {
            $this->refuse();
        }
        foreach ($preview['changes'] as $change) {
            $game = $rows['games'][$change['game_id']];
            $raw = $game['kickoff_observation'];
            if (! is_string($raw) || strlen($raw) > 1024) {
                $this->refuse();
            }
            $receipt = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
            $this->observations->validateReceipt($game, $receipt);
            $game['kickoff_observation'] = $receipt;
            if ($change['game']['source_postimage_hash_policy'] !== CfbFinalStartMutationPreview::POSTIMAGE_HASH_POLICY
                || ! hash_equals($change['game']['source_postimage_hash'], $this->hasher->hash([
                    'policy' => CfbFinalStartMutationPreview::POSTIMAGE_HASH_POLICY, 'source' => $game]))) {
                $this->refuse();
            }
            $event = $change['event']['after'] === null ? null : ($rows['events'][$change['event']['after']['id']] ?? null);
            if (! hash_equals($change['event']['postimage_hash'], $this->hasher->hash($event))) {
                $this->refuse();
            }
        }
    }

    private function actor(string $actor, string $reason): array
    {
        $actor = trim($actor);
        $reason = trim($reason);
        if ($actor === '' || strlen($actor) > 100 || $reason === '' || strlen($reason) > 2000) {
            $this->refuse();
        }

        return [$actor, $reason];
    }

    private function refuse(): never
    {
        throw new EloAdmissionRefused('cfb_final_start_owned_apply_refused', [], []);
    }
}
