<?php

namespace App\Services\CFB\Elo;

use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\Game;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Support\CFB\CfbGameStart;
use Carbon\CarbonImmutable;
use Throwable;

/** Pure immutable review-document validation. No target lookup, cache, PDO, apply or approval. */
final class CfbFinalStartPlanAdmission
{
    public const MAX_BYTES = 65536;

    public function __construct(private readonly CanonicalPayloadHasher $hasher,
        private readonly CfbFinalStartObservation $observations) {}

    public function validate(array $plan, string $expectedPlanHash): array
    {
        $this->bounded($plan);
        $keys = ['schema', 'status', 'clock_policy', 'database_target', 'created_at_utc',
            'review_expires_at_utc', 'requested_ids', 'items', 'historical_pregame_availability',
            'apply_available', 'plan_hash'];
        $this->keys($plan, $keys);
        if (($plan['schema'] ?? null) !== 'cfb-final-start-recovery-plan-v1'
            || $plan['status'] !== 'review_required_no_apply_available'
            || $plan['clock_policy'] !== CfbFinalStartObservation::POLICY
            || $plan['historical_pregame_availability'] !== false || $plan['apply_available'] !== false
            || ! $this->hash($expectedPlanHash) || ! $this->hash($plan['plan_hash'])
            || ! hash_equals($expectedPlanHash, $plan['plan_hash'])
            || ! hash_equals($expectedPlanHash, $this->hasher->hash(array_diff_key($plan, ['plan_hash' => true])))) {
            $this->refuse('cfb_final_start_review_document_invalid');
        }
        $created = $this->instant($plan['created_at_utc']);
        $expires = $this->instant($plan['review_expires_at_utc']);
        $now = CarbonImmutable::now('UTC');
        if ($created->greaterThan($now) || $expires->lessThan($now)
            || $created->addMinutes(10)->format('Y-m-d\TH:i:s.u\Z') !== $plan['review_expires_at_utc']) {
            $this->refuse('cfb_final_start_review_document_stale_or_future');
        }
        $target = $plan['database_target'];
        if (! is_array($target) || ! in_array($target['driver'] ?? null, ['sqlite', 'mysql'], true)) {
            $this->refuse('cfb_final_start_review_target_invalid');
        }
        $this->keys($target, $target['driver'] === 'mysql' ? ['driver', 'database', 'server_uuid'] : ['driver', 'database']);
        foreach ($target as $value) {
            if (! is_string($value) || $value === '' || strlen($value) > 256 || str_contains($value, "\0")) {
                $this->refuse('cfb_final_start_review_target_invalid');
            }
        }
        if ($target['driver'] === 'mysql' && preg_match('/\A[0-9a-fA-F]{8}(?:-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}\z/D', $target['server_uuid']) !== 1) {
            $this->refuse('cfb_final_start_review_target_invalid');
        }
        $ids = $plan['requested_ids'];
        if (! is_array($ids) || ! array_is_list($ids) || count($ids) < 1 || count($ids) > 10
            || ! is_array($plan['items']) || ! array_is_list($plan['items']) || count($plan['items']) !== count($ids)) {
            $this->refuse('cfb_final_start_review_ids_invalid');
        }
        $previous = 0;
        foreach ($ids as $id) {
            if (! is_int($id) || $id <= $previous) {
                $this->refuse('cfb_final_start_review_ids_invalid');
            }
            $previous = $id;
        }
        foreach ($plan['items'] as $offset => $item) {
            if (! is_array($item)) {
                $this->refuse('cfb_final_start_review_item_invalid');
            }
            $this->keys($item, ['source', 'source_preimage_hash', 'clock_status', 'is_final', 'proposed_observation', 'operation']);
            if (! is_array($item['source']) || ($item['source']['id'] ?? null) !== $ids[$offset]
                || $item['is_final'] !== true || ! is_string($item['clock_status']) || strlen($item['clock_status']) > 64
                || ! $this->hash($item['source_preimage_hash'])
                || ! hash_equals($item['source_preimage_hash'], $this->hasher->hash($item['source']))
                || ! in_array($item['operation'], ['unchanged', 'review_required'], true)
                || ! is_array($item['proposed_observation'])) {
                $this->refuse('cfb_final_start_review_item_invalid');
            }
            $this->keys($item['source'], ['id', 'espn_event_id', 'season', 'week', 'season_type', 'status',
                'home_team_id', 'away_team_id', 'home_score', 'away_score', 'game_date', 'game_time',
                'neutral_site', 'sport_event_id', 'kickoff_observation', 'home_provider_team_id', 'away_provider_team_id']);
            foreach ($item['source'] as $field => $value) {
                $limit = $field === 'kickoff_observation' ? 1024 : 32;
                if ((! is_null($value) && ! is_scalar($value)) || (is_string($value) && strlen($value) > $limit)) {
                    $this->refuse('cfb_final_start_review_source_projection_budget');
                }
            }
            $legacyClock = new Game;
            $legacyClock->setRawAttributes($item['source'], true);
            if ($item['clock_status'] !== CfbGameStart::status($legacyClock)) {
                $this->refuse('cfb_final_start_review_clock_disposition_invalid');
            }
            $this->observations->sourceFacts($item['source']);
            $receipt = $this->observations->validateReceipt($item['source'], $item['proposed_observation']);
            foreach ($this->observations->sourceFacts($item['source']) as $key => $value) {
                if ($receipt['facts'][$key] !== $value) {
                    $this->refuse('cfb_final_start_review_fact_mismatch');
                }
            }
            $existing = $item['source']['kickoff_observation'] ?? null;
            $decoded = null;
            if (is_string($existing) && strlen($existing) <= 1024) {
                try {
                    $decoded = json_decode($existing, true, 8, JSON_THROW_ON_ERROR);
                } catch (Throwable) {
                    // Malformed retained preimage is visible, not silently converted into a receipt.
                }
            }
            $sameReceipt = is_array($decoded) && $this->hasher->encode($decoded) === $this->hasher->encode($receipt);
            $observed = $this->instant($receipt['first_observed_at_utc']);
            // Receipt newness, not whether its calendar carriers need repair, controls acquisition freshness.
            if ($observed->greaterThan($now) || $observed->greaterThan($expires)
                || (! $sameReceipt && $observed->lessThan($created))) {
                $this->refuse('cfb_final_start_review_acquisition_invalid');
            }
            $unchanged = $sameReceipt && $this->observations->carriersMatch($item['source'], $receipt);
            if (($item['operation'] === 'unchanged') !== $unchanged) {
                $this->refuse('cfb_final_start_review_operation_mismatch');
            }
        }

        // Remains a scalar review document. Physical target/source checks belong to later owned apply.
        return $plan;
    }

