<?php

namespace App\Services\CFB\Data;

use App\Models\CFB\Game;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Use the archived official scoring ledger; raw play score snapshots remain unchanged. */
class CfbScoringLedger
{
    public const VERSION = '3';

    public function normalize(Game $game, Collection $plays): Collection
    {
        $check = app(CfbDataReadiness::class)->acceptedCheck($game, 'boxscore');
        if (! $check) {
            return $plays;
        }
        $json = Storage::disk(config('cfb.data.source_disk', 'local'))->get($check->source_path);
        if (! is_string($json) || ! hash_equals($check->source_hash, hash('sha256', $json))) {
            throw new RuntimeException('Scoring ledger source hash mismatch.');
        }
        $payload = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        // Older archives without a ledger still undergo the original drive checks.
        if (! array_key_exists('scoringPlays', $payload)) {
            return $plays;
        }
        $competition = data_get($payload, 'header.competitions.0');
        if ((string) data_get($payload, 'header.id') !== (string) $game->espn_event_id
            || data_get($competition, 'status.type.name') !== 'STATUS_FINAL' || $game->status !== 'STATUS_FINAL') {
            throw new RuntimeException('Scoring ledger requires the matching final event.');
        }
        foreach (['home', 'away'] as $side) {
            $competitor = collect($competition['competitors'] ?? [])->firstWhere('homeAway', $side);
            if ((string) data_get($competitor, 'team.id') !== (string) $game->{$side.'Team'}->espn_id
                || ! is_numeric($competitor['score'] ?? null) || (int) $competitor['score'] !== (int) $game->{$side.'_score'}) {
                throw new RuntimeException('Scoring ledger final teams or scores disagree.');
            }
        }
        $ledger = $payload['scoringPlays'];
        if (! is_array($ledger)) {
            throw new RuntimeException('Invalid scoring ledger.');
        }
        $plays = app(CfbReviewedFieldPosition::class)->normalize($game, $check->source_hash, $plays);
        [$ledger, $reviewed, $boundary, $excluded] = app(CfbReviewedScores::class)->apply($game, $plays, $check->source_hash, $competition, $ledger);
        $positions = $plays->values()->pluck('espn_play_id')->flip();
        $allKickConversions = $this->allKickConversions($payload, $ledger);
        $scores = [];
        $eventScores = [];
        $home = $away = 0;
        $eventHome = $eventAway = 0;
        $snapshotsValid = $eventsProven = true;
        $previousPosition = -1;
        foreach ($ledger as $entry) {
            $id = (string) ($entry['id'] ?? '');
            $position = $positions->get($id);
            $nextHome = $entry['homeScore'] ?? null;
            $nextAway = $entry['awayScore'] ?? null;
            if ($id === '' || isset($scores[$id]) || $position === null || $position <= $previousPosition
                || ! is_numeric($nextHome) || ! is_numeric($nextAway)) {
                throw new RuntimeException('Scoring ledger is incomplete or out of order.');
            }
            $deltaHome = (int) $nextHome - $home;
            $deltaAway = (int) $nextAway - $away;
            $team = (string) data_get($entry, 'team.id');
            if (! in_array($team, [(string) $game->homeTeam->espn_id, (string) $game->awayTeam->espn_id], true)) {
                throw new RuntimeException('Scoring ledger contains an unknown scoring team.');
            }
            if (! (($deltaHome > 0 && $deltaAway === 0 && $team === (string) $game->homeTeam->espn_id)
                || ($deltaAway > 0 && $deltaHome === 0 && $team === (string) $game->awayTeam->espn_id))
                || ! in_array($deltaHome + $deltaAway, [1, 2, 3, 6, 7, 8], true)) {
                $snapshotsValid = false;
            }
            $points = $this->explicitEventPoints($entry, $allKickConversions);
            $eventsProven = $eventsProven && $points !== null;
            if ($team === (string) $game->homeTeam->espn_id) {
                $eventHome += $points ?? 0;
            } else {
                $eventAway += $points ?? 0;
            }
            $eventScores[$id] = [$eventHome, $eventAway];
            $home = (int) $nextHome;
            $away = (int) $nextAway;
            $scores[$id] = [$home, $away];
            $previousPosition = $position;
        }
        if (! $snapshotsValid || $home !== (int) $game->home_score || $away !== (int) $game->away_score) {
            if (! $eventsProven || $eventHome !== (int) $game->home_score || $eventAway !== (int) $game->away_score) {
                throw new RuntimeException('Scoring ledger does not reconcile both final scores from verified transitions or explicit scoring events.');
            }
            $scores = $eventScores;
        }
        $home = $away = 0;

        return $plays->map(function ($play) use ($scores, &$home, &$away, $reviewed, $boundary, $excluded) {
            $normalized = clone $play;
            if (in_array((string) $play->espn_play_id, $excluded, true)) {
                $normalized->is_scoring_play = false;
                $normalized->excluded_score_entry = true;
            }
            if (isset($scores[(string) $play->espn_play_id])) {
                [$home, $away] = $scores[(string) $play->espn_play_id];
                $normalized->is_scoring_play = true;
                if ($reviewed) {
                    $normalized->reviewed_score = true;
                    if ((string) $play->espn_play_id === $boundary) {
                        $normalized->score_boundary = true;
                        $normalized->is_scoring_play = false;
                    }
                }
                $normalized->scoring_ledger_verified = true;
            }
            $normalized->home_score = $home;
            $normalized->away_score = $away;

            return $normalized;
        });
    }

