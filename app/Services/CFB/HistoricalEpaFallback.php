<?php

namespace App\Services\CFB;

use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class HistoricalEpaFallback
{
    // Accepted regulation samples from 2021–24. For 2020 and 2025 only retained
    // baseline buckets were available, weighted by their original sample counts.
    private const ARCHIVE = 'cfb/reports/epa-rebuild-20261230/prior-state-sums-v1-f818787c3290f85ea4722c596a75b41ea490be8b5597af50afc684adee9d5f94.json.gz';

    private ?array $sums = null;

    public static function pool(array $seasons, int $year, string $key): ?float
    {
        $sum = $count = 0;
        foreach ($seasons as $source => $states) {
            if ($source < 2020 || $source >= $year || ! isset($states[$key])) {
                continue;
            }
            [$points, $samples] = $states[$key];
            $sum += $points;
            $count += $samples;
        }

        return $count >= 20 ? $sum / $count : null;
    }

    private function value(int $year, string $key, array $map): ?float
    {
        if (isset($map[$key])) {
            return $map[$key];
        }
        if ($year <= 2021 || config('cfb.data.source_disk') !== 's3') {
            return null;
        }
        if ($this->sums === null) {
            $body = Storage::disk('s3')->get(self::ARCHIVE);
            if (! $body || ! str_ends_with(self::ARCHIVE, hash('sha256', $body).'.json.gz')) {
                throw new RuntimeException('Unverified CFB prior-state evidence.');
            }
            $this->sums = json_decode(gzdecode($body), true, 32, JSON_THROW_ON_ERROR);
        }

        return self::pool($this->sums, $year, $key);
    }

    /** Return only a complete replacement. Never consume the next play's outcome. */
    public function recover(object $play, ?object $next, int $index, int $year, array $teams, array $map, TrueEpaCalculator $calculator, ?float $before, ?float $after, ?float $delta): ?array
    {
        $period = (int) $play->period;
        if (! $map || $year < 2021 || $year > 2026 || $period < 1 || $period > 4) {
            return null;
        }
        $official = OfficialEpaTransitions::matchPlay($play, $year, $index, $delta);
        if ($official !== null) {
            [$bucket, $sign] = $official;
            $startValue = $this->value($year, $calculator->stateKeyForPlay($play), $map);
            $endValue = $this->value($year, $bucket, $map);

            return $startValue === null || $endValue === null ? null : [$startValue, $sign * $endValue, 0.0];
        }

        $same = $next && (int) $next->period === $period
            && in_array((int) ($next->possession_team_id ?? 0), $teams, true)
            && isset($next->down, $next->distance, $next->yards_to_endzone)
            && $next->down >= 1 && $next->down <= 4 && $next->distance >= 0
            && $next->yards_to_endzone >= 1 && $next->yards_to_endzone <= 100;
        $clean = empty($play->is_turnover) && empty($play->is_penalty) && empty($play->is_scoring_play)
            && ! preg_match('/penalty|no play/i', (string) ($play->play_text ?? ''));
        $end = data_get($play->source_state ?? [], 'end');
        $matches = $same && isset($end['down'],$end['distance'],$end['yardsToEndzone'])
            && $end['down'] == $next->down && $end['distance'] == $next->distance
            && $end['yardsToEndzone'] == $next->yards_to_endzone;
        $own = $same && (int) $play->possession_team_id === (int) $next->possession_team_id;
        $nextKey = $same ? $calculator->stateKeyForPlay($next) : null;
        if ($delta === null && $index === 0 && $period === 1 && $clean && $matches && ! $own
            && $play->play_type === 'Kickoff' && $play->clock === '15:00' && $play->yards_to_endzone == 65
            && $next->down == 1 && (string) $play->home_score === '0' && (string) $play->away_score === '0'
            && $after !== null && isset($map[$nextKey]) && abs($after + $map[$nextKey]) < 0.001) {
            $delta = 0.0;
        }
        if ($delta === null) {
            return null;
        }
        if ($after === null) {
            if (! $same) {
                return null;
            }
            $gain = $play->yards_gained ?? null;
            $verified = $clean && $own && $delta == 0 && $gain !== null
                && in_array($play->play_type, ['Rush', 'Pass Reception', 'Pass Incompletion', 'Sack', 'Pass Completion'], true)
                && $play->yards_to_endzone - $gain == $next->yards_to_endzone
                && ($gain >= $play->distance
                    ? $next->down == 1 && $next->distance == min(10, $next->yards_to_endzone)
                    : $next->down == $play->down + 1 && $next->distance == $play->distance - $gain);
            if (! $verified) {
                $startTeam = data_get($play->source_state ?? [], 'start.team.id') ?? data_get($play->source_state ?? [], 'start.team.$ref');
                $endTeam = data_get($play->source_state ?? [], 'end.team.id') ?? data_get($play->source_state ?? [], 'end.team.$ref');
                if (! $matches || ! $startTeam || ! $endTeam || ($startTeam === $endTeam) !== $own) {
                    return null;
                }
            }
            $value = $this->value($year, $nextKey, $map);
            if ($value === null) {
                return null;
            }
            $after = $own ? $value : -$value;
        }
        $before ??= $this->value($year, $calculator->stateKeyForPlay($play), $map);

        return $before === null ? null : [$before, $after, $delta];
    }
}
