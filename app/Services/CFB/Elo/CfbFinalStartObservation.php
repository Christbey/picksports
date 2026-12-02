<?php

namespace App\Services\CFB\Elo;

use App\Exceptions\EloAdmissionRefused;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Support\CFB\CfbGameStart;
use App\Support\ESPN\ObservedStatValue;
use Carbon\CarbonImmutable;
use DomainException;
use Throwable;

/** Provider-declared start plan: not physical on-field proof, live v1 admission, or apply authority. */
final class CfbFinalStartObservation
{
    public const POLICY = 'cfb-final-start-late-observation-v2';

    public const MAX_SERIALIZED_BYTES = 1024;

    public function __construct(private readonly CanonicalPayloadHasher $hasher) {}

    /** Acquisition time is server-sampled; no caller timestamp argument exists. */
    public function propose(array $source, array $payload, ?array $existing = null): array
    {
        $sourceFacts = $this->sourceFacts($source);
        $event = $sourceFacts['event_id'];
        if ($this->providerId(data_get($payload, 'header.id')) !== $event
            || $this->positive(data_get($payload, 'header.season.year')) !== $sourceFacts['season']) {
            $this->refuse('cfb_final_start_identity_or_status_mismatch');
        }
        $competitions = data_get($payload, 'header.competitions');
        if (! is_array($competitions) || ! array_is_list($competitions) || count($competitions) !== 1) {
            $this->refuse('cfb_final_start_requires_single_competition');
        }
        $competition = $competitions[0];
        if (! is_array($competition) || ! is_array(data_get($competition, 'status.type')) || data_get($competition, 'status.type.name') !== 'STATUS_FINAL'
            || (array_key_exists('completed', $competition['status']['type']) && $competition['status']['type']['completed'] !== true)) {
            $this->refuse('cfb_final_start_provider_not_final');
        }
        $sides = $competition['competitors'] ?? null;
        if (! is_array($sides) || ! array_is_list($sides) || count($sides) !== 2) {
            $this->refuse('cfb_final_start_requires_exact_participants');
        }
        $participants = [];
        foreach ($sides as $side) {
            if (! is_array($side) || ! in_array($side['homeAway'] ?? null, ['home', 'away'], true)
                || isset($participants[$side['homeAway']])) {
                $this->refuse('cfb_final_start_requires_exact_participants');
            }
            $participants[$side['homeAway']] = $side;
        }
        if (! isset($participants['home'], $participants['away'])
            || $this->providerId(data_get($participants, 'home.team.id')) !== $sourceFacts['home_provider_team_id']
            || $this->providerId(data_get($participants, 'away.team.id')) !== $sourceFacts['away_provider_team_id']) {
            $this->refuse('cfb_final_start_participant_mismatch');
        }
        if ($this->score($participants['home']['score'] ?? null) !== $sourceFacts['home_score']
            || $this->score($participants['away']['score'] ?? null) !== $sourceFacts['away_score']) {
            $this->refuse('cfb_final_start_result_mismatch_requires_reconciliation');
        }
        $clock = CfbGameStart::observation($competition['date'] ?? null, $competition, 'espn_verified_summary', $event);
        if ($clock['status'] !== 'known') {
            $this->refuse('cfb_final_start_clock_unconfirmed');
        }
        $start = CarbonImmutable::parse($clock['raw_date'])->utc()->setMicrosecond(0);
        $now = CarbonImmutable::now('UTC');
        if ($start->greaterThan($now)) {
            $this->refuse('cfb_final_start_future_start_contradicts_final');
        }
        $facts = [...$sourceFacts, 'kickoff_utc' => $start->format('Y-m-d\TH:i:s\Z')];
        $factsHash = $this->hasher->hash(['policy' => self::POLICY, 'facts' => $facts]);
        if ($existing !== null && ! in_array($existing['version'] ?? null, [1, 2], true)) {
            $this->refuse('cfb_final_start_existing_observation_version_unsupported');
        }
        if ($existing !== null && $existing['version'] === 2) {
            $this->validateReceipt($source, $existing);
            if (hash_equals($existing['facts_hash'], $factsHash)) {
                return $existing; // Exact first-known receipt, not a new observation-time rewrite.
            }
        }
        $receipt = ['version' => 2, 'policy' => self::POLICY, 'kind' => 'late_final_summary',
            'facts' => $facts, 'facts_hash' => $factsHash,
            'first_observed_at_utc' => $now->format('Y-m-d\TH:i:s.u\Z')];
        $receipt['receipt_hash'] = $this->hasher->hash($receipt);

        $this->validateReceipt($source, $receipt);

        return $receipt;
    }

