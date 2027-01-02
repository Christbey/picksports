<?php

return [
    // off, observe (measure only), enforce. Never use a database cache here.
    'mode' => env('PREDICTION_READINESS_MODE', 'enforce'),
    'store' => env('APP_ENV') === 'testing' ? 'array' : 'redis',
    'revision' => env('PREDICTION_READINESS_REVISION', '1'),
];