    /** Only explicit successful scoring events and observed conversion outcomes qualify. */
    private function explicitEventPoints(array $entry, array $allKickConversions = []): ?int
    {
        $type = strtolower((string) data_get($entry, 'type.text', ''));
        $kind = strtolower((string) data_get($entry, 'scoringType.name', ''));
        $text = strtolower((string) ($entry['text'] ?? ''));
        if ($kind === 'touchdown' || str_contains($type, 'touchdown')) {
            if (preg_match('/two[- ]point.*conversion.*failed|kick failed|kick no good|extra point.*(?:failed|no good|blocked)/', $text)) {
                return 6;
            }
            if (preg_match('/\([^()]*\bkick\)|extra point good/', $text)) {
                return 7;
            }
            if (preg_match('/two[- ]point.*conversion.*(?:good|successful)/', $text)) {
                return 8;
            }

            return ($allKickConversions[(string) data_get($entry, 'team.id')] ?? false) ? 7 : null;
        }
        if ($type === 'field goal good') {
            return 3;
        }
        if ($type === 'safety') {
            return 2;
        }
        if ($type === 'extra point good') {
            return 1;
        }
        if (in_array($type, ['two point pass', 'two point rush', 'two point run'], true)
            && str_contains($text, 'conversion') && ! preg_match('/failed|no good|blocked|no play/', $text)) {
            return 2;
        }

        return null;
    }

    /** Every touchdown has one successful kick only when the verified box proves N/N PATs for N touchdowns. */
    private function allKickConversions(array $payload, array $ledger): array
    {
        $touchdowns = [];
        $conflicts = [];
        foreach ($ledger as $entry) {
            if (data_get($entry, 'scoringType.name') === 'touchdown'
                || str_contains(strtolower((string) data_get($entry, 'type.text', '')), 'touchdown')) {
                $team = (string) data_get($entry, 'team.id');
                $touchdowns[$team] = ($touchdowns[$team] ?? 0) + 1;
                $points = $this->explicitEventPoints($entry);
                if ($points !== null && $points !== 7) {
                    $conflicts[$team] = true;
                }
            }
        }
        $proven = [];
        foreach ($payload['boxscore']['players'] ?? [] as $teamRow) {
            $team = (string) data_get($teamRow, 'team.id');
            $categories = collect($teamRow['statistics'] ?? [])->filter(fn ($row) => strtolower($row['name'] ?? '') === 'kicking');
            $category = $categories->first();
            $labels = $category['labels'] ?? [];
            if (! isset($touchdowns[$team]) || isset($conflicts[$team]) || $categories->count() !== 1 || empty($category['athletes'])
                || count(array_unique($labels)) !== count($labels) || array_diff(['XP', 'FG', 'PTS'], $labels)) {
                continue;
            }
            $made = $attempted = 0;
            $ids = [];
            $valid = true;
            foreach ($category['athletes'] as $athlete) {
                $id = (string) data_get($athlete, 'athlete.id');
                $stats = $athlete['stats'] ?? [];
                if (! ctype_digit($id) || (int) $id <= 0 || isset($ids[$id]) || count($stats) !== count($labels)) {
                    $valid = false;
                    break;
                }
                $ids[$id] = true;
                $stats = array_combine($labels, $stats);
                if (! preg_match('/^(\d+)\/(\d+)$/', (string) $stats['XP'], $xp)
                    || ! preg_match('/^(\d+)\/(\d+)$/', (string) $stats['FG'], $fg)
                    || ! ctype_digit((string) $stats['PTS']) || (int) $xp[1] > (int) $xp[2]
                    || (int) $fg[1] > (int) $fg[2] || (int) $stats['PTS'] !== (int) $xp[1] + 3 * (int) $fg[1]) {
                    $valid = false;
                    break;
                }
                $made += (int) $xp[1];
                $attempted += (int) $xp[2];
            }
            $proven[$team] = $valid && $made === $touchdowns[$team] && $attempted === $touchdowns[$team];
        }

        return $proven;
    }
}
