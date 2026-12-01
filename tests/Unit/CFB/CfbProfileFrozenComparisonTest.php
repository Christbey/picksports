<?php

use App\Services\CFB\Elo\CfbEloExecutionProfile;
use App\Services\CFB\Predictions\CfbFrozenBaselineComparison;
use Carbon\CarbonImmutable;

function profileFrozenComparisonInputs(): array
{
    $profile = CfbEloExecutionProfile::prospectiveFinalRecovery();
    $team = ['elo' => 1500, 'metrics' => ['fpi' => 0],
        'rating_evidence' => ['source' => 'cfbd_fpi', 'units' => 'points_above_average', 'season' => 2026, 'observed_at' => '2026-09-01T00:00:00Z'],
        'elo_evidence' => ['qualified' => true, 'model_version' => $profile->modelVersion,
            'observed_at' => '2026-09-01T00:00:00Z', 'record_time_policy' => $profile->recordTimePolicy,
            'ancestor_capture' => ['policy' => 'cfb-owned-ancestor-input-cohort-v2', 'execution_profile' => $profile->integrityConfiguration()]]];

    return ['event' => ['season' => 2026, 'neutral_site' => true], 'home' => [...$team, 'elo' => 1750], 'away' => $team];
}

function profileFrozenComparison(array $inputs): array
{
    return (new CfbFrozenBaselineComparison)->evaluate($inputs,
        CarbonImmutable::parse('2026-09-02T00:00:00Z'), CarbonImmutable::parse('2026-09-03T00:00:00Z'), 17);
}

it('compares supported frozen new evidence with the same fixed coefficients as the historical contract', function (): void {
    $inputs = profileFrozenComparisonInputs();
    $next = profileFrozenComparison($inputs);
    foreach (['home', 'away'] as $side) {
        // Preserve the old minimal frozen evidence contract; do not require newly invented provenance.
        $inputs[$side]['elo_evidence'] = ['qualified' => true, 'model_version' => 'cfb-elo-2.0.2', 'observed_at' => '2026-09-01T00:00:00Z'];
    }
    expect($next)->toBe(profileFrozenComparison($inputs))->and($next['paired'])->toBeTrue()
        ->and($next['margins']['corrected_elo'])->toBe(10.0)->and($next['errors']['corrected_elo'])->toBe(-7.0);
});

it('excludes inconsistent frozen profile evidence without substituting current data', function (string $case): void {
    $inputs = profileFrozenComparisonInputs();
    match ($case) {
        'fingerprint' => $inputs['home']['elo_evidence']['ancestor_capture']['execution_profile']['fingerprint_policy'] = 'other',
        'extra' => $inputs['home']['elo_evidence']['ancestor_capture']['execution_profile']['unexpected'] = true,
        'record_time' => $inputs['home']['elo_evidence']['record_time_policy'] = 'other',
        'cohort' => $inputs['home']['elo_evidence']['ancestor_capture']['policy'] = 'cfb-owned-ancestor-input-cohort-v1',
        'mixed' => $inputs['home']['elo_evidence']['model_version'] = 'cfb-elo-2.0.2',
    };
    $result = profileFrozenComparison($inputs);
    expect($result['paired'])->toBeFalse()->and($result['margins'])->not->toHaveKey('corrected_elo')
        ->and($result['margins'])->not->toHaveKey('fixed_half_blend')
        ->and($result['unavailable'])->toContain($case === 'mixed' ? 'corrected_elo_mixed_execution_profiles' : 'corrected_elo_unsupported_execution_profile');
})->with(['fingerprint', 'extra', 'record_time', 'cohort', 'mixed']);

it('does not turn a valid late model receipt into evidence available before the frozen capture', function (): void {
    $inputs = profileFrozenComparisonInputs();
    $inputs['home']['elo_evidence']['observed_at'] = '2026-09-04T00:00:00Z';
    $result = profileFrozenComparison($inputs);
    expect($result['paired'])->toBeFalse()->and($result['margins'])->not->toHaveKey('corrected_elo')
        ->and($result['unavailable'])->toContain('corrected_elo_missing_contemporaneous_provenance');
});
