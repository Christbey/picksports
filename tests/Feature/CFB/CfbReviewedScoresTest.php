<?php

use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Services\CFB\Data\CfbReviewedScores;
use App\Services\CFB\PlayEpaDataService;

it('binds the duplicate touchdown review to both archives and verifies period totals', function () {
    $event = '401281944';
    $review = json_decode(file_get_contents(resource_path('data/cfb/reviewed-scores.json')), true)[$event];
    $game = (new Game)->forceFill(['espn_event_id' => $event]);
    $game->setRelation('homeTeam', (new Team)->forceFill(['espn_id' => '2']));
    $game->setRelation('awayTeam', (new Team)->forceFill(['espn_id' => '2006']));
    $plays = collect();
    $ledger = [];
    foreach ([['401281944101934401', '2', 1], ['401281944101934403', '2', 1], ['401281944101988501', '2', 1], ['401281944102854701', '2', 2], ['401281944102905501', '2', 2], ['401281944102968601', '2', 2], ['401281944102968608', '2', 2], ['401281944102999701', '2', 2], ['401281944103875001', '2', 3], ['401281944103889301', '2', 3], ['401281944103915801', '2', 3], ['401281944104867101', '2006', 4], ['401281944104975101', '2006', 4], ['401281944104997101', '2', 4]] as [$id,$team,$period]) {
        $plays->push((object) ['espn_play_id' => $id, 'period' => $period, 'source_revision' => $review['plays']]);
        $ledger[] = ['id' => $id, 'team' => ['id' => $team], 'period' => ['number' => $period]];
    }
    $competition = ['competitors' => []];
    foreach (['home' => [13, 24, 16, 7], 'away' => [0, 0, 0, 10]] as $side => $points) {
        $competition['competitors'][] = ['homeAway' => $side, 'linescores' => array_map(fn ($n) => ['displayValue' => (string) $n], $points)];
    }
    $service = new CfbReviewedScores;
    [$events,$matched,,$excluded] = $service->apply($game, $plays, $review['box'], $competition, $ledger);
    expect($matched)->toBeTrue()->and($excluded)->toHaveCount(2)->and(last($events)['homeScore'])->toBe(60)->and(last($events)['awayScore'])->toBe(10);
    expect($service->apply($game, $plays, 'changed', $competition, $ledger)[1])->toBeFalse();
    $competition['competitors'][0]['linescores'][0]['displayValue'] = '12';
    expect(fn () => $service->apply($game, $plays, $review['box'], $competition, $ledger))->toThrow(RuntimeException::class);
    $plays->first()->source_revision = 'changed';
    expect($service->apply($game, $plays, $review['box'], $competition, $ledger)[1])->toBeFalse();
});

it('excludes missing scoring plays and duplicate entries from EPA', function () {
    foreach (['score_boundary', 'excluded_score_entry'] as $flag) {
        expect((new PlayEpaDataService)->isEpaEligiblePlay((object) [$flag => true, 'down' => 1, 'distance' => 10, 'yards_to_endzone' => 50]))->toBeFalse();
    }
});

it('rejects a changed Army scoring ledger even on the reviewed play revision', function () {
    $game = (new Game)->forceFill(['espn_event_id' => '401874423']);
    $review = json_decode(file_get_contents(resource_path('data/cfb/reviewed-scores.json')), true)['401874423'];
    $plays = collect([(object) ['source_revision' => $review['plays']]]);
    $changed = [['id' => 'replacement']];
    expect((new CfbReviewedScores)->apply($game, $plays, 'new-box', [], $changed))->toBe([$changed, false, null, []]);
});
