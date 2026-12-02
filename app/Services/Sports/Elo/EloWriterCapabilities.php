<?php

namespace App\Services\Sports\Elo;

use App\Actions\NFL\CalculateElo;
use App\Actions\Sports\AbstractEloCalculator;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/** Code capabilities only. Activation still requires the durable gate, exact target and reviewed baselines. */
class EloWriterCapabilities
{
    private const CALCULATORS = [
        'nfl' => CalculateElo::class,
        'nba' => \App\Actions\NBA\CalculateElo::class,
        'mlb' => \App\Actions\MLB\CalculateElo::class,
        'cbb' => \App\Actions\CBB\CalculateElo::class,
        'wcbb' => \App\Actions\WCBB\CalculateElo::class,
        'wnba' => \App\Actions\WNBA\CalculateElo::class,
    ];

    public function supports(string $sport, int $protocol): bool
    {
        return $protocol === 1 && array_key_exists($sport, self::CALCULATORS);
    }

    public function assertAdapter(string $sport, Model $game, AbstractEloCalculator $calculator): void
    {
        $expected = self::CALCULATORS[$sport] ?? null;
        $gameClass = 'App\\Models\\'.strtoupper($sport).'\\Game';
        if ($expected === null || get_class($calculator) !== $expected || get_class($game) !== $gameClass
            || $game->getTable() !== (new $gameClass)->getTable() || $game->getKeyName() !== 'id') {
            throw new RuntimeException('Coordinated Elo requires its exact registered sport calculator and game target.');
        }
    }
}
