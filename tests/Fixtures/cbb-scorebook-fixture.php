<?php

/** Synthetic scorebook with the reviewed field/count contract, never production source evidence. */
function cbbScorebookSyntheticHtml(): string
{
    $periods = [1 => [], 2 => []];
    $scores = ['home' => 0, 'away' => 0];
    $row = function (int $period, string $side, string $action, ?int $points = null, string $clock = '19:00') use (&$periods, &$scores): void {
        $cells = [$clock, '', '', '', '', '', '', '', $action.' by SYNTHETIC'];
        $cells[$side === 'away' ? 1 : 5] = $cells[8];
        if ($points !== null) {
            $scores[$side] += $points;
            $cells[2] = (string) $scores['away'];
            $cells[4] = (string) $scores['home'];
        }
        $periods[$period][] = $cells;
    };
    foreach ([1 => ['away' => [14, 3, 4], 'home' => [11, 3, 5]], 2 => ['away' => [19, 5, 6], 'home' => [9, 1, 12]]] as $period => $sides) {
        foreach ($sides as $side => [$fg, $three, $ft]) {
            for ($i = 0; $i < $fg; $i++) {
                $row($period, $side, $i < $three ? 'GOOD 3PTR' : 'GOOD JUMPER', $i < $three ? 3 : 2);
            }
            for ($i = 0; $i < $ft; $i++) {
                $row($period, $side, 'GOOD FT', 1);
            }
        }
    }
    $extras = [];
    foreach (['away' => ['MISS 3PTR' => 20, 'MISS JUMPER' => 11, 'MISS FT' => 6, 'REBOUND OFF' => 13, 'REBOUND DEF' => 34, 'ASSIST' => 15, 'TURNOVER' => 13, 'STEAL' => 7, 'BLOCK' => 7, 'FOUL' => 18],
        'home' => ['MISS 3PTR' => 18, 'MISS JUMPER' => 29, 'MISS FT' => 7, 'REBOUND OFF' => 16, 'REBOUND DEF' => 20, 'ASSIST' => 10, 'TURNOVER' => 9, 'STEAL' => 9, 'BLOCK' => 3, 'FOUL' => 12]] as $side => $counts) {
        foreach ($counts as $action => $count) {
            for ($i = 0; $i < $count; $i++) {
                $extras[] = [$side, $action];
            }
        }
    }
    foreach (['SUB OUT' => 82, 'SUB IN' => 82, 'TIMEOUT MEDIA' => 9, 'TIMEOUT 30SEC' => 4, 'REBOUND DEADB' => 8] as $action => $count) {
        for ($i = 0; $i < $count; $i++) {
            $extras[] = [$i % 2 ? 'home' : 'away', $action];
        }
    }
    foreach ($extras as $index => [$side, $action]) {
        $period = count($periods[1]) < 263 ? 1 : 2;
        $row($period, $side, $action, clock: $index < 116 ? '--' : '18:00');
    }
    $html = '<html><body>Season2026-27 Date11/30/26 Time7:00 PM Attendance2267 SiteGreat Southern Bank Arena, Springfield, MO';
    $html .= '<table><caption>Team Score By Half</caption><tr><th>Team</th></tr><tr><td>Lindenwood</td><td>35</td><td>49</td><td>84</td></tr><tr><td>Missouri St.</td><td>30</td><td>31</td><td>61</td></tr></table>';
    foreach ($periods as $period => $rows) {
        $html .= '<table class="sidearm-table play-by-play"><caption>Play By Play - '.($period === 1 ? '1st' : '2nd').' Half</caption><tr>';
        foreach (['Time Remaining', 'Linden', 'Away Team Score', 'Play Team Indicator', 'Home Team Score', 'MOST', 'Game Score', 'Team Indicator', 'Play'] as $cell) {
            $html .= '<th>'.$cell.'</th>';
        }
        $html .= '</tr>';
        foreach ($rows as $cells) {
            $html .= '<tr>';
            foreach ($cells as $cell) {
                $html .= '<td>'.htmlspecialchars($cell, ENT_QUOTES).'</td>';
            }
            $html .= '</tr>';
        }
        $html .= '</table>';
    }

    return $html.'</body></html>';
}

function cbbScorebookIncoming(array $away = [33, 51], array $home = [30, 31]): array
{
    return ['header' => ['id' => '401928625', 'season' => ['year' => 2027], 'competitions' => [[
        'id' => '401928625', 'date' => '2026-12-01T01:00Z', 'neutralSite' => false,
        'competitors' => [
            ['homeAway' => 'home', 'team' => ['id' => '2623'], 'score' => '61', 'linescores' => array_map(fn ($v) => ['displayValue' => (string) $v], $home)],
            ['homeAway' => 'away', 'team' => ['id' => '2815'], 'score' => '84', 'linescores' => array_map(fn ($v) => ['displayValue' => (string) $v], $away)],
        ], 'status' => ['type' => ['name' => 'STATUS_FINAL'], 'period' => 2, 'displayClock' => '0:00'],
    ]]], 'gameInfo' => ['venue' => ['fullName' => 'Great Southern Bank Arena', 'address' => ['city' => 'Springfield', 'state' => 'MO']], 'attendance' => 2267], 'boxscore' => ['teams' => [['team' => ['id' => '2623'], 'statistics' => []], ['team' => ['id' => '2815'], 'statistics' => []]]]];
}
