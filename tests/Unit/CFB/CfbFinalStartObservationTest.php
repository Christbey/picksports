<?php

use App\Exceptions\EloAdmissionRefused;
use App\Services\CFB\Elo\CfbFinalStartObservation;
use App\Services\Predictions\CanonicalPayloadHasher;
use Carbon\CarbonImmutable;

beforeEach(function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-02T14:00:00Z'));
});
afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

function finalStartRecoveryFixture(): array
{
    return [
        ['id' => 1, 'espn_event_id' => '9001', 'season' => 2026, 'status' => 'STATUS_FINAL',
            'home_team_id' => 1, 'away_team_id' => 2, 'home_provider_team_id' => '100', 'away_provider_team_id' => '200',
            'home_score' => 0, 'away_score' => 3],
        ['header' => ['id' => '9001', 'season' => ['year' => 2026], 'competitions' => [[
            'date' => '2026-09-01T12:00:00Z', 'dateValid' => true, 'timeValid' => true,
            'status' => ['type' => ['name' => 'STATUS_FINAL', 'completed' => true]],
            'competitors' => [['homeAway' => 'home', 'team' => ['id' => '100'], 'score' => '0'],
                ['homeAway' => 'away', 'team' => ['id' => '200'], 'score' => '3']],
        ]]]],
    ];
}

it('records a provider-declared final start only at actual server acquisition time', function (): void {
    [$source, $payload] = finalStartRecoveryFixture();
    $source['acquired_at_utc'] = '2000-01-01T00:00:00.000000Z';
    $before = $source;
    $receipt = (new CfbFinalStartObservation(new CanonicalPayloadHasher))->propose($source, $payload);
    expect($receipt['version'])->toBe(2)->and($receipt['kind'])->toBe('late_final_summary')
        ->and($receipt['policy'])->toBe(CfbFinalStartObservation::POLICY)
        ->and($receipt['first_observed_at_utc'])->toBe('2026-09-02T14:00:00.000000Z')
        ->and($receipt['facts']['kickoff_utc'])->toBe('2026-09-01T12:00:00Z')->and($source)->toBe($before);
});

it('preserves the exact first-known receipt when a later poll has equivalent accepted clock facts', function (): void {
    [$source, $payload] = finalStartRecoveryFixture();
    $builder = new CfbFinalStartObservation(new CanonicalPayloadHasher);
    $first = $builder->propose($source, $payload);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-03T14:00:00Z'));
    $payload['header']['competitions'][0]['date'] = '2026-09-01T07:00:00-05:00';
    expect($builder->propose($source, $payload, $first))->toBe($first);
});

it('creates a new current receipt for an actual changed final result without mutating the earlier receipt', function (): void {
    [$source, $payload] = finalStartRecoveryFixture();
    $builder = new CfbFinalStartObservation(new CanonicalPayloadHasher);
    $first = $builder->propose($source, $payload);
    $preserved = $first;
    $source['away_score'] = 4;
    $payload['header']['competitions'][0]['competitors'][1]['score'] = '4';
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-03T14:00:00Z'));
    $next = $builder->propose($source, $payload, $first);
    expect($next['facts_hash'])->not->toBe($first['facts_hash'])
        ->and($next['first_observed_at_utc'])->toBe('2026-09-03T14:00:00.000000Z')
        ->and($first)->toBe($preserved);
});

it('refuses mismatched event season participant sides and result facts rather than reconciling them implicitly', function (): void {
    [$source, $payload] = finalStartRecoveryFixture();
    $builder = new CfbFinalStartObservation(new CanonicalPayloadHasher);
    foreach (['header.id' => '9002', 'header.season.year' => 2025,
        'header.competitions.0.competitors.0.homeAway' => 'away',
        'header.competitions.0.competitors.0.team.id' => '999',
        'header.competitions.0.competitors.1.score' => '4'] as $path => $value) {
        $wrong = $payload;
        data_set($wrong, $path, $value);
        expect(fn () => $builder->propose($source, $wrong))->toThrow(EloAdmissionRefused::class);
    }
});

