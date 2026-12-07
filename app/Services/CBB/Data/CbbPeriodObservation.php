<?php

namespace App\Services\CBB\Data;

use RuntimeException;

/** Reads observed bytes/data without evaluating JavaScript or fabricating API fields. */
class CbbPeriodObservation
{
    public function html(string $body, array $spec, array $totals): array
    {
        $pin = $spec['original_observation'];
        $this->require(strlen($body) === $pin['bytes'] && strlen($body) <= 4194304 && hash_equals($pin['sha256'], hash('sha256', $body)), 'Exact retained public HTML bytes required.');
        $this->require(preg_match('/window\[([\'\"])__espnfitt__\1\]\s*=\s*/', $body, $match, PREG_OFFSET_CAPTURE) === 1, 'Observed public HTML payload assignment unavailable.');
        $start = $match[0][1] + strlen($match[0][0]);
        $length = strlen($body);
        $depth = 0;
        $quoted = false;
        $escaped = false;
        $end = null;
        for ($i = $start; $i < $length; $i++) {
            $char = $body[$i];
            if ($quoted) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === '"') {
                    $quoted = false;
                }
            } elseif ($char === '"') {
                $quoted = true;
            } elseif ($char === '{') {
                $depth++;
            } elseif ($char === '}' && --$depth === 0) {
                $end = $i + 1;
                break;
            }
        }
        $this->require($end !== null, 'Complete observed JSON object required.');
        $data = json_decode(substr($body, $start, $end - $start), true, 128, JSON_THROW_ON_ERROR);
        $package = data_get($data, 'page.content.gamepackage');
        $stripe = $package['gmStrp'] ?? null;
        $this->require(is_array($stripe) && ($stripe['gid'] ?? null) === '401928625' && ($stripe['uid'] ?? null) === $spec['expected_uid'] && ($stripe['dt'] ?? null) === $spec['expected_utc_date'] && ($stripe['nm'] ?? null) === 'basketball' && (string) ($stripe['lgId'] ?? '') === '41' && ($stripe['statusState'] ?? null) === 'post' && ($stripe['config']['maxPeriods'] ?? null) === 2, 'Observed HTML event/date/final/no-overtime identity differs.');
        $teams = $stripe['tms'] ?? null;
        $this->require(is_array($teams) && count($teams) === 2, 'Two observed public HTML teams required.');
        $observed = [];
        foreach ($teams as $team) {
            $this->require(is_bool($team['isHome'] ?? null), 'Observed HTML team side unavailable.');
            $side = $team['isHome'] ? 'home' : 'away';
            $this->require(! isset($observed[$side]) && (string) ($team['id'] ?? '') === $totals[$side]['espn_id'] && $this->integer($team['score'] ?? null) === $totals[$side]['points'], 'Observed HTML team/final identity differs.');
            $periods = $this->values($team['linescores'] ?? null);
            $this->require($periods === $spec['old_'.$side], 'Observed HTML periods differ from reviewed original allocation.');
            $observed[$side] = ['provider_team_id' => (string) $team['id'], 'score' => $this->integer($team['score']), 'periods' => $periods];
        }

        $info = $package['gmInfo'] ?? [];
        $this->require(is_array($info) && ($info['attnd'] ?? null) === $totals['official_attendance'] && ($info['dtTm'] ?? null) === $spec['expected_utc_date'] && ($info['loc'] ?? '').', '.($info['locAddr']['city'] ?? '').', '.($info['locAddr']['state'] ?? '') === $totals['official_venue'], 'Observed HTML venue/attendance/date context differs.');

        return ['venue' => ['name' => $info['loc'], 'city' => $info['locAddr']['city'], 'state' => $info['locAddr']['state'], 'attendance' => $info['attnd']], 'format' => $pin['format'], 'event_id' => $stripe['gid'], 'uid' => $stripe['uid'], 'utc_date' => $stripe['dt'], 'teams' => $observed, 'html_season_observed' => null, 'season_binding' => $spec['season_binding'], 'body_sha256' => $pin['sha256'], 'body_bytes' => $pin['bytes'], 'url' => $pin['url']];
    }

    public function values(mixed $rows): array
    {
        $this->require(is_array($rows) && array_is_list($rows) && count($rows) === 2, 'Exactly two observed periods required.');

        return array_map(function ($row): int {
            if (! is_array($row)) {
                return $this->integer($row);
            }
            $this->require(array_key_exists('value', $row) || array_key_exists('displayValue', $row), 'Period numeric representation unavailable.');
            $value = array_key_exists('value', $row) ? $this->integer($row['value']) : $this->integer($row['displayValue']);
            if (array_key_exists('displayValue', $row)) {
                $this->require($this->integer($row['displayValue']) === $value, 'Period representations conflict.');
            }

            return $value;
        }, $rows);
    }

    public function replace(array $rows, array $values): array
    {
        $this->values($rows);
        $this->require(count($values) === 2, 'Two admitted period values required.');
        foreach ($rows as $index => &$row) {
            $next = $this->integer($values[$index]);
            if (! is_array($row)) {
                $row = is_string($row) ? (string) $next : $next;

                continue;
            }
            foreach (['value', 'displayValue'] as $field) {
                if (array_key_exists($field, $row)) {
                    $row[$field] = is_string($row[$field]) ? (string) $next : $next;
                }
            }
        }
        unset($row);

        return $rows;
    }

    private function integer(mixed $value): int
    {
        $this->require(is_int($value) || (is_string($value) && ctype_digit($value) && strlen($value) < 10), 'Period/score must be an observed nonnegative integer.');
        $this->require((int) $value >= 0, 'Negative period/score refused.');

        return (int) $value;
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new RuntimeException($message);
        }
    }
}
