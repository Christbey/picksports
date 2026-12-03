<?php

namespace App\Contracts\Predictions;

interface TypedCanonicalReleaseDefinition extends CanonicalReleaseDefinition
{
    public function releaseType(): string;
}
