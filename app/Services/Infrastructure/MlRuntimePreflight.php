<?php

namespace App\Services\Infrastructure;

use App\Services\ML\RemoteTrainingRouting;
use RuntimeException;

class MlRuntimePreflight
{
    public function __construct(private MlRuntimeProbe $probe) {}

    public function verify(): void
    {
        $roles = [
            ['nfl_ml.private_shadow.enabled', 'nfl_ml.process.command', 'nfl'],
            ['nfl_ml.shadow.enabled', 'nfl_ml.process.command', 'nfl'],
            ['nfl_ml.weekly_training.enabled', 'nfl_ml.weekly_training.python_command', 'nfl'],
            ['mlb_ml.shadow.enabled', 'mlb_ml.process.command', 'mlb'],
            ['mlb_ml.weekly_training.enabled', 'mlb_ml.weekly_training.python_command', 'mlb'],
            ['mlb_ml.period_models.enabled', 'mlb_ml.process.command', 'mlb'],
        ];
        $binaries = [];
        foreach ($roles as [$flag, $key, $sport]) {
            if (! config($flag, false)) {
                continue;
            }
            if (str_contains($flag, '.weekly_training.') && app(RemoteTrainingRouting::class)->workerFor($sport) !== null) {
                continue; // Only compute is remote; enabled local inference still requires its runtime.
            }
            $command = config($key);
            if (! is_array($command) || array_values($command) !== $command || count($command) !== 3 || ! is_string($command[0]) || $command[1] !== '-m' || $command[2] !== 'picksports_'.$sport.'_ml') {
                throw new RuntimeException('ML runtime preflight: enabled role has an unsupported command contract.');
            }
            $binaries[$command[0]][$sport] = true;
        }
        foreach ($binaries as $binary => $sports) {
            $names = array_keys($sports);
            sort($names);
            $this->probe->verify($binary, $names);
        }
    }
}
