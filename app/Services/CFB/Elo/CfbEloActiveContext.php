<?php

namespace App\Services\CFB\Elo;

/** Immutable routing expectation only. Every real operation rechecks its actual current authority. */
final readonly class CfbEloActiveContext
{
    public function __construct(
        public CfbEloExecutionProfile $profile,
        public CfbCurrentReleaseExpectation $expectation,
    ) {}
}
