<?php

use App\Services\CFB\HistoricalEpaFallback;
use App\Services\CFB\TrueEpaCalculator;

it('pools only exact prior buckets and requires twenty independent observations', function () {
    $history = [2020 => ['a' => [15, 10]], 2021 => ['a' => [5, 10]], 2022 => ['a' => [500, 100]], 2023 => ['b' => [10, 40]]];
    expect(HistoricalEpaFallback::pool($history, 2021, 'a'))->toBeNull()
        ->and(HistoricalEpaFallback::pool($history, 2022, 'a'))->toBe(1.0)
        ->and(HistoricalEpaFallback::pool($history, 2023, 'b'))->toBeNull();
});
it('requires verified next snap arithmetic and ignores the outcome', function () {
    $p = (object) ['period' => 1, 'play_type' => 'Rush', 'possession_team_id' => 1, 'down' => 1, 'distance' => 10, 'yards_to_endzone' => 65, 'yards_gained' => 3];
    $n = (object) ['period' => 1, 'possession_team_id' => 1, 'down' => 2, 'distance' => 7, 'yards_to_endzone' => 62, 'home_score' => 99];
    $run = fn () => (new HistoricalEpaFallback)->recover($p, $n, 3, 2025, [1, 2], ['2|7-10|61-70' => 1.25], app(TrueEpaCalculator::class), 1.0, null, 0);
    expect($run())->toBe([1.0, 1.25, 0.0]);
    $n->yards_to_endzone = 63;
    expect($run())->toBeNull();
    $n->yards_to_endzone = 62;
    $p->is_turnover = true;
    expect($run())->toBeNull();
    $p->is_turnover = false;
    $n->period = 2;
    expect($run())->toBeNull();
});
it('only confirms opening score on a witnessed kickoff', function () {
    $p = (object) ['period' => 1, 'clock' => '15:00', 'play_type' => 'Kickoff', 'possession_team_id' => 1, 'yards_to_endzone' => 65, 'home_score' => 0, 'away_score' => 0, 'source_state' => ['end' => ['down' => 1, 'distance' => 10, 'yardsToEndzone' => 75]]];
    $n = (object) ['period' => 1, 'possession_team_id' => 2, 'down' => 1, 'distance' => 10, 'yards_to_endzone' => 75];
    $run = fn () => (new HistoricalEpaFallback)->recover($p, $n, 0, 2025, [1, 2], ['1|7-10|71-80' => 1.0], app(TrueEpaCalculator::class), 0.1, -1.0, null);
    expect($run())->toBe([0.1, -1.0, 0.0]);
    $p->home_score = null;
    expect($run())->toBeNull();
});
