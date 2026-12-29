<?php

use App\Models\CFB\Game;
use App\Services\CFB\Data\CfbReviewedFieldPosition;

it('recovers only corroborated field positions for the reviewed Sugar Bowl archive', function () {
    $game = (new Game)->forceFill(['espn_event_id' => '401677184']);
    $box = 'e95e3056285b075f3e2b641a218558512879834b73101f5a3e4319ea99cfa27d';
    $spot = ['team' => ['$ref' => 'https://example.org/teams/61?lang=en'], 'yardsToEndzone' => 0, 'yardLine' => 25, 'possessionText' => 'UGA 25'];
    $play = (object) ['source_revision' => '84111d1cf951fdace95559c684f006faffa0bb8942a1d663bc1a8165047d00ac', 'yards_to_endzone' => 0, 'source_state' => ['start' => $spot, 'end' => [...$spot, 'team' => ['$ref' => 'https://example.org/teams/87']]]];
    $service = new CfbReviewedFieldPosition;
    $fixed = $service->normalize($game, $box, collect([$play]))->first();
    expect($fixed->yards_to_endzone)->toBe(75)->and($fixed->source_state['end']['yardsToEndzone'])->toBe(25)
        ->and($play->source_state['start']['yardsToEndzone'])->toBe(0)
        ->and($service->normalize($game, 'changed', collect([$play]))->first())->toBe($play);
    $play->source_state['start']['possessionText'] = 'ND 25';
    expect($service->normalize($game, $box, collect([$play]))->first()->yards_to_endzone)->toBe(0);
});
