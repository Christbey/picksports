<?php

namespace App\Services\Predictions;

use RuntimeException;
use Throwable;

final class PredictionPersistenceRefused extends RuntimeException
{
    public function __construct(public readonly string $reason, ?Throwable $previous = null)
    {
        parent::__construct('Prediction persistence refused: '.$reason, 0, $previous);
    }
}
