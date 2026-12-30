<?php

namespace App\Services\CFB;

/** Reviewed non-scoring transitions. No stored EPA, subsequent outcomes or season ratings. */
final class OfficialEpaTransitions
{
    private static ?array $games = null;

    /** @return array{string, int, ?string}|null End bucket, possession sign and optional reviewed start bucket. */
    public static function matchPlay(object $play, int $year, int $index, ?float $delta): ?array
    {
        if (! isset($play->game_id, $play->source_revision, $play->espn_play_id, $play->play_text)
            || ! empty($play->is_penalty) || ! empty($play->is_turnover) || ! empty($play->is_scoring_play)) {
            return null;
        }

        self::$games ??= json_decode(file_get_contents(resource_path('data/cfb/official-epa-transitions.json')), true, flags: JSON_THROW_ON_ERROR);
        $game = self::$games[$play->game_id] ?? null;
        $entry = $game['plays'][$play->espn_play_id] ?? null;
        if (! $entry || $game['season'] !== $year || $game['revision'] !== $play->source_revision) {
            return null;
        }

        $identity = [(int) $play->possession_team_id, (int) $play->period, (int) $play->down,
            (int) $play->distance, (int) $play->yards_to_endzone, $play->play_type,
            $play->yards_gained === null ? null : (int) $play->yards_gained, hash('sha256', $play->play_text)];
        if ($identity !== $entry['start']) {
            return null;
        }

        if ($entry['opening']) {
            if ($index !== 0 || $delta !== null || $identity[1] !== 1 || $entry['sign'] !== -1
                || (string) $play->home_score !== '0' || (string) $play->away_score !== '0') {
                return null;
            }
        } elseif ($delta !== 0.0) {
            return null;
        }

        return [$entry['end'], $entry['sign'], $entry['reviewedStart'] ?? null];
    }
}
