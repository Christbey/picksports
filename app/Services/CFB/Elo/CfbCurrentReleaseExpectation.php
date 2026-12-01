<?php

namespace App\Services\CFB\Elo;

use App\Exceptions\EloAdmissionRefused;

/** Immutable source/target expectations. These values never confer release approval. */
final readonly class CfbCurrentReleaseExpectation
{
    private function __construct(
        public string $releasePublicId,
        public string $configurationHash,
        public string $codeRevision,
        public string $writeTargetFingerprint,
        public string $ledgerConfigurationHash,
    ) {}

    public static function fromArray(array $data): self
    {
        $keys = ['release_public_id', 'configuration_hash', 'code_revision', 'write_target_fingerprint', 'ledger_configuration_hash'];
        if (count($data) !== count($keys) || array_diff($keys, array_keys($data)) !== []) {
            throw new EloAdmissionRefused('cfb_current_release_expectation_invalid', [], []);
        }
        foreach ($keys as $key) {
            $pattern = match ($key) {
                'release_public_id' => '/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/iD',
                'code_revision' => '/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/D',
                default => '/\A[a-f0-9]{64}\z/D',
            };
            if (! is_string($data[$key]) || preg_match($pattern, $data[$key]) !== 1) {
                throw new EloAdmissionRefused('cfb_current_release_expectation_invalid', [], []);
            }
        }

        // Scalar constructor parameters detach PHP reference cells owned by the caller.
        return new self($data['release_public_id'], $data['configuration_hash'], $data['code_revision'],
            $data['write_target_fingerprint'], $data['ledger_configuration_hash']);
    }

    public function toArray(): array
    {
        return ['release_public_id' => $this->releasePublicId, 'configuration_hash' => $this->configurationHash,
            'code_revision' => $this->codeRevision, 'write_target_fingerprint' => $this->writeTargetFingerprint,
            'ledger_configuration_hash' => $this->ledgerConfigurationHash];
    }
}
