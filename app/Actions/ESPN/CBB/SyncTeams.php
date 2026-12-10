<?php

namespace App\Actions\ESPN\CBB;

use App\Actions\ESPN\AbstractCollegeSyncTeams;
use App\DataTransferObjects\ESPN\CollegeTeamData;
use App\Models\CBB\Team;
use App\Support\BasketballSeason;

class SyncTeams extends AbstractCollegeSyncTeams
{
    protected const TEAM_MODEL_CLASS = Team::class;

    protected const TEAM_DTO_CLASS = CollegeTeamData::class;

    protected const SPORT_LABEL = 'CBB';

    protected const CONFERENCE_API_BASE_URL = 'https://sports.core.api.espn.com/v2/sports/basketball/leagues/mens-college-basketball/groups';

    protected function resolveConferenceDivision(array $team): array
    {
        $season = config('cbb.season.default') ?? BasketballSeason::forDate();
        if (filter_var($season, FILTER_VALIDATE_INT) === false || (int) $season < 1900) {
            throw new \InvalidArgumentException('Invalid CBB membership season.');
        }

        $classification = $this->classificationForSeason((string) ($team['id'] ?? ''), (int) $season);

        return [$classification['conference'] ?? null, $classification['division'] ?? null];
    }

    /**
     * Resolve current membership without persisting or using the site's generic division group.
     *
     * @return array{conference:?string,division:string}|null
     */
    public function classificationForSeason(string $espnId, int $season): ?array
    {
        if ($season < 1900 || preg_match('/\A[0-9]+\z/D', $espnId) !== 1) {
            throw new \InvalidArgumentException('Invalid CBB membership identity or season.');
        }

        $team = $this->espnService->getTeamBySeason($espnId, $season);
        if (! is_array($team) || (string) ($team['id'] ?? '') !== $espnId) {
            return null;
        }

        $group = $this->seasonGroup($team['groups'] ?? null, $season);
        if ($group === null) {
            return null;
        }

        if (($group['isConference'] ?? null) === false && ($group['name'] ?? null) === 'Non-NCAA Division I') {
            return ['conference' => null, 'division' => 'Non-NCAA Division I'];
        }

        if (($group['isConference'] ?? null) !== true || ! is_string($group['name'] ?? null)
            || trim($group['name']) === '') {
            return null;
        }

        $parent = $this->seasonGroup($group['parent'] ?? null, $season);
        if (($parent['isConference'] ?? null) !== false || ($parent['name'] ?? null) !== 'NCAA Division I') {
            return null;
        }

        return ['conference' => $group['name'], 'division' => $parent['name']];
    }

    /** @return array<string,mixed>|null */
    private function seasonGroup(mixed $reference, int $season): ?array
    {
        $ref = is_array($reference) ? ($reference['$ref'] ?? null) : null;
        if (! is_string($ref)) {
            return null;
        }

        $url = parse_url($ref);
        $path = '/v2/sports/basketball/leagues/mens-college-basketball/seasons/'.$season.'/types/2/groups/';
        if (! is_array($url) || ($url['host'] ?? null) !== 'sports.core.api.espn.com'
            || ! in_array($url['scheme'] ?? null, ['http', 'https'], true)
            || isset($url['user']) || isset($url['pass']) || isset($url['port'])
            || preg_match('#^'.preg_quote($path, '#').'([0-9]+)$#D', $url['path'] ?? '', $match) !== 1) {
            return null;
        }

        $group = $this->resolveRefPayload($ref);

        return is_array($group) && (string) ($group['id'] ?? '') === $match[1] ? $group : null;
    }

    protected function mapTeamAttributes(object $dto, array $resolvedTeam, array $rawTeam): array
    {
        $attributes = parent::mapTeamAttributes($dto, $resolvedTeam, $rawTeam);
        // The DTO also parses the site group. Missing season evidence must preserve stored membership.
        unset($attributes['conference'], $attributes['division']);
        if ($resolvedTeam['__division_name'] !== null) {
            $attributes['conference'] = $resolvedTeam['__conference_name'];
            $attributes['division'] = $resolvedTeam['__division_name'];
        }

        return $attributes;
    }
}