    /** Pure validation; no SQL, caller acquisition override or live-reader registration. */
    public function validateReceipt(array $source, array $receipt): array
    {
        // Exact field counts/types/lengths bound hashing before serialization of untrusted arrays.
        $this->validateExisting($receipt, CarbonImmutable::now('UTC'), $this->sourceFacts($source));
        if (strlen($this->hasher->encode($receipt)) > self::MAX_SERIALIZED_BYTES) {
            $this->refuse('cfb_final_start_receipt_exceeds_clock_projection');
        }

        return $receipt;
    }

    /** Existing ORM date carriers may include midnight; match the same calendar semantics as v1. */
    public function carriersMatch(array $source, array $receipt): bool
    {
        $date = $source['game_date'] ?? null;
        $clock = $source['game_time'] ?? null;
        $utc = $receipt['facts']['kickoff_utc'] ?? null;
        if (! is_string($date) || ! is_string($clock) || ! is_string($utc)) {
            return false;
        }
        try {
            $instant = CarbonImmutable::parse($utc)->utc();
        } catch (Throwable) {
            return false;
        }

        return substr($date, 0, 10) === $instant->toDateString() && $clock === $instant->format('H:i:s');
    }

    /** Shared source admission runs before fetching, so incomplete local identity spends no provider request. */
    public function sourceFacts(array $source): array
    {
        $facts = ['game_id' => $this->positive($source['id'] ?? null),
            'event_id' => $this->providerId($source['espn_event_id'] ?? null),
            'season' => $this->positive($source['season'] ?? null),
            'home_team_id' => $this->positive($source['home_team_id'] ?? null),
            'away_team_id' => $this->positive($source['away_team_id'] ?? null),
            'home_provider_team_id' => $this->providerId($source['home_provider_team_id'] ?? null),
            'away_provider_team_id' => $this->providerId($source['away_provider_team_id'] ?? null),
            'home_score' => $this->score($source['home_score'] ?? null),
            'away_score' => $this->score($source['away_score'] ?? null)];
        if (($source['status'] ?? null) !== 'STATUS_FINAL' || $facts['season'] > 9999
            || $facts['home_team_id'] === $facts['away_team_id']
            || $facts['home_provider_team_id'] === $facts['away_provider_team_id']) {
            $this->refuse('cfb_final_start_identity_or_status_mismatch');
        }

        return $facts;
    }

