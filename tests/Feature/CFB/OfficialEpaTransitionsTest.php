<?php

use App\Services\CFB\HistoricalEpaFallback;
use App\Services\CFB\OfficialEpaTransitions;
use App\Services\CFB\TrueEpaCalculator;

function officialEpaFixture(int $game, string $event, string $text): object
{
    $record = json_decode(file_get_contents(resource_path('data/cfb/official-epa-transitions.json')), true)[$game];
    $play = (object) ['game_id' => $game, 'espn_play_id' => $event, 'source_revision' => $record['revision'], 'play_text' => $text];
    [$play->possession_team_id, $play->period, $play->down, $play->distance, $play->yards_to_endzone, $play->play_type, $play->yards_gained] = $record['plays'][$event]['start'];

    return $play;
}

it('reprices reviewed states and rejects changed evidence or scores', function () {
    $p = officialEpaFixture(1826, 'ncaa-5850737-78', '#30 A.Broussard rush up the middle for a gain of 1 yard to the ARK1 (#28 A.Parker;#55 T.Williams).');
    $run = fn ($map) => (new HistoricalEpaFallback)->recover($p, null, 2, 2021, [159, 3], $map, app(TrueEpaCalculator::class), 1.0, null, 0.0);
    $start = ['1|2-3|1-10' => 4.0];
    expect($run($start))->toBeNull()
        ->and($run($start + ['2|1|1-10' => 5.0]))->toBe([4.0, 5.0, 0.0])
        ->and(OfficialEpaTransitions::matchPlay($p, 2022, 2, 0))->toBeNull()
        ->and(OfficialEpaTransitions::matchPlay($p, 2021, 2, 6))->toBeNull();
    foreach (['source_revision' => 'changed', 'play_text' => 'changed', 'is_penalty' => true, 'yards_gained' => 3] as $field => $value) {
        $changed = clone $p;
        $changed->$field = $value;
        expect(OfficialEpaTransitions::matchPlay($changed, 2021, 2, 0))->toBeNull();
    }
});

it('requires a scoreless opening kick and flips receiving possession', function () {
    $p = officialEpaFixture(2009, '401301033101849904', 'Owen Daffer kickoff for 65 yds for a touchback');
    $p->home_score = $p->away_score = 0;
    $map = ['1|7-10|61-70' => 0.7, '1|7-10|71-80' => 1.1];
    expect((new HistoricalEpaFallback)->recover($p, null, 0, 2021, [102, 4], $map, app(TrueEpaCalculator::class), 0.7, -1.1, null))->toBe([0.7, -1.1, 0.0])
        ->and(OfficialEpaTransitions::matchPlay($p, 2021, 1, null))->toBeNull();
    $p->away_score = 3;
    expect(OfficialEpaTransitions::matchPlay($p, 2021, 0, null))->toBeNull();
});
