<?php

namespace App\Services\Predictions\Readiness;

use App\Exceptions\Predictions\PredictionLifecycleException;

final class MissingPredictionTeams extends PredictionLifecycleException {}
