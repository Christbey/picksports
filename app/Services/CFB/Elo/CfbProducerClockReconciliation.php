<?php

namespace App\Services\CFB\Elo;

use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\Game;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Support\CFB\CfbGameStart;
use App\Support\ESPN\ObservedStatValue;
use Throwable;

/** Pure locked-preimage policy used by coordinated CFB producers; no provider I/O. */
final class CfbProducerClockReconciliation
{
    public function __construct(private readonly CfbFinalStartObservation $observations,
        private readonly CanonicalPayloadHasher $hasher) {}

    /** Return only the clock attributes to merge before the caller's existing write. */
    public function reconcile(array $current, array $next, array $incomingClock, string $producer, array $actualPayload): array
    {
        if (! in_array($producer, ['core', 'schedule', 'scoreboard', 'details_summary', 'scoreboard_summary'], true)) {
            $this->refuse('cfb_clock_producer_unsupported');
        }
        $existing = $this->existing($current['kickoff_observation'] ?? null);
        if ($existing === null || ($existing['version'] ?? null) === 1) {
            return $incomingClock; // Existing v1/null behavior, not automatic v2 recovery.
        }
        if (($existing['version'] ?? null) !== 2) {
            $this->refuse('cfb_clock_producer_existing_version_requires_review');
        }
        $this->observations->validateReceipt($current, $existing);
        foreach ($this->observations->sourceFacts($current) as $key => $value) {
            if (($existing['facts'][$key] ?? null) !== $value) {
                $this->refuse('cfb_clock_producer_existing_facts_require_reconciliation');
            }
        }
        $facts = $this->observations->sourceFacts($next);
        foreach (['game_id', 'event_id', 'season', 'home_team_id', 'away_team_id', 'home_provider_team_id', 'away_provider_team_id'] as $key) {
            if ($facts[$key] !== $existing['facts'][$key]) {
                $this->refuse('cfb_clock_producer_identity_change_requires_reconciliation');
            }
        }
        $summary = in_array($producer, ['details_summary', 'scoreboard_summary'], true);
        if ($summary) {
            // Only the ORIGINAL verified-summary response may create a changed late_final_summary receipt.
            $proposed = $this->observations->propose($next, $actualPayload, $existing);
        } else {
            $confirmed = $this->confirmedNonSummary($next, $actualPayload, $producer);
            if ($this->hasher->encode($confirmed) !== $this->hasher->encode($existing['facts'])) {
                $this->refuse('cfb_clock_producer_changed_non_summary_requires_verified_summary');
            }
            $proposed = $existing;
        }

        return ['kickoff_observation' => $proposed,
            'game_date' => substr($proposed['facts']['kickoff_utc'], 0, 10),
            'game_time' => substr($proposed['facts']['kickoff_utc'], 11, 8)];
    }

    private function confirmedNonSummary(array $next, array $payload, string $producer): array
    {
        $facts = $this->observations->sourceFacts($next);
        if ((string) ($payload['id'] ?? '') !== $facts['event_id']
            || (string) data_get($payload, 'season.year') !== (string) $facts['season']) {
            $this->refuse('cfb_clock_producer_payload_identity_mismatch');
        }
        $competitions = $payload['competitions'] ?? null;
        if (! is_array($competitions) || ! array_is_list($competitions) || count($competitions) !== 1 || ! is_array($competitions[0])) {
            $this->refuse('cfb_clock_producer_requires_exact_competition');
        }
        $competition = $competitions[0];
        $presentStatuses = [];
        foreach ([$payload, $competition] as $owner) {
            if (array_key_exists('status', $owner)) {
                $status = $owner['status'];
                if (! is_array($status) || ! is_array($status['type'] ?? null)
                    || ($status['type']['name'] ?? null) !== 'STATUS_FINAL'
                    || (array_key_exists('completed', $status['type']) && $status['type']['completed'] !== true)) {
                    $this->refuse('cfb_clock_producer_unconfirmed_final_requires_reconciliation');
                }
                $presentStatuses[] = $status;
            }
        }
        if ($presentStatuses === []) {
            $this->refuse('cfb_clock_producer_unconfirmed_final_requires_reconciliation');
        }
        $status = $payload['status'] ?? $competition['status'];
        $participants = $competition['competitors'] ?? null;
        if (! is_array($participants) || ! array_is_list($participants) || count($participants) !== 2) {
            $this->refuse('cfb_clock_producer_requires_exact_participants');
        }
        $sides = [];
        foreach ($participants as $participant) {
            if (! is_array($participant) || ! in_array($participant['homeAway'] ?? null, ['home', 'away'], true)
                || isset($sides[$participant['homeAway']])) {
                $this->refuse('cfb_clock_producer_requires_exact_participants');
            }
            $sides[$participant['homeAway']] = $participant;
        }
        foreach (['home', 'away'] as $side) {
            try {
                $score = ObservedStatValue::integer($sides[$side]['score'] ?? null);
            } catch (Throwable) {
                $this->refuse('cfb_clock_producer_result_unconfirmed');
            }
            if ((string) data_get($sides, $side.'.team.id') !== $facts[$side.'_provider_team_id']
                || $score !== $facts[$side.'_score']) {
                $this->refuse('cfb_clock_producer_payload_participant_or_result_mismatch');
            }
        }
        // Validate the endpoint's actual explicit-offset date and flags directly; no synthetic summary envelope.
        $clock = CfbGameStart::attributes($payload['date'] ?? null,
            array_replace_recursive(['status' => $status], $competition),
            $producer === 'scoreboard' ? 'espn_scoreboard' : 'espn_schedule', $facts['event_id']);
        $raw = [...$next, ...$clock, 'kickoff_observation' => $this->hasher->encode($clock['kickoff_observation'])];
        $game = new Game;
        $game->setRawAttributes($raw, true);
        $instant = CfbGameStart::for($game);
        if ($instant === null) {
            $this->refuse('cfb_clock_producer_clock_unconfirmed_requires_reconciliation');
        }

        return [...$facts, 'kickoff_utc' => $instant->format('Y-m-d\TH:i:s\Z')];
    }

    private function existing(mixed $raw): ?array
    {
        if ($raw === null) {
            return null;
        }
        if (! is_string($raw) || strlen($raw) > CfbFinalStartObservation::MAX_SERIALIZED_BYTES) {
            $this->refuse('cfb_clock_producer_existing_projection_invalid');
        }
        try {
            $decoded = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null; // Preserve the pre-existing v1 repair path for malformed legacy clock JSON.
        }
        if (! is_array($decoded)) {
            return null;
        }

        return $decoded;
    }

    private function refuse(string $reason): never
    {
        throw new EloAdmissionRefused($reason, [], []);
    }
}
