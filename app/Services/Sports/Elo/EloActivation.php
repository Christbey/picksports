<?php

namespace App\Services\Sports\Elo;

use App\Models\SportEloWriterGate;
use RuntimeException;

/** Process configuration selects a protocol; durable admission and publication guards remain authoritative. */
final class EloActivation
{
    public function enabled(string $sport): bool
    {
        if (! in_array($sport, SportEloWriterGate::SPORTS, true)) {
            return false;
        }
        $global = config('elo_integrity.enabled', false);
        $scoped = config('elo_integrity.enabled_sports.'.$sport, false);
        if (! is_bool($global) || ! is_bool($scoped)) {
            throw new RuntimeException('Elo activation requires explicit boolean flags.');
        }

        return $global || $scoped;
    }

    public function targetFingerprint(string $sport): ?string
    {
        if (! in_array($sport, SportEloWriterGate::SPORTS, true)) {
            return null;
        }
        $value = config('elo_integrity.write_target_fingerprints.'.$sport);
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_string($value) || preg_match('/\A[a-f0-9]{64}\z/D', $value) !== 1) {
            throw new RuntimeException('Elo write target requires a lowercase SHA-256 fingerprint.');
        }

        return $value;
    }
}
