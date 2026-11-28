<?php

namespace App\Services\NFL;

/** This value carries no authority without its creating service's private ownership record. */
final readonly class PreparedNflTrainingCompletion
{
    public function __construct(
        public PreparedNflModelRegistration $registration,
        public string $cycleId,
        public int $attemptId,
        public string $ownerToken,
        public string $pythonRunId,
        public string $outputHash,
        public string $datasetHash,
        public string $fingerprint,
        public array $specification,
        public array $decision,
    ) {}
}
