<?php

namespace App\Services\CFB\Data;

use App\Services\ESPN\FootballTeamStatParser;
use App\Support\ESPN\ObservedStatValue;
use DomainException;

/** Pure source projection shared by the CFB writer and independent retained-team admission. */
final class CfbTeamStatProjection
{
    public function __construct(private readonly FootballTeamStatParser $parser) {}

    public function parse(array $statistics, array $payload, string $ownProviderId, string $opponentProviderId): array
    {
        $parsed = $this->parser->parse($statistics);
        $observed = $this->sacksAllowed($parsed['sacksAllowed'] ?? null, $payload, $ownProviderId, $opponentProviderId);
        if ($observed !== null) {
            $parsed['sacksAllowed'] = $observed;
        }

        return $parsed;
    }

    public function sacksAllowed(?int $direct, array $payload, string $ownProviderId, string $opponentProviderId): ?int
    {
        if ($ownProviderId === '' || $opponentProviderId === '' || $ownProviderId === $opponentProviderId) {
            throw new DomainException('Distinct bound source teams required.');
        }
        if ($direct !== null) {
            return $direct;
        }
        $observed = null;
        foreach ($payload['boxscore']['players'] ?? [] as $team) {
            if ((string) data_get($team, 'team.id') !== $opponentProviderId) {
                continue;
            }
            foreach ($team['statistics'] ?? [] as $category) {
                if (($category['name'] ?? null) !== 'defensive') {
                    continue;
                }
                $keys = $category['keys'] ?? [];
                $totals = $category['totals'] ?? [];
                if (! is_array($keys) || ! is_array($totals) || count($keys) !== count($totals)
                    || count(array_keys($keys, 'sacks', true)) !== 1) {
                    continue;
                }
                $index = array_search('sacks', $keys, true);
                try {
                    $value = ObservedStatValue::integer($totals[$index] ?? null);
                } catch (DomainException) {
                    continue;
                }
                if ($observed !== null && $observed !== $value) {
                    throw new DomainException('Conflicting defensive sack totals.');
                }
                $observed = $value;
            }
        }

        return $observed;
    }
}
