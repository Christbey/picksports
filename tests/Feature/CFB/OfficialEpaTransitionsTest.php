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

it('uses the corrected 2020 sample only after that season', function () {
    $fallback = new HistoricalEpaFallback;
    $value = new ReflectionMethod($fallback, 'reviewedValue');
    $bucket = '1|4-6|41-50';
    expect($value->invoke($fallback, 2020, $bucket, []))->toBeNull()
        ->and($value->invoke($fallback, 2021, $bucket, []))->toBe(3.4)
        ->and($value->invoke($fallback, 2021, $bucket, [$bucket => 2.1]))->toBe(2.1)
        ->and($value->invoke($fallback, 2021, '1|4-6|91-100', []))->toBe(-10 / 23)
        ->and($value->invoke($fallback, 2021, '1|4-6|81-90', []))->toBe(1.0)
        ->and($value->invoke($fallback, 2017, '1|4-6|91-100', []))->toBeNull()
        ->and($value->invoke($fallback, 2021, '2|2-3|91-100', []))->toBe(-2 / 23);
});

it('restores only the missing prior evidence without counting 2020 twice', function () {
    config(['cfb.data.source_disk' => 's3']);
    $fallback = new HistoricalEpaFallback;
    $key = '2|2-3|91-100';
    (new ReflectionProperty($fallback, 'sums'))->setValue($fallback, [
        2020 => [$key => [-32, 8]],
        2021 => [$key => [7, 17]],
        2022 => [$key => [150, 40]],
    ]);
    $price = (new ReflectionMethod($fallback, 'reviewedValue'))->invoke($fallback, 2022, $key, []);
    expect($price)->toBe(-1.0);
});

it('prices the reviewed start for an omitted distance without changing the source', function () {
    $p = officialEpaFixture(1805, '401282083101966201', 'Tank Bigsby run for 4 yds to the GeoSt 7');
    $map = ['1|11-15|11-20' => 3.0, '2|7-10|1-10' => 4.0];
    expect((new HistoricalEpaFallback)->recover($p, null, 2, 2021, [1, 2], $map, app(TrueEpaCalculator::class), null, 4.0, 0.0))
        ->toBe([3.0, 4.0, 0.0])
        ->and($p->distance)->toBe(0);
});

it('requires a scoring flag and prices a touchdown with the actual ledger delta', function () {
    $p = officialEpaFixture(1802, '401281944101988501', 'Bo Nix pass complete to Shaun Shivers for 19 yds for a TD, (Anders Carlson KICK)');
    $run = fn ($delta) => (new HistoricalEpaFallback)->recover($p, null, 2, 2021, [1, 2], ['other' => 1.0], app(TrueEpaCalculator::class), null, 0.0, $delta);
    expect(OfficialEpaTransitions::matchPlay($p, 2021, 2, 7))->toBeNull();
    $p->is_scoring_play = true;
    expect($run(7))->toBe([3.875, 0.0, 7.0])
        ->and($run(6))->toBe([3.875, 0.0, 6.0])
        ->and(OfficialEpaTransitions::matchPlay($p, 2021, 2, 0))->toBeNull()
        ->and(OfficialEpaTransitions::matchPlay($p, 2021, 2, null))->toBeNull();
});

it('excludes the target year and future observations from the extended history', function () {
    $history = [2018 => ['x' => [12, 12]], 2019 => ['x' => [8, 8]], 2020 => ['x' => [400, 100]]];
    expect(HistoricalEpaFallback::pool($history, 2019, 'x'))->toBeNull()
        ->and(HistoricalEpaFallback::pool($history, 2020, 'x'))->toBe(1.0);
});

it('keeps the recorded kickoff start while pricing the verified receiving state', function () {
    $play = officialEpaFixture(2017, '401282641104959202', 'Gavin Stewart kickoff for 65 yds , Ty Chandler return for 19 yds to the NCaro 19');
    $map = ['4|16+|61-70' => -0.8, '1|7-10|61-70' => 1.25, '1|7-10|81-90' => 0.6];
    $run = fn () => (new HistoricalEpaFallback)->recover($play, null, 163, 2021, [37, 1], $map, app(TrueEpaCalculator::class), -0.8, null, 0.0);
    expect($run())->toBe([-0.8, -0.6, 0.0]);
    $play->distance = 10;
    expect($run())->toBeNull();
});
