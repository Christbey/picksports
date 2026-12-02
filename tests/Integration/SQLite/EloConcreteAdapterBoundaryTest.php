<?php

use App\Actions\NBA\CalculateElo;
use App\Models\NFL\Game;
use App\Models\SportEloApplication;
use App\Models\SportEloWriterGate;
use App\Services\Sports\Elo\EloBaselineAdmission;
use App\Services\Sports\Elo\EloSportRegistry;
use App\Services\Sports\Elo\EloWriterCapabilities;
use App\Services\Sports\Elo\EloWriteTargetIdentity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\StandaloneEloTestCase;
use Tests\Support\EloClockFixture;

uses(StandaloneEloTestCase::class);

beforeEach(function (): void {
    EloClockFixture::prepare();
    Http::preventStrayRequests();
});

function concrete139State(): array
{
    $tables = ['sport_elo_applications', 'sport_elo_application_effects', 'sport_elo_entity_heads', 'sport_elo_season_initializations'];
    $rows = [];
    foreach ($tables as $table) {
        $rows[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    return $rows;
}

it('uses the real concrete adapter with explicit baseline and refuses corrected ancestry', function (string $sport): void {
    // No replacement/mock of EloWriterCapabilities: this exercises the shipped registry.
    expect(get_class(app(EloWriterCapabilities::class)))->toBe(EloWriterCapabilities::class);
    config(['elo_integrity.enabled' => true]);
    $definition = app(EloSportRegistry::class)->resolve($sport, 'team');
    $teamClass = $definition['entity_model'];
    $home = $teamClass::factory()->create(['elo_rating' => 1500]);
    $away = $teamClass::factory()->create(['elo_rating' => 1500]);
    SportEloWriterGate::whereKey($sport)->update(['mode' => 'admitting', 'protocol_version' => 1,
        'calculation_version' => $definition['version'], 'configuration_hash' => $definition['configuration_hash'],
        'drain_reference' => 'synthetic-owned-adapter-qualification', 'drain_verified_at' => now()->subMinute()]);
    $admission = app(EloBaselineAdmission::class);
    $report = $admission->inspect($sport, 2026, 'team', [$home->id, $away->id]);
    $admission->apply($sport, 2026, 'team', [$home->id, $away->id], $report['fingerprint'], 'synthetic-initial-rating-reviewed');
    config(['elo_integrity.write_target_fingerprints.'.$sport => app(EloWriteTargetIdentity::class)->describe(DB::connection())['fingerprint']]);
    SportEloWriterGate::whereKey($sport)->update(['mode' => 'active']);
    $gameClass = $definition['game_model'];
    $makeGame = function (string $day, string $time) use ($gameClass, $home, $away, $sport) {
        $factory = $gameClass::factory();
        if ($sport === 'mlb') {
            $factory = $factory->withSyntheticWallStart('UTC');
        }

        return $factory->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
            'season' => 2026, 'season_type' => 2, 'game_date' => $day, 'game_time' => $time,
            ...($sport === 'mlb' ? [] : ['neutral_site' => false]), 'status' => 'STATUS_FINAL', 'home_score' => 0, 'away_score' => 3]);
    };
    $first = $makeGame('2026-09-13', '12:00:00');
    $calculatorClass = 'App\\Actions\\'.strtoupper($sport).'\\CalculateElo';
    $calculator = new $calculatorClass;
    expect($calculator->execute($first)['skipped'])->toBeFalse();
    $beforeReplay = concrete139State();
    expect($calculator->execute($first)['skipped'])->toBeTrue();
    expect(concrete139State())->toBe($beforeReplay);
    $later = $makeGame('2026-09-13', '18:00:00');
    expect($calculator->execute($later)['skipped'])->toBeFalse();
    $next = $makeGame('2026-09-14', '18:00:00');
    $first->update(['home_score' => 21, 'away_score' => 0]);
    $before = concrete139State();
    $ratings = [$home->fresh()->getRawOriginal('elo_rating'), $away->fresh()->getRawOriginal('elo_rating')];
    expect(fn () => $calculator->execute($next))->toThrow(RuntimeException::class);
    expect(concrete139State())->toBe($before);
    expect([$home->fresh()->getRawOriginal('elo_rating'), $away->fresh()->getRawOriginal('elo_rating')])->toBe($ratings);
    expect(SportEloApplication::where('sport', $sport)->count())->toBe(2);
})->with(['nfl', 'nba', 'mlb', 'cbb', 'wcbb']);

it('keeps unsupported sports and protocol versions unavailable', function (): void {
    $capabilities = app(EloWriterCapabilities::class);
    foreach (['cfb', 'unknown'] as $sport) {
        expect($capabilities->supports($sport, 1))->toBeFalse();
    }
    expect($capabilities->supports('wnba', 1))->toBeTrue();
    foreach (SportEloWriterGate::SPORTS as $sport) {
        expect($capabilities->supports($sport, 0))->toBeFalse();
        expect($capabilities->supports($sport, 2))->toBeFalse();
    }
});

it('refuses a cross-sport calculator before reading or writing coordinated state', function (): void {
    $game = new Game;
    $before = concrete139State();
    expect(fn () => app(EloWriterCapabilities::class)->assertAdapter('nfl', $game, new CalculateElo))
        ->toThrow(RuntimeException::class, 'exact registered sport calculator');
    expect(concrete139State())->toBe($before);
});
