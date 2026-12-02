<?php

namespace App\Services\CFB\Elo;

use App\Exceptions\EloAdmissionRefused;
use App\Services\Predictions\CanonicalPayloadHasher;

/** A per-operation value snapshot; neither approval nor a mutable configuration override. */
final readonly class CfbEloRuntimeConfiguration
{
    private function __construct(private string $hash) {}

    public static function capture(): self
    {
        return new self(self::currentHash());
    }

    public function assertUnchanged(): void
    {
        if (! hash_equals($this->hash, self::currentHash())) {
            throw new EloAdmissionRefused('cfb_elo_configuration_changed_during_operation', [], []);
        }
    }

    private static function currentHash(): string
    {
        return app(CanonicalPayloadHasher::class)->hash([
            'cfb' => config('cfb'), 'timezone' => config('app.timezone'),
            'code_revision' => config('app.code_version'),
        ]);
    }
}
