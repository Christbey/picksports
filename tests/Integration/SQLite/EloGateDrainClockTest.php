<?php

use App\Models\NBA\Team;
use App\Models\SportEloWriterGate;
use App\Services\Sports\Elo\EloBaselineAdmission;
use App\Services\Sports\Elo\EloSportRegistry;
use App\Services\Sports\Elo\EloWriterProtocol;
use App\Services\Sports\Elo\EloWriteTargetIdentity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\StandaloneEloTestCase;
use Tests\Support\EloClockFixture;

uses(StandaloneEloTestCase::class);

beforeEach(function (): void {
    EloClockFixture::prepare();
    config(['app.timezone' => 'America/Chicago', 'elo_integrity.enabled' => false,
        'elo_integrity.enabled_sports' => array_fill_keys(SportEloWriterGate::SPORTS, false),
        'elo_integrity.enabled_sports.nba' => true]);
    $this->travelTo(CarbonImmutable::parse('2026-12-07T02:00:00.987654Z'));
    Http::preventStrayRequests();
});

function drainClockRows(): array
{
    $out = [];
    foreach (['nba_teams', 'nba_games', 'nba_elo_ratings', 'sport_elo_season_initializations',
        'sport_elo_entity_heads', 'sport_elo_applications', 'sport_elo_application_effects'] as $table) {
        $out[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($r): array => (array) $r)->all();
    }
    $out['sport_elo_writer_gates'] = DB::table('sport_elo_writer_gates')->orderBy('sport')->get()->map(fn ($r): array => (array) $r)->all();

    return $out;
}

it('admits actual past UTC drain evidence without rewriting its source timestamp or app timezone', function (): void {
    $teams = Team::factory()->count(2)->create(['elo_rating' => 1500]);
    $definition = app(EloSportRegistry::class)->resolve('nba', 'team');
    // SQL-origin UTC TIMESTAMP(6) value: deliberately bypass Eloquent to reproduce the clone failure.
    DB::table('sport_elo_writer_gates')->where('sport', 'nba')->update(['mode' => 'admitting',
        'calculation_version' => $definition['version'], 'configuration_hash' => $definition['configuration_hash'],
        'drain_reference' => 'synthetic-raw-utc-clock-control', 'drain_verified_at' => '2026-12-07 01:59:00.123456']);
    $gate = SportEloWriterGate::findOrFail('nba');
    expect($gate->drain_verified_at->format('Y-m-d H:i:s.uP'))->toBe('2026-12-07 01:59:00.123456+00:00')
        ->and($gate->drain_verified_at->isFuture())->toBeFalse();
    $before = drainClockRows();
    $service = app(EloBaselineAdmission::class);
    $report = $service->inspect('nba', 2027, 'team', $teams->modelKeys());
    expect($report['apply_available'])->toBeTrue();
    $service->apply('nba', 2027, 'team', $teams->modelKeys(), $report['fingerprint'], 'synthetic-utc-drain-reviewed');
    $after = drainClockRows();
    foreach (['nba_teams', 'nba_games', 'nba_elo_ratings', 'sport_elo_writer_gates'] as $table) {
        expect($after[$table])->toBe($before[$table]);
    }
    expect($after['sport_elo_season_initializations'])->toHaveCount(2)
        ->and($after['sport_elo_entity_heads'])->toHaveCount(2)
        ->and(config('app.timezone'))->toBe('America/Chicago');

    config(['elo_integrity.write_target_fingerprints.nba' => app(EloWriteTargetIdentity::class)->describe(DB::connection())['fingerprint']]);
    DB::table('sport_elo_writer_gates')->where('sport', 'nba')->update(['mode' => 'active']);
    $locked = DB::connection()->transaction(fn () => app(EloWriterProtocol::class)->lockGate(DB::connection(), 'nba', $definition));
    expect($locked->drain_verified_at->format('Y-m-d H:i:s.u'))->toBe('2026-12-07 01:59:00.123456')
        ->and(config('app.timezone'))->toBe('America/Chicago');
});

it('still refuses actual future UTC drain evidence in admission and active writer checks', function (): void {
    $team = Team::factory()->create(['elo_rating' => 1500]);
    $definition = app(EloSportRegistry::class)->resolve('nba', 'team');
    DB::table('sport_elo_writer_gates')->where('sport', 'nba')->update(['mode' => 'admitting',
        'calculation_version' => $definition['version'], 'configuration_hash' => $definition['configuration_hash'],
        'drain_reference' => 'synthetic-future-utc-clock-control', 'drain_verified_at' => '2026-12-07 02:01:00.654321']);
    $before = drainClockRows();
    expect(SportEloWriterGate::findOrFail('nba')->drain_verified_at->isFuture())->toBeTrue();
    $service = app(EloBaselineAdmission::class);
    $report = $service->inspect('nba', 2027, 'team', [$team->id]);
    expect($report['apply_available'])->toBeFalse();
    expect(fn () => $service->apply('nba', 2027, 'team', [$team->id], $report['fingerprint'], 'synthetic-future-refusal'))
        ->toThrow(RuntimeException::class, 'writer mode or drain');
    expect(drainClockRows())->toBe($before);

    config(['elo_integrity.write_target_fingerprints.nba' => app(EloWriteTargetIdentity::class)->describe(DB::connection())['fingerprint']]);
    DB::table('sport_elo_writer_gates')->where('sport', 'nba')->update(['mode' => 'active']);
    $beforeActive = drainClockRows();
    expect(fn () => DB::connection()->transaction(fn () => app(EloWriterProtocol::class)->lockGate(DB::connection(), 'nba', $definition)))
        ->toThrow(RuntimeException::class, 'not active and coherent');
    expect(drainClockRows())->toBe($beforeActive)->and(config('app.timezone'))->toBe('America/Chicago');
});

it('persists offset drain instants as UTC with all six fractional digits retained', function (): void {
    $other = DB::table('sport_elo_writer_gates')->where('sport', '!=', 'nba')->orderBy('sport')->get()->map(fn ($r): array => (array) $r)->all();
    $gate = SportEloWriterGate::findOrFail('nba');
    $gate->drain_verified_at = '2026-12-06T19:59:00.123456-06:00';
    $gate->save();
    $past = $gate->fresh();
    expect($past->getRawOriginal('drain_verified_at'))->toBe('2026-12-07 01:59:00.123456')
        ->and($past->drain_verified_at->isFuture())->toBeFalse()
        ->and($past->toArray()['drain_verified_at'])->toBe('2026-12-07T01:59:00.123456Z');
    $gate->drain_verified_at = '2026-12-07T07:31:00.654321+05:30';
    $gate->save();
    $future = $gate->fresh();
    expect($future->getRawOriginal('drain_verified_at'))->toBe('2026-12-07 02:01:00.654321')
        ->and($future->drain_verified_at->isFuture())->toBeTrue()
        ->and(config('app.timezone'))->toBe('America/Chicago')
        ->and(DB::table('sport_elo_writer_gates')->where('sport', '!=', 'nba')->orderBy('sport')->get()->map(fn ($r): array => (array) $r)->all())->toBe($other);
});
