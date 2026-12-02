<?php

namespace App\Support\Odds;

use Illuminate\Support\Str;

/** Admit a complete, unambiguous team pair before any calculator chooses a side. */
class TeamMarketQuotes
{
    /** @return array{home: array, away: array, bookmaker: ?string}|null */
    public function firstTeamMarket(object $game, string $key): ?array
    {
        $bookmakers = data_get($game->odds_data, 'bookmakers');
        if (! is_array($bookmakers)) {
            return null;
        }
        foreach ($bookmakers as $bookmaker) {
            if (! is_array($bookmaker) || ! is_array($bookmaker['markets'] ?? null)) {
                continue;
            }
            foreach ($bookmaker['markets'] as $market) {
                if (! is_array($market)) {
                    continue;
                }
                if (($market['key'] ?? null) === $key && ($quotes = $this->teams($game, $market, $key)) !== null) {
                    return $quotes + ['bookmaker' => $bookmaker['key'] ?? $bookmaker['title'] ?? null];
                }
            }
        }

        return null;
    }

    /** @return array{home: array, away: array}|null */
    public function teams(object $game, array $market, string $key): ?array
    {
        if (! in_array($key, ['spreads', 'h2h'], true)) {
            return null;
        }
        $home = $this->names($game->homeTeam, data_get($game->odds_data, 'home_team'));
        $away = $this->names($game->awayTeam, data_get($game->odds_data, 'away_team'));
        $quotes = [];

        if (! is_array($market['outcomes'] ?? null) || count($market['outcomes']) !== 2) {
            return null;
        }
        foreach ($market['outcomes'] as $outcome) {
            if (! is_array($outcome)) {
                return null;
            }
            $name = $this->normalize((string) ($outcome['name'] ?? ''));
            if ($name === '') {
                return null;
            }
            $isHome = in_array($name, $home, true);
            $isAway = in_array($name, $away, true);
            if ($isHome === $isAway) {
                return null;
            }

            $side = $isHome ? 'home' : 'away';
            if (isset($quotes[$side]) || ! is_numeric($outcome['price'] ?? null)
                || ! is_finite((float) $outcome['price'])
                || abs((float) $outcome['price']) < 100
                || ($key === 'spreads' && (! is_numeric($outcome['point'] ?? null) || ! is_finite((float) $outcome['point'])))) {
                return null;
            }
            $quotes[$side] = $outcome;
        }

        if (! isset($quotes['home'], $quotes['away'])
            || ($key === 'spreads' && abs((float) $quotes['home']['point'] + (float) $quotes['away']['point']) > 0.001)) {
            return null;
        }

        return $quotes;
    }

    protected function names(object $team, mixed $providerName): array
    {
        if (is_string($providerName) && trim($providerName) !== '') {
            return [$this->normalize($providerName)];
        }

        $school = (string) ($team->school ?? '');
        $location = (string) ($team->location ?? '');
        $name = (string) ($team->name ?? '');
        $mascot = (string) ($team->mascot ?? '');

        return array_values(array_unique(array_filter(array_map($this->normalize(...), [
            trim($school.' '.$mascot), trim($location.' '.$name),
            (string) ($team->display_name ?? ''), (string) ($team->short_display_name ?? ''),
            $school, $location, $name, $mascot, (string) ($team->abbreviation ?? ''),
        ]))));
    }

    protected function normalize(string $name): string
    {
        return match ($normalized = Str::slug($name)) {
            'la-clippers' => 'los-angeles-clippers',
            'la-lakers' => 'los-angeles-lakers',
            'ny-knicks' => 'new-york-knicks',
            'la-sparks' => 'los-angeles-sparks',
            'ny-liberty' => 'new-york-liberty',
            'lv-aces' => 'las-vegas-aces',
            'la-rams' => 'los-angeles-rams',
            'la-chargers' => 'los-angeles-chargers',
            default => $normalized,
        };
    }
}
