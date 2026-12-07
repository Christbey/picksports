<?php

use Illuminate\Support\Facades\Artisan;

it('documents nullable basketball leaderboard observations without closing other sport row fields', function () {
    expect(Artisan::call('api:v2-openapi-generate', ['--stdout' => true]))->toBe(0);
    $schema = data_get(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'components.schemas.SportPlayerLeaderboardRows.items');
    expect($schema['additionalProperties'])->toBeTrue()
        ->and($schema['properties']['points_per_game']['type'])->toBe(['number', 'null'])
        ->and($schema['properties']['estimated_epa_per_game']['type'])->toBe(['number', 'null'])
        ->and($schema['properties']['field_samples']['additionalProperties']['type'])->toBe('integer')
        ->and($schema['properties']['complete_box_score_games']['description'])->toContain('every included row')
        ->and($schema['properties']['minutes_samples']['description'])->toContain('positive minutes')
        ->and($schema['properties']['shooting_samples']['properties'])->toHaveKeys(['field_goals', 'three_point', 'free_throws']);
});

it('documents CFB observed-game denominators and nullable independent field coverage without changing basketball contracts', function () {
    expect(Artisan::call('api:v2-openapi-generate', ['--stdout' => true]))->toBe(0);
    $spec = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    $row = data_get($spec, 'components.schemas.SportPlayerLeaderboardRows.items');
    expect($row['additionalProperties'])->toBeTrue()
        ->and($row['properties']['games_played']['description'])->toContain('not proof of appearance')
        ->and($row['properties']['games_played_semantics']['enum'])->toBe(['observed_stat_games_not_participation'])
        ->and($row['properties']['receiving_yards_per_game']['type'])->toBe(['number', 'null'])
        ->and($row['properties']['field_samples']['description'])->toContain('receiving_targets')
        ->and($row['properties']['field_coverage']['additionalProperties']['properties'])->toHaveKeys(['observed_games', 'eligible_observed_stat_games', 'complete', 'excluded_authority_states'])
        ->and($row['properties']['field_coverage']['additionalProperties']['properties']['excluded_authority_states']['maxItems'])->toBe(0)
        ->and($row['properties']['observed_subtotals']['additionalProperties']['type'])->toBe(['number', 'null'])
        ->and($row['properties']['observed_subtotals']['description'])->toContain('no invented field_samples')
        ->and($row['properties']['field_authority']['items']['$ref'])->toBe('#/components/schemas/CfbPlayerCreditPublicProof')
        ->and($row)->not->toHaveKey('required');
    $proof = data_get($spec, 'components.schemas.CfbPlayerCreditPublicProof');
    expect($proof['additionalProperties'])->toBeFalse()
        ->and($proof['properties']['fields']['additionalProperties']['properties']['state']['enum'])->toContain('retired', 'unavailable')
        ->and($proof['properties'])->not->toHaveKey('provenance');
});
