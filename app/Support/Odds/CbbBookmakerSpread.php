<?php

namespace App\Support\Odds;

use App\Models\CBB\Prediction;
use Illuminate\Database\Eloquent\Model;

final class CbbBookmakerSpread
{
    public static function capture(Model $game, array $bookmaker, array $market): ?array
    {
        // Match the exact provider names used by the production CBB forecaster.
        $quotes = [];
        foreach (['home', 'away'] as $side) {
            $name = $game->odds_data[$side.'_team'] ?? null;
            if (! is_string($name) || trim($name) === '') {
                return null;
            }
            $matches = array_filter($market['outcomes'], static fn ($outcome) => is_string($outcome['name'] ?? null)
                && mb_strtolower(trim($outcome['name'])) === mb_strtolower(trim($name)));
            if (count($matches) !== 1) {
                return null;
            }
            $quotes[$side] = reset($matches);
        }
        if ($quotes['home'] === $quotes['away']) {
            return null;
        }
        $snapshot = [
            'bookmaker' => $bookmaker['key'] ?? null,
            'market' => $market['key'] ?? null,
            'convention' => MarketSpread::BOOKMAKER_HOME_LINE_CONVENTION,
            'game_id' => $game->getKey(),
            'home_team_id' => $game->home_team_id,
            'away_team_id' => $game->away_team_id,
            'home_line' => $quotes['home']['point'] ?? null,
            'away_line' => $quotes['away']['point'] ?? null,
        ];

        return self::valid($snapshot) ? $snapshot : null;
    }

    public static function verifiedLine(Prediction $prediction, Model $game): ?float
    {
        $snapshot = data_get($prediction->model_metadata, 'market_context.bookmaker_spread');
        if (! is_array($snapshot) || ! self::valid($snapshot)
            || $prediction->game_id !== $game->getKey()
            || ! $game->home_team_id || ! $game->away_team_id || $game->home_team_id === $game->away_team_id
            || ($snapshot['game_id'] ?? null) !== $game->getKey()
            || ($snapshot['home_team_id'] ?? null) !== $game->home_team_id
            || ($snapshot['away_team_id'] ?? null) !== $game->away_team_id
            || ! is_numeric($prediction->vegas_spread)
            || (float) $snapshot['home_line'] !== (float) $prediction->vegas_spread) {
            return null;
        }

        return (float) $snapshot['home_line'];
    }

    private static function valid(array $snapshot): bool
    {
        return is_string($snapshot['bookmaker'] ?? null) && trim($snapshot['bookmaker']) !== ''
            && ($snapshot['market'] ?? null) === 'spreads'
            && ($snapshot['convention'] ?? null) === MarketSpread::BOOKMAKER_HOME_LINE_CONVENTION
            && is_numeric($snapshot['home_line'] ?? null) && is_numeric($snapshot['away_line'] ?? null)
            && is_finite((float) $snapshot['home_line'])
            && (float) $snapshot['home_line'] === -(float) $snapshot['away_line'];
    }
}