it('refuses a future start that contradicts the actual final status and acquisition clock', function (): void {
    [$source, $payload] = finalStartRecoveryFixture();
    $payload['header']['competitions'][0]['date'] = '2026-09-03T12:00:00Z';
    expect(fn () => (new CfbFinalStartObservation(new CanonicalPayloadHasher))->propose($source, $payload))
        ->toThrow(EloAdmissionRefused::class, 'cfb_final_start_future_start_contradicts_final');
});

it('refuses unknown clocks and changed existing receipt bytes instead of inventing an observation', function (): void {
    [$source, $payload] = finalStartRecoveryFixture();
    $builder = new CfbFinalStartObservation(new CanonicalPayloadHasher);
    foreach ([['date', '2026-09-01 12:00:00'], ['dateValid', false],
        ['status.type.detail', 'TBD'], ['date', '2026-02-30T12:00:00Z']] as [$path, $value]) {
        $wrong = $payload;
        data_set($wrong['header']['competitions'][0], $path, $value);
        expect(fn () => $builder->propose($source, $wrong))->toThrow(EloAdmissionRefused::class, 'cfb_final_start_clock_unconfirmed');
    }
    $receipt = $builder->propose($source, $payload);
    $receipt['first_observed_at_utc'] = '2026-09-02T13:00:00.000000Z';
    expect(fn () => $builder->propose($source, $payload, $receipt))
        ->toThrow(EloAdmissionRefused::class, 'cfb_final_start_existing_receipt_invalid');
});

it('refuses an unsupported future observation version instead of laundering it into a current receipt', function (): void {
    [$source, $payload] = finalStartRecoveryFixture();
    $builder = new CfbFinalStartObservation(new CanonicalPayloadHasher);
    $receipt = $builder->propose($source, $payload);
    $receipt['version'] = 99;
    $before = $receipt;
    expect(fn () => $builder->propose($source, $payload, $receipt))
        ->toThrow(EloAdmissionRefused::class, 'cfb_final_start_existing_observation_version_unsupported');
    expect($receipt)->toBe($before);
});

it('refuses a valid existing receipt owned by another local game or provider event', function (): void {
    [$source, $payload] = finalStartRecoveryFixture();
    $builder = new CfbFinalStartObservation(new CanonicalPayloadHasher);
    $receipt = $builder->propose($source, $payload);
    $otherGame = $source;
    $otherGame['id'] = 2;
    expect(fn () => $builder->propose($otherGame, $payload, $receipt))
        ->toThrow(EloAdmissionRefused::class, 'cfb_final_start_existing_receipt_wrong_owner');
    $otherEvent = $source;
    $otherEvent['espn_event_id'] = '9002';
    $otherPayload = $payload;
    $otherPayload['header']['id'] = '9002';
    expect(fn () => $builder->propose($otherEvent, $otherPayload, $receipt))
        ->toThrow(EloAdmissionRefused::class, 'cfb_final_start_existing_receipt_wrong_owner');
});

it('refuses rehashed malformed version-two facts before treating their scalar hashes as an admission', function (): void {
    [$source, $payload] = finalStartRecoveryFixture();
    $hasher = new CanonicalPayloadHasher;
    $builder = new CfbFinalStartObservation($hasher);
    $valid = $builder->propose($source, $payload);
    foreach ([['home_score', -1], ['home_score', true], ['game_id', '1'], ['home_provider_team_id', '0'],
        ['away_team_id', 1], ['kickoff_utc', '2026-02-30T12:00:00Z'], ['unexpected', array_fill(0, 1000, 'bounded')]] as [$field, $value]) {
        $wrong = $valid;
        $wrong['facts'][$field] = $value;
        $wrong['facts_hash'] = $hasher->hash(['policy' => CfbFinalStartObservation::POLICY, 'facts' => $wrong['facts']]);
        $wrong['receipt_hash'] = $hasher->hash(array_diff_key($wrong, ['receipt_hash' => true]));
        expect(fn () => $builder->propose($source, $payload, $wrong))
            ->toThrow(EloAdmissionRefused::class, 'cfb_final_start_existing_receipt_invalid');
    }
});
