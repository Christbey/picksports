<?php

namespace App\Services\CFB\Data;

use App\Models\CFB\Game;
use Illuminate\Support\Collection;
use RuntimeException;

/** Reviewed scoring entries are in archived ledger order. Zero excludes a duplicate or overturned score.
 * The archive hashes bind the review to immutable input. Never infer points from a final margin.
 */
final class CfbReviewedScores
{
    private static ?array $reviews = null;

    public function apply(Game $game, Collection $plays, string $hash, array $competition, array $ledger): array
    {
        self::$reviews ??= json_decode(file_get_contents(resource_path('data/cfb/reviewed-scores.json')), true, flags: JSON_THROW_ON_ERROR);
        $review = self::$reviews[$game->espn_event_id] ?? null;
        // A provider refresh may change non-scoring fields. The caller has already
        // verified the complete archive hash, event, teams and final scores.
        $sameLedger = isset($review['ledger']) && hash_equals($review['ledger'],
            hash('sha256', json_encode($ledger, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)));
        if (! $review || ($review['box'] !== $hash && ! $sameLedger) || $plays->isEmpty() || ! $plays->every(fn ($p) => $p->source_revision === $review['plays'])) {
            return [$ledger, false, null, []];
        }
        if (! isset($review['points'])) {
            return [$ledger, true, null, []];
        }
        if (count($ledger) !== count($review['points'])) {
            throw new RuntimeException('Unexpected scoring entry count.');
        }
        $lines = [];
        foreach ($competition['competitors'] as $team) {
            $lines[$team['homeAway']] = array_map('intval', array_column($team['linescores'], 'displayValue'));
        }
        $running = ['home' => 0, 'away' => 0];
        $index = $plays->keyBy('espn_play_id');
        $result = $excluded = [];
        $boundary = null;
        foreach ($ledger as $j => $event) {
            $points = $review['points'][$j];
            if ($points === 0) {
                $excluded[] = (string) $event['id'];

                continue;
            }
            // CMU's first TD is absent from the feed. Ball State's official scoring summary
            // records Sullivan's 47-yard reception and Meeder's PAT before the 7-7 kickoff.
            // https://ballstatesports.com/news/2021/11/17/FB_CMURecap
            if ((string) $game->espn_event_id === '401309591' && $j === 1) {
                $boundary = '401309591101909104';
                $p = $index->get($boundary);
                if (! $p || $p->play_type !== 'Kickoff' || (int) $p->period !== 1 || (int) $p->home_score !== 7 || (int) $p->away_score !== 7 || $running !== ['home' => 7, 'away' => 0]) {
                    throw new RuntimeException('Missing witnessed score boundary.');
                }
                $result[] = ['id' => $boundary, 'team' => ['id' => $game->awayTeam->espn_id], 'homeScore' => 7, 'awayScore' => 7];
                $running['away'] = 7;
                $lines['away'][0] -= 7;
            }
            $p = $index->get($event['id']);
            $period = (int) $event['period']['number'];
            $side = match ((string) $event['team']['id']) {
                (string) $game->homeTeam->espn_id => 'home',
                (string) $game->awayTeam->espn_id => 'away',
                default => throw new RuntimeException('Unrecognized scoring team.'),
            };
            if (! $p || (int) $p->period !== $period || ! isset($lines[$side][$period - 1]) || ! in_array($points, [1, 2, 3, 6, 7, 8], true)) {
                throw new RuntimeException('Unverified scoring event.');
            }
            $running[$side] += $points;
            $lines[$side][$period - 1] -= $points;
            $event['homeScore'] = $running['home'];
            $event['awayScore'] = $running['away'];
            $result[] = $event;
        }
        if (array_filter([...$lines['home'], ...$lines['away']])) {
            throw new RuntimeException('Reviewed events disagree with period scores.');
        }

        return [$result, true, $boundary, $excluded];
    }
}
