<?php

namespace App\Services\CFB\Elo;

use App\Exceptions\EloAdmissionRefused;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Sports\Elo\EloSqlClockPolicy;

/** Fresh exact-preview admission and pure stored-preview validation for owned recovery operations. */
final class CfbFinalStartPreviewAdmission
{
    public function __construct(private readonly CfbFinalStartMutationPreview $previews,
        private readonly CanonicalPayloadHasher $hasher) {}

    public function validateFresh(array $preview, string $expectedHash): array
    {
        $this->bounded($preview);
        if (preg_match('/\A[a-f0-9]{64}\z/D', $expectedHash) !== 1
            || ($preview['preview_hash'] ?? null) !== $expectedHash
            || ! is_array($preview['linked_review']['original_plan'] ?? null)
            || ! is_string($preview['linked_review']['original_plan']['plan_hash'] ?? null)) {
            $this->refuse();
        }
        $fresh = $this->previews->build($preview['linked_review']['original_plan'], $preview['linked_review']['original_plan']['plan_hash']);
        if (! hash_equals($fresh['preview_hash'], $expectedHash)
            || $this->hasher->encode($fresh) !== $this->hasher->encode($preview)) {
            $this->refuse();
        }

        // Detach caller-owned PHP reference cells; subsequent authorization owns scalar JSON data.
        return json_decode($this->hasher->encode($fresh), true, 32, JSON_THROW_ON_ERROR);
    }

    /** No SQL or source refresh; final physical verification belongs to the locked apply cohort. */
    public function validateStored(array $preview, string $expectedHash): array
    {
        $this->bounded($preview);
        $review = $preview['linked_review'] ?? null;
        if (! is_array($review) || ($review['schema'] ?? null) !== 'cfb-final-start-linked-review-v1'
            || ($review['historical_pregame_availability'] ?? null) !== false || ($review['apply_available'] ?? null) !== false
            || ! is_string($review['review_hash'] ?? null)
            || ! hash_equals($review['review_hash'], $this->hasher->hash(array_diff_key($review, ['review_hash' => true])))
            || ! EloSqlClockPolicy::matchesPortablePolicy($review['sql_clock_policy'] ?? null)
            || ! is_array($review['original_plan'] ?? null) || ! is_array($review['event_sources'] ?? null)
            || ! array_is_list($review['event_sources']) || count($review['event_sources']) !== count($review['original_plan']['items'] ?? [])) {
            $this->refuse();
        }
        foreach ($review['event_sources'] as $offset => $event) {
            $source = $event['event_source'] ?? null;
            $item = $review['original_plan']['items'][$offset];
            if (($event['game_id'] ?? null) !== $item['source']['id']
                || ($event['event_source_hash'] ?? null) !== $this->hasher->hash($source)
                || (($source === null) !== ($item['source']['sport_event_id'] === null))) {
                $this->refuse();
            }
            if ($source !== null) {
                if (! is_array($source) || count($source) !== count(CfbFinalStartLinkedReview::EVENT_FIELDS)
                    || array_diff(array_keys(CfbFinalStartLinkedReview::EVENT_FIELDS), array_keys($source)) !== []
                    || ($source['sport'] ?? null) !== 'cfb' || (string) $source['id'] !== (string) $item['source']['sport_event_id']) {
                    $this->refuse();
                }
                foreach (CfbFinalStartLinkedReview::EVENT_FIELDS as $field => $cap) {
                    if ((! is_null($source[$field]) && ! is_scalar($source[$field]))
                        || (is_string($source[$field]) && strlen($source[$field]) > $cap)) {
                        $this->refuse();
                    }
                }
            }
        }
        $fresh = $this->previews->fromReview($review);
        if (preg_match('/\A[a-f0-9]{64}\z/D', $expectedHash) !== 1 || $fresh['preview_hash'] !== $expectedHash
            || $this->hasher->encode($fresh) !== $this->hasher->encode($preview)) {
            $this->refuse();
        }

        return json_decode($this->hasher->encode($fresh), true, 32, JSON_THROW_ON_ERROR);
    }

    private function bounded(array $preview): void
    {
        $stack = [[$preview, 0]];
        $nodes = 0;
        $bytes = 0;
        while ($stack !== []) {
            [$value, $depth] = array_pop($stack);
            if ($depth > 24 || ++$nodes > 16384) {
                $this->refuse();
            }
            if (is_array($value)) {
                foreach ($value as $key => $child) {
                    $bytes += is_string($key) ? strlen($key) : 0;
                    if (count($stack) >= 16384 || (is_string($key) && strlen($key) > 128)) {
                        $this->refuse();
                    }
                    $stack[] = [$child, $depth + 1];
                }
            } elseif (is_string($value)) {
                $bytes += strlen($value);
            } elseif (! is_null($value) && ! is_bool($value) && ! is_int($value)
                && (! is_float($value) || ! is_finite($value))) {
                $this->refuse();
            }
            if ($bytes > 262144) {
                $this->refuse();
            }
        }
    }

    private function refuse(): never
    {
        throw new EloAdmissionRefused('cfb_final_start_preview_not_current_or_exact', [], []);
    }
}
