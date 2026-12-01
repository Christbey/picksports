<?php

namespace App\Services\CFB\Elo;

use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\Game;
use App\Support\CFB\CfbGameStart;
use Throwable;

/** Version-routed Elo start evidence; never a pregame snapshot marker. */
final class CfbEloStartEvidence
{
    public const POLICY = 'cfb-elo-start-evidence-v3';

    public const MODEL = 'cfb-elo-2.0.3';

    public const FINGERPRINT = 'cfb-elo-verified-source-v3';

    public function __construct(private readonly CfbFinalStartObservation $observations) {}

    /** Explicit version routing preserves the fixed source147 interpretation. No SQL or relation loading. */
    public function from(array $source, string $model, string $fingerprint): array
    {
        $old = $model === 'cfb-elo-2.0.2' && $fingerprint === 'cfb-elo-verified-source-v2';
        if (! $old && ($model !== self::MODEL || $fingerprint !== self::FINGERPRINT)) {
            $this->refuse('cfb_start_evidence_release_policy_unsupported');
        }
        $raw = $source['kickoff_observation'] ?? null;
        if (! is_string($raw) || strlen($raw) > CfbFinalStartObservation::MAX_SERIALIZED_BYTES) {
            $this->refuse('cfb_start_evidence_missing_or_over_budget');
        }
        try {
            $receipt = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            $this->refuse('cfb_start_evidence_invalid');
        }
        if (! is_array($receipt)) {
            $this->refuse('cfb_start_evidence_invalid');
        }
        if (($receipt['version'] ?? null) === 1) {
            // setRawAttributes does not emit retrieved callbacks or load Team relations.
            $game = new Game;
            $game->setRawAttributes($source, true);
            $instant = CfbGameStart::for($game);
            if ($instant === null) {
                $this->refuse('cfb_start_evidence_invalid');
            }

            return ['policy' => $old ? 'CfbGameStart::for-v1' : self::POLICY,
                'kind' => 'provider_clock_v1', 'observation_version' => 1,
                'utc' => $instant->format('Y-m-d\TH:i:s\Z'),
                'provider_event_id' => (string) $game->espn_event_id,
                'historical_pregame_availability' => null];
        }
        if ($old) {
            $this->refuse('cfb_start_evidence_old_release_cannot_consume_late_observation');
        }
        if (($receipt['version'] ?? null) !== 2) {
            $this->refuse('cfb_start_evidence_observation_version_unsupported');
        }
        $receipt = $this->observations->validateReceipt($source, $receipt);
        $facts = $this->observations->sourceFacts($source);
        foreach ($facts as $key => $value) {
            if (($receipt['facts'][$key] ?? null) !== $value) {
                $this->refuse('cfb_start_evidence_current_facts_mismatch');
            }
        }
        if (! $this->observations->carriersMatch($source, $receipt)) {
            $this->refuse('cfb_start_evidence_current_carriers_mismatch');
        }

        return ['policy' => self::POLICY, 'kind' => $receipt['kind'], 'observation_version' => 2,
            'utc' => $receipt['facts']['kickoff_utc'], 'provider_event_id' => $receipt['facts']['event_id'],
            'facts_hash' => $receipt['facts_hash'], 'receipt_hash' => $receipt['receipt_hash'],
            'first_observed_at_utc' => $receipt['first_observed_at_utc'],
            'historical_pregame_availability' => false];
    }

    private function refuse(string $reason): never
    {
        throw new EloAdmissionRefused($reason, [], []);
    }
}
