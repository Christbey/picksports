<?php

namespace App\Services\CFB\Elo;

use App\Exceptions\EloAdmissionRefused;
use App\Services\Predictions\CanonicalPayloadHasher;

/** Pure explicit routing of an already bounded frozen release projection. NOT current lifecycle authority. */
final class CfbEloProfileRouter
{
    public function __construct(private readonly CanonicalPayloadHasher $hasher) {}

    /** No config flag, newest-version lookup, environment selection or future-default drift. */
    public function defaultProfile(): CfbEloExecutionProfile
    {
        return CfbEloExecutionProfile::source147();
    }

    /**
     * The caller supplies an immutable, bounded release projection from its existing lifecycle.
     * Status/approval/currentness/target/fleet checks cannot be established by this pure function.
     */
    public function forFrozenRelease(array $release, string $expectedConfigurationHash): CfbEloExecutionProfile
    {
        $this->assertFrozenRelease($release, $expectedConfigurationHash);
        $prospective = CfbEloExecutionProfile::prospectiveFinalRecovery();
        $version = $release['semantic_version'] ?? null;
        $profile = match (true) {
            $version === '1.11.1' => CfbEloExecutionProfile::source147(),
            $prospective->supportsReleaseVersion($version) => $prospective,
            default => null,
        };
        if ($profile === null) {
            $this->refuse('cfb_execution_profile_release_version_unsupported');
        }
        $configuration = $release['configuration'];
        $pointInTime = data_get($configuration, 'inputs.point_in_time_elo', false);
        if ($profile->name !== 'source147-v1-clock' && $pointInTime !== true) {
            $this->refuse('cfb_execution_profile_prospective_reader_required');
        }
        // Preserve the old builder's condition: its policy check runs when point-in-time Elo is consumed.
        if ($pointInTime) {
            $policy = data_get($configuration, 'inputs.elo_integrity');
            if (! is_array($policy) || $this->hasher->encode($policy) !== $this->hasher->encode($profile->integrityConfiguration())) {
                $this->refuse('cfb_execution_profile_integrity_policy_mismatch');
            }
        }

        return $profile;
    }

    /** 1.11.0 predates versioned Elo policy; it grants no prospective execution profile. */
    public function isPreIntegrityRelease(array $release, string $expectedConfigurationHash): bool
    {
        $this->assertFrozenRelease($release, $expectedConfigurationHash);

        return ($release['semantic_version'] ?? null) === '1.11.0'
            && is_array($release['configuration']['inputs'] ?? null)
            && ! array_key_exists('elo_integrity', $release['configuration']['inputs'])
            && ! array_key_exists('cfb_elo_execution', $release['metadata'] ?? []);
    }

    private function assertFrozenRelease(array $release, string $expectedConfigurationHash): void
    {
        if (($release['sport'] ?? null) !== 'cfb' || ($release['phase'] ?? null) !== 'pregame'
            || ($release['calculator_name'] ?? null) !== 'cfb-pregame-rules'
            || ! is_array($release['configuration'] ?? null)
            || ! is_string($release['configuration_hash'] ?? null)
            || preg_match('/\A[a-f0-9]{64}\z/D', $expectedConfigurationHash) !== 1
            || ! hash_equals($expectedConfigurationHash, $release['configuration_hash'])
            || ! hash_equals($expectedConfigurationHash, $this->hasher->hash($release['configuration']))) {
            $this->refuse('cfb_execution_profile_frozen_release_mismatch');
        }
    }

    private function refuse(string $reason): never
    {
        throw new EloAdmissionRefused($reason, [], []);
    }
}
