<?php

namespace App\Services\NFL;

use App\Services\ML\MlPreparedArtifactRegistration;

/** Instance-authenticated staged bytes; this carrier never grants MLB source authority. */
final readonly class PreparedNflModelRegistration
{
    public function __construct(
        public MlPreparedArtifactRegistration $registration,
        public array $trainingRunAttributes,
        public array $manifest,
        public array $evaluation,
    ) {}
}
