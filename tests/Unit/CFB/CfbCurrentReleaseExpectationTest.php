<?php

use App\Exceptions\EloAdmissionRefused;
use App\Services\CFB\Elo\CfbCurrentReleaseExpectation;

function immutableCfbExpectationFixture(): array
{
    return ['release_public_id' => '01k'.str_repeat('0', 23), 'configuration_hash' => str_repeat('a', 64),
        'code_revision' => str_repeat('b', 40), 'write_target_fingerprint' => str_repeat('c', 64),
        'ledger_configuration_hash' => str_repeat('d', 64)];
}

it('owns five immutable scalar values instead of retaining caller array references or exposing writable fields', function (): void {
    $caller = immutableCfbExpectationFixture();
    $before = immutableCfbExpectationFixture();
    $input = [];
    foreach (array_keys($caller) as $key) {
        $input[$key] = &$caller[$key];
    }
    $value = CfbCurrentReleaseExpectation::fromArray($input);
    foreach (array_keys($caller) as $key) {
        $caller[$key] = 'changed';
    }
    expect($value->toArray())->toBe($before);
    $output = $value->toArray();
    $output['release_public_id'] = 'changed';
    expect($value->toArray())->toBe($before);
    expect(function () use ($value): void {
        $value->codeRevision = 'changed';
    })->toThrow(Error::class);
});

it('rejects malformed binding shapes before producing an expectation value', function (string $case): void {
    $input = immutableCfbExpectationFixture();
    match ($case) {
        'missing' => $input = array_diff_key($input, ['ledger_configuration_hash' => true]),
        'extra' => $input['other'] = true,
        'type' => $input['write_target_fingerprint'] = [],
        'overflow_ulid' => $input['release_public_id'] = '8'.substr($input['release_public_id'], 1),
        'hash_case' => $input['configuration_hash'] = str_repeat('A', 64),
        'code_length' => $input['code_revision'] = str_repeat('b', 41),
    };
    expect(fn () => CfbCurrentReleaseExpectation::fromArray($input))
        ->toThrow(EloAdmissionRefused::class, 'cfb_current_release_expectation_invalid');
})->with(['missing', 'extra', 'type', 'overflow_ulid', 'hash_case', 'code_length']);
