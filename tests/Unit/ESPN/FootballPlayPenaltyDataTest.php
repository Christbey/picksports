<?php

use App\DataTransferObjects\ESPN\FootballPlayData;

it('uses the typed provider penalty flag independently of numeric type identity or prose', function (array $raw, bool $expected) {
    $dto = FootballPlayData::fromEspnResponse(['id' => 'synthetic-play', ...$raw], 0);
    expect($dto->isPenalty)->toBe($expected)->and($dto->toArray()['is_penalty'])->toBe($expected);
})->with([
    'retained type24 ordinary play' => [['type' => ['id' => '24', 'text' => 'Pass Reception'], 'isPenalty' => false, 'text' => 'Pass complete for a gain.'], false],
    'retained penalty on other type' => [['type' => ['id' => '8', 'text' => 'Pass Incompletion'], 'isPenalty' => true, 'text' => 'Penalty. No Play.'], true],
    'retained nonpenalty type24' => [['type' => ['id' => '24'], 'isPenalty' => false], false],
    'flag true no label' => [['isPenalty' => true], true],
    'flag false beats label' => [['type' => ['text' => 'Penalty'], 'isPenalty' => false, 'text' => 'Penalty reviewed.'], false],
    'flag true beats nonpenalty prose' => [['isPenalty' => true, 'text' => 'Administrative entry.'], true],
]);

it('uses only an explicit penalty type label when the provider flag is absent', function (array $raw, bool $expected) {
    expect(FootballPlayData::fromEspnResponse($raw, 0)->isPenalty)->toBe($expected);
})->with([
    'exact label' => [['type' => ['id' => '999', 'text' => 'Penalty']], true],
    'normalized label' => [['type' => ['text' => ' PENALTY ']], true],
    'no numeric inference' => [['type' => ['id' => '24', 'text' => 'Pass Reception']], false],
    'no play is not a penalty classification' => [['type' => ['text' => 'No Play'], 'text' => 'No Play.'], false],
    'no guessing from negated prose' => [['type' => ['text' => 'Rush'], 'text' => 'No penalty on the play.'], false],
    'absent evidence' => [[], false],
]);

it('refuses an explicitly malformed penalty flag rather than casting it to true or false', function (mixed $flag) {
    expect(fn () => FootballPlayData::fromEspnResponse(['type' => ['id' => '24', 'text' => 'Penalty'], 'isPenalty' => $flag], 0))
        ->toThrow(UnexpectedValueException::class, 'ESPN football penalty flag must be boolean.');
})->with([null, 0, 1, 'false', 'true', [[]], [(object) ['value' => false]]]);