    private function validateExisting(array $receipt, CarbonImmutable $now, array $sourceFacts): void
    {
        if (count($receipt) !== 7 || ($receipt['version'] ?? null) !== 2 || ($receipt['policy'] ?? null) !== self::POLICY
            || ($receipt['kind'] ?? null) !== 'late_final_summary' || ! is_array($receipt['facts'] ?? null)
            || count($receipt['facts']) !== 10 || ! is_string($receipt['facts_hash'] ?? null) || strlen($receipt['facts_hash']) !== 64
            || ! is_string($receipt['receipt_hash'] ?? null) || strlen($receipt['receipt_hash']) !== 64
            || ! is_string($receipt['first_observed_at_utc'] ?? null)
            || preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z\z/D', $receipt['first_observed_at_utc']) !== 1) {
            $this->refuse('cfb_final_start_existing_receipt_invalid');
        }
        $types = ['game_id' => 'integer', 'event_id' => 'string', 'season' => 'integer',
            'home_team_id' => 'integer', 'away_team_id' => 'integer',
            'home_provider_team_id' => 'string', 'away_provider_team_id' => 'string',
            'home_score' => 'integer', 'away_score' => 'integer', 'kickoff_utc' => 'string'];
        foreach ($types as $field => $type) {
            if (! array_key_exists($field, $receipt['facts']) || gettype($receipt['facts'][$field]) !== $type
                || (is_string($receipt['facts'][$field]) && strlen($receipt['facts'][$field]) > 64)) {
                $this->refuse('cfb_final_start_existing_receipt_invalid');
            }
        }
        $facts = $receipt['facts'];
        try {
            $this->sourceFacts(['id' => $facts['game_id'], 'espn_event_id' => $facts['event_id'], 'season' => $facts['season'],
                'status' => 'STATUS_FINAL', 'home_team_id' => $facts['home_team_id'], 'away_team_id' => $facts['away_team_id'],
                'home_provider_team_id' => $facts['home_provider_team_id'], 'away_provider_team_id' => $facts['away_provider_team_id'],
                'home_score' => $facts['home_score'], 'away_score' => $facts['away_score']]);
            $clock = CfbGameStart::observation($facts['kickoff_utc'], [], 'espn_verified_summary', $facts['event_id']);
            if ($clock['status'] !== 'known' || strlen($facts['kickoff_utc']) !== 20) {
                $this->refuse('cfb_final_start_existing_receipt_invalid');
            }
            $observed = CarbonImmutable::parse($receipt['first_observed_at_utc'])->utc();
            $kickoff = CarbonImmutable::parse($facts['kickoff_utc'])->utc();
        } catch (Throwable) {
            $this->refuse('cfb_final_start_existing_receipt_invalid');
        }
        if ($observed->format('Y-m-d\TH:i:s.u\Z') !== $receipt['first_observed_at_utc']
            || $kickoff->format('Y-m-d\TH:i:s\Z') !== $facts['kickoff_utc'] || $observed->greaterThan($now)
            || $observed->lessThan($kickoff)
            || ! hash_equals($receipt['receipt_hash'], $this->hasher->hash(array_diff_key($receipt, ['receipt_hash' => true])))
            || ! hash_equals($receipt['facts_hash'], $this->hasher->hash(['policy' => self::POLICY, 'facts' => $facts]))) {
            $this->refuse('cfb_final_start_existing_receipt_invalid');
        }
        if ($facts['game_id'] !== $sourceFacts['game_id'] || $facts['event_id'] !== $sourceFacts['event_id']) {
            $this->refuse('cfb_final_start_existing_receipt_wrong_owner');
        }
    }

    private function positive(mixed $value): int
    {
        if ((! is_int($value) && ! is_string($value)) || preg_match('/\A[1-9][0-9]{0,18}\z/D', (string) $value) !== 1
            || (string) (int) $value !== (string) $value || (int) $value < 1) {
            $this->refuse('cfb_final_start_identity_invalid');
        }

        return (int) $value;
    }

    private function score(mixed $value): int
    {
        try {
            $number = ObservedStatValue::integer($value);
        } catch (DomainException) {
            $this->refuse('cfb_final_start_score_invalid');
        }

        return $number;
    }

    private function providerId(mixed $value): string
    {
        if ((! is_string($value) && ! is_int($value)) || preg_match('/\A[0-9]{1,32}\z/D', (string) $value) !== 1
            || preg_match('/[1-9]/', (string) $value) !== 1) {
            $this->refuse('cfb_final_start_provider_identity_invalid');
        }

        return (string) $value;
    }

    private function refuse(string $reason): never
    {
        throw new EloAdmissionRefused($reason, [], []);
    }
}