    private function bounded(array $plan): void
    {
        $stack = [[$plan, 0]];
        $nodes = 0;
        $bytes = 0;
        while ($stack !== []) {
            [$value, $depth] = array_pop($stack);
            if ($depth > 16 || ++$nodes > 4096) {
                $this->refuse('cfb_final_start_review_structure_budget');
            }
            if (is_array($value)) {
                foreach ($value as $key => $child) {
                    if (is_string($key)) {
                        $bytes += strlen($key);
                        if (strlen($key) > 128) {
                            $this->refuse('cfb_final_start_review_scalar_budget');
                        }
                    }
                    if (count($stack) >= 4096) {
                        $this->refuse('cfb_final_start_review_structure_budget');
                    }
                    $stack[] = [$child, $depth + 1];
                }
            } elseif (is_string($value)) {
                $bytes += strlen($value);
                if (strlen($value) > 4096) {
                    $this->refuse('cfb_final_start_review_scalar_budget');
                }
            } elseif (! is_null($value) && ! is_bool($value) && ! is_int($value)
                && (! is_float($value) || ! is_finite($value))) {
                $this->refuse('cfb_final_start_review_scalar_type');
            }
            if ($bytes > self::MAX_BYTES) {
                $this->refuse('cfb_final_start_review_scalar_budget');
            }
        }
        if (strlen($this->hasher->encode($plan)) + 1 > self::MAX_BYTES) {
            $this->refuse('cfb_final_start_review_document_budget');
        }
    }

    private function keys(array $value, array $keys): void
    {
        $actual = array_keys($value);
        sort($actual);
        sort($keys);
        if ($actual !== $keys) {
            $this->refuse('cfb_final_start_review_shape_invalid');
        }
    }

    private function instant(mixed $value): CarbonImmutable
    {
        if (! is_string($value) || preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z\z/D', $value) !== 1) {
            $this->refuse('cfb_final_start_review_time_invalid');
        }
        try {
            $instant = CarbonImmutable::createFromFormat('!Y-m-d\TH:i:s.u\Z', $value, 'UTC');
        } catch (Throwable) {
            $this->refuse('cfb_final_start_review_time_invalid');
        }
        if ($instant === false || $instant->format('Y-m-d\TH:i:s.u\Z') !== $value) {
            $this->refuse('cfb_final_start_review_time_invalid');
        }

        return $instant;
    }

    private function hash(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/D', $value) === 1;
    }

    private function refuse(string $reason): never
    {
        throw new EloAdmissionRefused($reason, [], []);
    }
}
