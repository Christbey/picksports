<?php

namespace App\Services\CFB\Data;

use App\Models\CFB\Game;
use Illuminate\Support\Collection;

/** This archived feed uses a Georgia-relative yard line but zero distance to goal. */
final class CfbReviewedFieldPosition
{
    private const BOX = 'e95e3056285b075f3e2b641a218558512879834b73101f5a3e4319ea99cfa27d';

    private const PLAYS = '84111d1cf951fdace95559c684f006faffa0bb8942a1d663bc1a8165047d00ac';

    public function normalize(Game $game, string $box, Collection $plays): Collection
    {
        if ((string) $game->espn_event_id !== '401677184' || $box !== self::BOX
            || ! $plays->every(fn ($play) => $play->source_revision === self::PLAYS)) {
            return $plays;
        }

        return $plays->map(function ($play) {
            $copy = clone $play;
            $raw = $play->source_state;
            foreach (['start', 'end'] as $key) {
                $spot = $raw[$key] ?? [];
                if (($spot['yardsToEndzone'] ?? null) !== 0) {
                    continue;
                }
                $distance = $this->distance($spot);
                if ($distance === null) {
                    continue;
                }
                $raw[$key]['yardsToEndzone'] = $distance;
                if ($key === 'start') {
                    $copy->yards_to_endzone = $distance;
                }
            }
            $copy->source_state = $raw;

            return $copy;
        });
    }

    private function distance(array $spot): ?int
    {
        $line = $spot['yardLine'] ?? null;
        $text = $spot['possessionText'] ?? '';
        if (! is_int($line) || $line < 1 || $line > 99 || ! preg_match('~/teams/(61|87)(?:[?]|$)~', $spot['team']['$ref'] ?? '', $team)) {
            return null;
        }
        if ($text === '50' && $line === 50) {
            return 50;
        }
        if (! preg_match('/^(UGA|ND) ([0-9]{1,2})$/', $text, $match) || (int) $match[2] > 50
            || ($match[1] === 'UGA' ? (int) $match[2] : 100 - (int) $match[2]) !== $line) {
            return null;
        }

        return $team[1] === '61' ? 100 - $line : $line;
    }
}
