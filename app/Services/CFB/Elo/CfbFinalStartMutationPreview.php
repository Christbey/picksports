<?php

namespace App\Services\CFB\Elo;

use App\Exceptions\EloAdmissionRefused;
use App\Services\Predictions\CanonicalPayloadHasher;
use Carbon\CarbonImmutable;

/** Exact proposed changes for independent review. No SQL writes, approval or apply. */
final class CfbFinalStartMutationPreview
{
    public const POSTIMAGE_HASH_POLICY = 'cfb-final-start-receipt-semantic-json-v1';

    public function __construct(private readonly CfbFinalStartLinkedReview $reviews,
        private readonly CfbFinalStartPlanAdmission $admission,
        private readonly CanonicalPayloadHasher $hasher) {}

    public function build(array $plan, string $expectedHash): array
    {
        return $this->fromReview($this->reviews->capture($plan, $expectedHash));
    }

    /** Pure derivation for already admitted, immutable linked review data. */
    public function fromReview(array $review): array
    {
        $plan = $review['original_plan'];
        $expectedHash = $plan['plan_hash'];
        $this->admission->validate($plan, $expectedHash);
        $changes = [];
        $eventIds = [];
        $zone = $review['sql_clock_policy']['application_timezone'];
        foreach ($review['original_plan']['items'] as $offset => $item) {
            $source = $item['source'];
            $receipt = $item['proposed_observation'];
            $utc = CarbonImmutable::parse($receipt['facts']['kickoff_utc'])->utc();
            $before = array_intersect_key($source, array_flip(['game_date', 'game_time', 'kickoff_observation']));
            $after = $before;
            // Avoid normalizing a retained SQLite midnight carrier or a
            // semantically identical receipt merely because JSON key order differs.
            if (substr((string) $before['game_date'], 0, 10) !== $utc->toDateString()) {
                $after['game_date'] = $utc->toDateString();
            }
            $after['game_time'] = $utc->format('H:i:s');
            $existing = is_string($before['kickoff_observation']) ? json_decode($before['kickoff_observation'], true) : null;
            if (! is_array($existing) || $this->hasher->encode($existing) !== $this->hasher->encode($receipt)) {
                $after['kickoff_observation'] = $this->hasher->encode($receipt);
            }
            $eventBefore = $review['event_sources'][$offset]['event_source'];
            $eventAfter = $eventBefore;
            if ($eventBefore !== null) {
                if (isset($eventIds[$eventBefore['id']])) {
                    throw new EloAdmissionRefused('cfb_final_start_preview_shared_event_requires_review', [], []);
                }
                $eventIds[$eventBefore['id']] = true;
                // Existing CFB identity writers serialize application-zone wall
                // carriers. The Game receipt, not this wall value, retains the UTC fold.
                $eventAfter['starts_at'] = $utc->setTimezone($zone)->format('Y-m-d H:i:s');
            }
            $gamePatch = $this->patch($before, $after);
            $eventPatch = $eventBefore === null ? [] : $this->patch($eventBefore, $eventAfter);
            $changes[] = ['game_id' => $source['id'], 'kickoff_utc' => $receipt['facts']['kickoff_utc'],
                'game' => ['before' => $before, 'after' => $after, 'patch' => $gamePatch,
                    'source_postimage_hash_policy' => self::POSTIMAGE_HASH_POLICY,
                    'source_postimage_hash' => $this->hasher->hash(['policy' => self::POSTIMAGE_HASH_POLICY,
                        'source' => array_replace($source, $after, ['kickoff_observation' => $receipt])])],
                'event' => ['before' => $eventBefore, 'after' => $eventAfter, 'patch' => $eventPatch,
                    'postimage_hash' => $this->hasher->hash($eventAfter)],
                'operation' => $gamePatch === [] && $eventPatch === [] ? 'unchanged' : 'review_required'];
        }
        // Preserve the original acquisition lifetime; building a preview cannot renew it.
        $this->admission->validate($plan, $expectedHash);
        $preview = ['schema' => 'cfb-final-start-mutation-preview-v1',
            'status' => 'review_required_no_apply_authority', 'linked_review' => $review,
            'storage_policy' => ['game_calendar' => 'utc', 'event_calendar' => 'application_wall',
                'application_timezone' => $zone, 'timestamps' => 'preserve_source_record_execution_in_separate_audit'],
            'changes' => $changes, 'review_expires_at_utc' => $review['review_expires_at_utc'],
            'historical_pregame_availability' => false, 'apply_available' => false];
        $preview['preview_hash'] = $this->hasher->hash($preview);
        if (strlen($this->hasher->encode($preview)) > 262144) {
            throw new EloAdmissionRefused('cfb_final_start_mutation_preview_budget', [], []);
        }

        return $preview;
    }

    private function patch(array $before, array $after): array
    {
        return array_filter($after, fn ($value, $field) => $before[$field] !== $value, ARRAY_FILTER_USE_BOTH);
    }
}
