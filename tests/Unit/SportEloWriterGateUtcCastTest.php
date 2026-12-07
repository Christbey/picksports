<?php

use App\Models\SportEloWriterGate;
use Carbon\CarbonImmutable;

it('roundtrips offset drain evidence as a UTC instant with microsecond precision', function () {
    $prior = date_default_timezone_get();
    date_default_timezone_set('America/Chicago');
    try {
        $gate = new SportEloWriterGate;
        $gate->drain_verified_at = '2026-12-06T19:54:15.328733-06:00';
        expect($gate->getAttributes()['drain_verified_at'])->toBe('2026-12-07 01:54:15.328733')
            ->and($gate->drain_verified_at)->toBeInstanceOf(CarbonImmutable::class)
            ->and($gate->drain_verified_at->format('Y-m-d H:i:s.uP'))->toBe('2026-12-07 01:54:15.328733+00:00')
            ->and($gate->toArray()['drain_verified_at'])->toBe('2026-12-07T01:54:15.328733Z')
            ->and(date_default_timezone_get())->toBe('America/Chicago');
        $gate->drain_verified_at = CarbonImmutable::parse('2026-12-07T07:24:15.654321+05:30');
        expect($gate->getAttributes()['drain_verified_at'])->toBe('2026-12-07 01:54:15.654321');
        $gate->drain_verified_at = null;
        expect($gate->drain_verified_at)->toBeNull();
    } finally {
        date_default_timezone_set($prior);
    }
});
