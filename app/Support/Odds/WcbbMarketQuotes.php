<?php

namespace App\Support\Odds;

use Illuminate\Support\Str;

class WcbbMarketQuotes extends TeamMarketQuotes
{
    protected function names(object $team, mixed $providerName): array
    {
        if (is_string($providerName) && trim($providerName) !== '') {
            return [$this->normalize($providerName)];
        }

        $school = (string) ($team->school ?? '');

        return array_values(array_filter(array_map($this->normalize(...), [
            $school,
            trim($school.' '.($team->mascot ?? '')),
            (string) ($team->display_name ?? ''),
            (string) ($team->abbreviation ?? ''),
        ])));
    }

    protected function normalize(string $name): string
    {
        return Str::slug($name);
    }
}
