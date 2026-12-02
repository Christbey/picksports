<?php

use App\Exceptions\EloAdmissionRefused;
use App\Services\CFB\Elo\CfbFinalStartObservation;
use App\Services\CFB\Elo\CfbProducerClockReconciliation;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Support\CFB\CfbGameStart;
use Carbon\CarbonImmutable;

beforeEach(fn () => CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-02T14:00:00Z')));
afterEach(fn () => CarbonImmutable::setTestNow());

function cfbProducerReconciliationFixture(string $producer): array
{
    $source = ['id' => 1, 'espn_event_id' => '9001', 'season' => 2026, 'status' => 'STATUS_FINAL',
        'home_team_id' => 1, 'away_team_id' => 2, 'home_provider_team_id' => '100', 'away_provider_team_id' => '200',
        'home_score' => 0, 'away_score' => 3, 'game_date' => '2026-09-01 00:00:00', 'game_time' => '12:00:00'];
    $competition = ['date' => '2026-09-01T12:00:00Z', 'dateValid' => true, 'timeValid' => true,
        'status' => ['type' => ['name' => 'STATUS_FINAL', 'completed' => true]],
        'competitors' => [['homeAway' => 'home', 'team' => ['id' => '100'], 'score' => '0'],
            ['homeAway' => 'away', 'team' => ['id' => '200'], 'score' => '3']]];
    $actualSummary = ['header' => ['id' => '9001', 'season' => ['year' => 2026], 'competitions' => [$competition]]];
    $hash = new CanonicalPayloadHasher;
    $receipt = (new CfbFinalStartObservation($hash))->propose($source, $actualSummary);
    $source['kickoff_observation'] = $hash->encode($receipt);
    $storedReceipt = json_decode($source['kickoff_observation'], true, 8, JSON_THROW_ON_ERROR);
    $payload = in_array($producer, ['details_summary', 'scoreboard_summary'], true) ? $actualSummary
        : ['id' => '9001', 'season' => ['year' => 2026], 'date' => $competition['date'], 'status' => $competition['status'], 'competitions' => [$competition]];
    $clock = CfbGameStart::attributes($competition['date'], $competition,
        match ($producer) {
            'schedule' => 'espn_schedule', 'scoreboard' => 'espn_scoreboard', default => 'espn_verified_summary'
        }, '9001');

    return [$source, $payload, $clock, $storedReceipt];
}

it('preserves the original summary receipt across confirmed equivalent endpoint polls without time or provenance churn', function (string $producer): void {
    [$source, $payload, $clock, $stored] = cfbProducerReconciliationFixture($producer);
    $before = $source;
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-03T14:00:00Z'));
    $service = new CfbProducerClockReconciliation(new CfbFinalStartObservation(new CanonicalPayloadHasher), new CanonicalPayloadHasher);
    $actual = $service->reconcile($source, $source, $clock, $producer, $payload);
    expect($actual['kickoff_observation'])->toBe($stored)
        ->and($actual['kickoff_observation']['kind'])->toBe('late_final_summary')
        ->and($actual['kickoff_observation']['first_observed_at_utc'])->toBe('2026-09-02T14:00:00.000000Z')
        ->and($actual['game_date'])->toBe('2026-09-01')->and($actual['game_time'])->toBe('12:00:00')
        ->and($source)->toBe($before);
})->with(['schedule', 'scoreboard', 'details_summary', 'scoreboard_summary']);

it('refuses changed non-summary facts instead of fabricating a summary acquisition receipt', function (string $producer): void {
    [$source, $payload, $clock] = cfbProducerReconciliationFixture($producer);
    $next = [...$source, 'away_score' => 4];
    $payload['competitions'][0]['competitors'][1]['score'] = '4';
    $service = new CfbProducerClockReconciliation(new CfbFinalStartObservation(new CanonicalPayloadHasher), new CanonicalPayloadHasher);
    $caught = null;
    try {
        $service->reconcile($source, $next, $clock, $producer, $payload);
    } catch (EloAdmissionRefused $error) {
        $caught = $error;
    }
    expect($caught)->toBeInstanceOf(EloAdmissionRefused::class)
        ->and($caught->reason)->toBe('cfb_clock_producer_changed_non_summary_requires_verified_summary')
        ->and(json_decode($source['kickoff_observation'], true)['facts']['away_score'])->toBe(3);
})->with(['schedule', 'scoreboard']);

it('issues a changed receipt only from the actual verified-summary response and retains the old receipt', function (string $producer): void {
    [$source, $payload, $clock, $stored] = cfbProducerReconciliationFixture($producer);
    $before = $source;
    $next = [...$source, 'away_score' => 4];
    $payload['header']['competitions'][0]['competitors'][1]['score'] = '4';
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-03T14:00:00Z'));
    $service = new CfbProducerClockReconciliation(new CfbFinalStartObservation(new CanonicalPayloadHasher), new CanonicalPayloadHasher);
    $actual = $service->reconcile($source, $next, $clock, $producer, $payload);
    expect($actual['kickoff_observation']['facts']['away_score'])->toBe(4)
        ->and($actual['kickoff_observation']['first_observed_at_utc'])->toBe('2026-09-03T14:00:00.000000Z')
        ->and($actual['kickoff_observation']['receipt_hash'])->not->toBe($stored['receipt_hash'])
        ->and($source)->toBe($before);
    // Passing a scoreboard-shaped payload to a summary path is not a verified-summary response.
    expect(fn () => $service->reconcile($source, $next, $clock, $producer, ['id' => '9001', 'competitions' => $payload['header']['competitions']]))->toThrow(EloAdmissionRefused::class);
})->with(['details_summary', 'scoreboard_summary']);

it('refuses unknown time nonfinal and disagreeing participants without downgrading a retained v2 receipt', function (string $producer): void {
    [$source, $payload, $clock] = cfbProducerReconciliationFixture($producer);
    $service = new CfbProducerClockReconciliation(new CfbFinalStartObservation(new CanonicalPayloadHasher), new CanonicalPayloadHasher);
    foreach (['timeValid' => false, 'date' => 'TBD', 'competitors.0.team.id' => '999', 'status.type.name' => 'STATUS_SCHEDULED'] as $field => $value) {
        $wrong = $payload;
        data_set($wrong, 'competitions.0.'.$field, $value);
        if ($field === 'date') {
            $wrong['date'] = $value;
        }
        if ($field === 'status.type.name') {
            data_set($wrong, 'status.type.name', $value);
        }
        expect(fn () => $service->reconcile($source, $source, $clock, $producer, $wrong))->toThrow(EloAdmissionRefused::class);
    }
    // Every supplied endpoint status participates; top-level FINAL cannot mask competition contradictions.
    foreach (['status.type.completed' => null, 'competitions.0.status.type.completed' => null,
        'competitions.0.status.type.name' => 'STATUS_SCHEDULED', 'status' => null] as $field => $value) {
        $wrong = $payload;
        data_set($wrong, $field, $value);
        expect(fn () => $service->reconcile($source, $source, $clock, $producer, $wrong))->toThrow(EloAdmissionRefused::class);
    }
    $missing = $payload;
    unset($missing['status'], $missing['competitions'][0]['status']);
    expect(fn () => $service->reconcile($source, $source, $clock, $producer, $missing))->toThrow(EloAdmissionRefused::class);
})->with(['schedule', 'scoreboard']);

it('retains the exact existing v1 update shape without implicitly introducing late recovery', function (string $producer): void {
    [$source, $payload, $clock] = cfbProducerReconciliationFixture($producer);
    $source['kickoff_observation'] = (new CanonicalPayloadHasher)->encode($clock['kickoff_observation']);
    $service = new CfbProducerClockReconciliation(new CfbFinalStartObservation(new CanonicalPayloadHasher), new CanonicalPayloadHasher);
    expect($service->reconcile($source, $source, $clock, $producer, $payload))->toBe($clock)
        ->and($clock['kickoff_observation']['version'])->toBe(1);
})->with(['schedule', 'scoreboard', 'details_summary', 'scoreboard_summary']);

it('refuses a future stored version or changed local owner instead of laundering it through normal sync', function (): void {
    [$source, $payload, $clock] = cfbProducerReconciliationFixture('details_summary');
    $service = new CfbProducerClockReconciliation(new CfbFinalStartObservation(new CanonicalPayloadHasher), new CanonicalPayloadHasher);
    $wrong = [...$source, 'kickoff_observation' => '{"version":3}'];
    expect(fn () => $service->reconcile($wrong, $source, $clock, 'details_summary', $payload))->toThrow(EloAdmissionRefused::class);
    $next = [...$source, 'home_team_id' => 99];
    expect(fn () => $service->reconcile($source, $next, $clock, 'details_summary', $payload))->toThrow(EloAdmissionRefused::class);
});
