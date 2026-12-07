<?php

use App\Services\CFB\Data\CfbTeamStatProjection;
use App\Services\ESPN\FootballTeamStatParser;

function sackProjectionPayload(array $categories, string $team = 'away'): array
{
    return ['boxscore' => ['players' => [['team' => ['id' => $team], 'statistics' => $categories]]]];
}

it('uses only the opponents typed aggregate and preserves observed zero and equivalent duplicates', function (int $value) {
    $category = ['name' => 'defensive', 'keys' => ['tackles', 'sacks'], 'totals' => ['42', (string) $value],
        'athletes' => [['stats' => ['999', '999']]]];
    $projection = new CfbTeamStatProjection(new FootballTeamStatParser);
    expect($projection->parse([], sackProjectionPayload([$category, $category]), 'home', 'away'))->toBe(['sacksAllowed' => $value])
        ->and($projection->parse([], sackProjectionPayload([$category], 'home'), 'home', 'away'))->toBe([]);
})->with([0, 2]);

it('preserves direct observation precedence without interpreting conflicting fallback totals', function () {
    $projection = new CfbTeamStatProjection(new FootballTeamStatParser);
    $payload = sackProjectionPayload([['name' => 'defensive', 'keys' => ['sacks'], 'totals' => ['9']], ['name' => 'defensive', 'keys' => ['sacks'], 'totals' => ['7']]]);
    expect($projection->parse([['name' => 'sacksYardsLost', 'displayValue' => '0-0']], $payload, 'home', 'away')['sacksAllowed'])->toBe(0);
});

it('leaves unavailable aggregates unknown rather than summing athletes or defaulting zero', function (array $category) {
    $projection = new CfbTeamStatProjection(new FootballTeamStatParser);
    expect($projection->parse([], sackProjectionPayload([$category]), 'home', 'away'))->toBe([]);
})->with([
    'missing' => [[]],
    'athletes only' => [['name' => 'defensive', 'keys' => ['sacks'], 'athletes' => [['stats' => ['3']]]]],
    'unequal' => [['name' => 'defensive', 'keys' => ['sacks', 'tackles'], 'totals' => ['3']]],
    'duplicate key' => [['name' => 'defensive', 'keys' => ['sacks', 'sacks'], 'totals' => ['3', '3']]],
    'prose' => [['name' => 'defensive', 'keys' => ['sacks'], 'totals' => ['3 sacks']]],
    'fractional' => [['name' => 'defensive', 'keys' => ['sacks'], 'totals' => ['1.5']]],
    'negative' => [['name' => 'defensive', 'keys' => ['sacks'], 'totals' => ['-1']]],
    'overflow' => [['name' => 'defensive', 'keys' => ['sacks'], 'totals' => ['2147483648']]],
    'null' => [['name' => 'defensive', 'keys' => ['sacks'], 'totals' => [null]]],
]);

it('rejects conflicting valid aggregates and invalid opponent bindings', function () {
    $projection = new CfbTeamStatProjection(new FootballTeamStatParser);
    $payload = sackProjectionPayload([['name' => 'defensive', 'keys' => ['sacks'], 'totals' => ['2']], ['name' => 'defensive', 'keys' => ['sacks'], 'totals' => ['3']]]);
    expect(fn () => $projection->parse([], $payload, 'home', 'away'))->toThrow(DomainException::class, 'Conflicting')
        ->and(fn () => $projection->parse([], $payload, 'away', 'away'))->toThrow(DomainException::class, 'Distinct')
        ->and(fn () => $projection->parse([], $payload, 'home', ''))->toThrow(DomainException::class, 'Distinct');
});
