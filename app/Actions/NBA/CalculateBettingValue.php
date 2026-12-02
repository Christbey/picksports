<?php

namespace App\Actions\NBA;

use App\Actions\Sports\AbstractLineBasedCalculateBettingValue;

class CalculateBettingValue extends AbstractLineBasedCalculateBettingValue
{
    protected function sportKey(): string
    {
        return 'nba';
    }

    protected function getTeamDisplayName(object $team): string
    {
        $location = trim((string) ($team->location ?? ''));
        $name = trim((string) ($team->name ?? ''));
        $fullName = trim("{$location} {$name}");

        return $fullName !== ''
            ? $fullName
            : (string) ($team->abbreviation ?? 'Unknown');
    }
}
