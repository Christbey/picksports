<?php

namespace App\Services\CFB\Elo;

/** Immutable compatibility value. No release approval, provider selection, mutation or global defaults. */
final readonly class CfbEloExecutionProfile
{
    private function __construct(
        public string $name,
        public string $modelVersion,
        public string $fingerprintPolicy,
        public string $recordTimePolicy,
        public string $clockAdmission,
        public string $releaseVersion,
    ) {}

    /** Literal published source147 interpretation; never follows a future current-constant bump. */
    public static function source147(): self
    {
        return new self('source147-v1-clock', 'cfb-elo-2.0.2', 'cfb-elo-verified-source-v2',
            'cfb-elo-recorded-utc-v1', 'CfbGameStart::for-v1', '1.11.1');
    }

    /** Pure prospective capability, available only through an explicit caller request. */
    public static function prospectiveFinalRecovery(): self
    {
        return new self('prospective-final-recovery-v3', 'cfb-elo-2.0.3', 'cfb-elo-verified-source-v3',
            'cfb-elo-recorded-utc-v1', 'cfb-elo-start-evidence-v3', '1.11.2');
    }

    /** Explicit same-model recovery identity only; no lifecycle, approval or future-version selection. */
    public function supportsReleaseVersion(mixed $version): bool
    {
        if (! is_string($version)) {
            return false;
        }

        return $version === $this->releaseVersion
            || ($this->name === 'prospective-final-recovery-v3'
                && preg_match('/\A1\.11\.2\+recovery\.[0-7][0-9a-hjkmnp-tv-z]{25}\z/D', $version) === 1);
    }

    public function integrityConfiguration(): array
    {
        $configuration = ['model_version' => $this->modelVersion, 'fingerprint_policy' => $this->fingerprintPolicy,
            'record_time_policy' => $this->recordTimePolicy];
        if ($this->name !== 'source147-v1-clock') {
            $configuration['start_evidence_policy'] = $this->clockAdmission;
        }

        return $configuration;
    }

    /** Old callers receive the exact old array, including ordering/numeric representation. */
    public function releaseConfiguration(array $source147): array
    {
        if ($this->name === 'source147-v1-clock') {
            return $source147;
        }
        $configuration = $source147;
        $configuration['inputs']['point_in_time_elo'] = true;
        $configuration['inputs']['elo_integrity'] = $this->integrityConfiguration();

        return $configuration;
    }

    /** Prospective receipt configuration is distinct; old ledger hash inputs remain byte-for-byte unchanged. */
    public function ledgerConfiguration(array $source147Elo): array
    {
        return $this->name === 'source147-v1-clock' ? $source147Elo
            : ['source_elo_configuration' => $source147Elo, 'execution_profile' => $this->integrityConfiguration()];
    }
}
