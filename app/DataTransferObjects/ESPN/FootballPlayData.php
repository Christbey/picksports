<?php

namespace App\DataTransferObjects\ESPN;

use UnexpectedValueException;

class FootballPlayData extends AbstractPlayData
{
    public function __construct(
        public ?string $espnPlayId,
        public int $sequenceNumber,
        public int $period,
        public string $clock,
        public ?string $playType,
        public string $playText,
        public ?int $down,
        public ?int $distance,
        public ?int $yardsToEndzone,
        public ?int $yardsGained,
        public bool $isScoringPlay,
        public bool $isTurnover,
        public bool $isPenalty,
        public ?int $homeScore,
        public ?int $awayScore,
        public ?string $possessionTeamEspnId,
    ) {}

    protected static function fromCommonAndRaw(array $common, array $play): static
    {
        return new static(
            espnPlayId: $common['espnPlayId'],
            sequenceNumber: $common['sequenceNumber'],
            period: $common['period'],
            clock: $common['clock'],
            playType: $common['playType'],
            playText: $common['playText'],
            down: self::intOrNull($play['start']['down'] ?? null),
            distance: self::intOrNull($play['start']['distance'] ?? null),
            yardsToEndzone: self::intOrNull($play['start']['yardsToEndzone'] ?? null),
            yardsGained: self::intOrNull($play['statYardage'] ?? null),
            isScoringPlay: self::boolOrFalse($play['scoringPlay'] ?? null),
            isTurnover: self::playTypeIn($play, ['26', '27', '28', '36']),
            isPenalty: self::penaltyFlag($play),
            homeScore: $common['homeScore'],
            awayScore: $common['awayScore'],
            possessionTeamEspnId: self::teamEspnId($play['start']['team'] ?? null),
        );
    }

    private static function penaltyFlag(array $play): bool
    {
        if (array_key_exists('isPenalty', $play)) {
            if (! is_bool($play['isPenalty'])) {
                throw new UnexpectedValueException('ESPN football penalty flag must be boolean.');
            }

            return $play['isPenalty'];
        }

        // Numeric play IDs are not a penalty contract. Older payloads without
        // the flag can identify a dedicated penalty only through its type label.
        $label = $play['type']['text'] ?? null;

        return is_string($label) && strtolower(trim($label)) === 'penalty';
    }

    protected function extraPlayFields(): array
    {
        return [
            'period' => $this->period,
            'clock' => $this->clock,
            'down' => $this->down,
            'distance' => $this->distance,
            'yards_to_endzone' => $this->yardsToEndzone,
            'yards_gained' => $this->yardsGained,
            'is_scoring_play' => $this->isScoringPlay,
            'is_turnover' => $this->isTurnover,
            'is_penalty' => $this->isPenalty,
        ];
    }

    /**
     * @param  array<string, mixed>|string|null  $teamData
     */
    protected static function teamEspnId(array|string|null $teamData): ?string
    {
        if (is_array($teamData)) {
            $directId = self::stringOrNull($teamData['id'] ?? null);
            if ($directId !== null) {
                return $directId;
            }

            $ref = self::stringOrNull($teamData['$ref'] ?? null);
            if ($ref !== null && preg_match('#/teams/(\d+)\b#', $ref, $matches) === 1) {
                return $matches[1];
            }
        }

        if (is_string($teamData) && preg_match('#/teams/(\d+)\b#', $teamData, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }
}
