<?php

use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CalculationRelease;
use App\Models\NFL\Game;
use App\Models\NFL\Team;
use App\Models\PredictionFeatureSnapshot;
use App\Services\NFL\NflHistoricalForecastArchive;
use App\Services\NFL\Predictions\NflCalculationReleaseRegistrar;
use App\Services\Predictions\CalculationReleaseManager;
use App\Services\Predictions\HistoricalForecastArchive;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

afterEach(fn () => $this->travelBack());

it('retires only NFL predecessors already active at the actual replacement instant', function (string $oldAt, string $replacementAt, bool $retired): void {
    config()->set('app.timezone', 'America/Chicago');
    $old = app(NflCalculationReleaseRegistrar::class)->register('1.0.0', effectiveAt: CarbonImmutable::parse($oldAt));
    $before = $old->fresh()->getAttributes();
    $this->artisan('nfl:register-calculation-release', [
        '--replace-active' => true, '--release-version' => '1.3.2',
        '--effective-at' => $replacementAt,
    ])->assertSuccessful();
    $fresh = $old->fresh();
    expect($fresh->status)->toBe($retired ? 'retired' : 'approved');
    if ($retired) {
        expect($fresh->retired_at_utc->equalTo(CarbonImmutable::parse($replacementAt)))->toBeTrue();
    } else {
        expect($fresh->getAttributes())->toBe($before);
    }
})->with([
    'first-hour predecessor past in second hour' => ['2026-11-01T06:30:00Z', '2026-11-01T07:15:00Z', true],
    'second-hour predecessor future in first hour' => ['2026-11-01T07:30:00Z', '2026-11-01T06:45:00Z', false],
]);

it('retains the known UTC activation when NFL replacement registration is repeated', function (): void {
    config()->set('app.timezone', 'America/Chicago');
    $registrar = app(NflCalculationReleaseRegistrar::class);
    $release = $registrar->register('1.3.2', effectiveAt: CarbonImmutable::parse('2026-11-01T07:30:00Z'));
    $before = $release->fresh()->getAttributes();
    $this->artisan('nfl:register-calculation-release', [
        '--replace-active' => true, '--release-version' => '1.3.2',
        '--effective-at' => '2026-11-01T09:00:00Z',
    ])->assertSuccessful();
    expect($release->fresh()->getAttributes())->toBe($before);
});

it('refuses NFL replacement against an ambiguous legacy activation without changing any release', function (): void {
    config()->set('app.timezone', 'America/Chicago');
    $release = app(NflCalculationReleaseRegistrar::class)->register('1.3.2', approve: false);
    $release->fill(['status' => 'approved', 'effective_at' => '2026-11-01 01:30:00', 'approved_at' => '2026-11-01 00:00:00'])->save();
    $before = DB::table('calculation_releases')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    expect(fn () => $this->artisan('nfl:register-calculation-release', [
        '--replace-active' => true, '--release-version' => '1.3.2',
        '--effective-at' => '2026-11-01T09:00:00Z',
    ])->run())->toThrow(PredictionLifecycleException::class, 'does not identify one historical instant');
    expect(DB::table('calculation_releases')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all())->toBe($before)
        ->and(DB::connection()->transactionLevel())->toBe(0);
});

it('uses the second-hour UTC cutover for historical forecast archives', function (string $sport): void {
    config()->set('app.timezone', 'America/Chicago');
    config()->set('prediction_lifecycle.canonical_reads.'.$sport, true);
    $release = app(CalculationReleaseManager::class)->approve(
        CalculationRelease::factory()->create(['sport' => $sport]),
        'synthetic-archive-owner', 'Synthetic exact cutover control.',
        CarbonImmutable::parse('2026-11-01T07:30:00Z'),
    );
    $gameClass = $sport === 'nfl' ? Game::class : App\Models\NBA\Game::class;
    $teamClass = $sport === 'nfl' ? Team::class : App\Models\NBA\Team::class;
    $game = $gameClass::factory()->create([
        'home_team_id' => $teamClass::factory(), 'away_team_id' => $teamClass::factory(),
        'status' => 'STATUS_FINAL', 'home_score' => 24, 'away_score' => 17,
        'game_date' => '2026-11-01', 'game_time' => '07:15:00',
    ]);
    $start = CarbonImmutable::parse('2026-11-01T07:15:00Z');
    $snapshot = PredictionFeatureSnapshot::create([
        'sport' => $sport, 'prediction_table' => $sport.'_predictions', 'prediction_id' => 123,
        'game_id' => $game->id, 'model_version' => 'synthetic-history', 'feature_version' => 'test',
        'blend_version' => 'test', 'features' => [],
        'outputs' => ['predicted_spread' => 3.5, 'predicted_total' => 43, 'win_probability' => 0.6],
        'generated_at' => $start->subHours(2), 'features_available_at' => $start->subHours(3),
        'game_start_at' => $start, 'pregame_safe' => true, 'availability_status' => 'observed_pregame',
    ]);
    $result = $sport === 'nfl' ? app(NflHistoricalForecastArchive::class)->forGame($game)
        : app(HistoricalForecastArchive::class)->forGame($game, $sport);
    expect($result['snapshot_id'] ?? null)->toBe($snapshot->id)
        ->and($result['known_before_kickoff'] ?? null)->toBeTrue()
        ->and($release->fresh()->effective_at_utc->equalTo(CarbonImmutable::parse('2026-11-01T07:30:00Z')))->toBeTrue();
})->with(['nfl', 'nba']);

it('leaves display-only history unavailable for an ambiguous legacy cutover without failing the game page service', function (string $sport): void {
    config()->set('app.timezone', 'America/Chicago');
    config()->set('prediction_lifecycle.canonical_reads.'.$sport, true);
    $release = CalculationRelease::factory()->approved()->create([
        'sport' => $sport, 'effective_at' => '2026-11-01 01:30:00',
    ]);
    $gameClass = $sport === 'nfl' ? Game::class : App\Models\NBA\Game::class;
    $teamClass = $sport === 'nfl' ? Team::class : App\Models\NBA\Team::class;
    $game = $gameClass::factory()->create([
        'home_team_id' => $teamClass::factory(), 'away_team_id' => $teamClass::factory(),
        'status' => 'STATUS_FINAL', 'home_score' => 24, 'away_score' => 17,
        'game_date' => '2026-10-31', 'game_time' => '20:00:00',
    ]);
    $before = $release->fresh()->getAttributes();
    expect(CalculationRelease::query()->count())->toBe(1)
        ->and($release->getRawOriginal('effective_at'))->toBe('2026-11-01 01:30:00');
    $result = $sport === 'nfl' ? app(NflHistoricalForecastArchive::class)->forGame($game)
        : app(HistoricalForecastArchive::class)->forGame($game, $sport);
    expect($result)->toBeNull()->and($release->fresh()->getAttributes())->toBe($before);
})->with(['nfl', 'nba']);
