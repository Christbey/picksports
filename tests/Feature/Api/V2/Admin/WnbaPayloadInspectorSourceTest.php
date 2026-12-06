<?php

use App\Models\CalculationRelease;
use App\Models\CalculationRun;
use App\Models\CanonicalPrediction;
use App\Models\EventInputSnapshot;
use App\Models\SportEvent;
use App\Models\User;
use App\Services\Api\V2\CanonicalSportPredictionQuery;
use App\Services\Api\V2\SportContextResolver;
use Illuminate\Database\Eloquent\Model;
use Laravel\Sanctum\Sanctum;

function selectedInspectorGame(string $sport, string $date = '2026-06-03'): Model
{
    $models = app(SportContextResolver::class)->resolve($sport)->models;
    $game = $models['game'];
    $team = $models['team'];

    return $game::factory()->create([
        'season' => 2026, 'season_type' => '2', 'game_date' => $date,
        'game_time' => '18:00:00', 'status' => 'STATUS_SCHEDULED',
        'home_team_id' => $team::factory(), 'away_team_id' => $team::factory(),
    ]);
}

function selectedInspectorNativePrediction(string $sport, Model $game, string $safety = 'verified'): CanonicalPrediction
{
    $event = SportEvent::factory()->create(['sport' => $sport, 'starts_at' => $game->game_date->toDateString().' 18:00:00']);
    $game->update(['sport_event_id' => $event->id]);
    $release = CalculationRelease::factory()->approved()->create(['sport' => $sport, 'phase' => 'pregame']);
    $snapshot = EventInputSnapshot::factory()->create([
        'sport' => $sport, 'sport_event_id' => $event->id,
        'pregame_safety_status' => $safety,
        'inputs' => ['home' => ['team_id' => $game->home_team_id], 'away' => ['team_id' => $game->away_team_id]],
        'captured_at' => '2026-06-02 11:59:00', 'cutoff_at' => '2026-06-03 18:00:00',
        'latest_source_available_at' => '2026-06-02 11:58:00',
    ]);
    $run = CalculationRun::factory()->create([
        'sport_event_id' => $event->id, 'event_input_snapshot_id' => $snapshot->id,
        'calculation_release_id' => $release->id, 'status' => 'succeeded',
    ]);
    $prediction = CanonicalPrediction::factory()->create([
        'sport' => $sport, 'sport_event_id' => $event->id, 'calculation_run_id' => $run->id,
        'phase' => 'pregame', 'generated_at' => '2026-06-02 11:59:00', 'publication_state' => 'draft', 'published_at' => null,
        'detail_source' => null, 'detail_sport' => null, 'detail_id' => null,
    ]);
    $prediction->update(['publication_state' => 'published', 'published_at' => '2026-06-02 12:00:00']);

    return $prediction;
}

it('counts only selected safe native forecasts in admin diagnostics', function (string $sport) {
    $this->travelTo(now()->setDate(2026, 6, 3)->setTime(10, 0));
    config(['prediction_lifecycle.canonical_reads.'.$sport => true]);
    Sanctum::actingAs(User::factory()->admin()->create());
    $prediction = app(SportContextResolver::class)->resolve($sport)->models['prediction'];
    $native = selectedInspectorNativePrediction($sport, selectedInspectorGame($sport));
    selectedInspectorNativePrediction($sport, selectedInspectorGame($sport, '2026-06-04'));
    selectedInspectorNativePrediction($sport, selectedInspectorGame($sport), 'quarantined');
    foreach (range(1, 3) as $unused) {
        $prediction::factory()->create(['game_id' => selectedInspectorGame($sport)->id]);
    }

    $response = $this->getJson('/api/v2/admin/payload-inspector?profile=dashboard&date=2026-06-03&sports='.$sport.'&include_payload=true')
        ->assertOk()
        ->assertJsonPath('data.payload.sports.0.predictions.prediction_source', 'canonical')
        ->assertJsonPath('data.payload.sports.0.predictions.available', true)
        ->assertJsonPath('data.payload.sports.0.predictions.for_date', 1)
        ->assertJsonPath('data.payload.sports.0.predictions.total', 2)
        ->assertJsonPath('data.payload.sports.0.dashboard_contract.status', 'passing');
    expect($response->json('data.payload.sports.0.predictions.latest_updated_at'))->toBe($native->generated_at->toIso8601String());
})->with(['wnba', 'nba', 'cbb']);

it('reports a canonical forecast gap without falling back to existing legacy rows', function (string $sport) {
    config(['prediction_lifecycle.canonical_reads.'.$sport => true]);
    Sanctum::actingAs(User::factory()->admin()->create());
    $prediction = app(SportContextResolver::class)->resolve($sport)->models['prediction'];
    $prediction::factory()->create(['game_id' => selectedInspectorGame($sport)->id]);

    $this->getJson('/api/v2/admin/payload-inspector?profile=dashboard&date=2026-06-03&sports='.$sport.'&include_payload=true')
        ->assertOk()
        ->assertJsonPath('data.payload.sports.0.predictions.prediction_source', 'canonical')
        ->assertJsonPath('data.payload.sports.0.predictions.available', true)
        ->assertJsonPath('data.payload.sports.0.predictions.for_date', 0)
        ->assertJsonPath('data.payload.sports.0.predictions.total', 0)
        ->assertJsonPath('data.payload.sports.0.predictions.latest_updated_at', null)
        ->assertJsonPath('data.payload.sports.0.dashboard_contract.warnings.0.code', 'dashboard_prediction_gap');
})->with(['wnba', 'nba', 'cbb']);

it('keeps explicit legacy diagnostics separate from native forecasts', function (string $sport) {
    config(['prediction_lifecycle.canonical_reads.'.$sport => false]);
    Sanctum::actingAs(User::factory()->admin()->create());
    $prediction = app(SportContextResolver::class)->resolve($sport)->models['prediction'];
    selectedInspectorNativePrediction($sport, selectedInspectorGame($sport));
    $prediction::factory()->create(['game_id' => selectedInspectorGame($sport)->id]);
    $prediction::factory()->create(['game_id' => selectedInspectorGame($sport, '2026-06-04')->id]);

    $this->getJson('/api/v2/admin/payload-inspector?profile=dashboard&date=2026-06-03&sports='.$sport.'&include_payload=true')
        ->assertOk()
        ->assertJsonPath('data.payload.sports.0.predictions.prediction_source', 'legacy')
        ->assertJsonPath('data.payload.sports.0.predictions.for_date', 1)
        ->assertJsonPath('data.payload.sports.0.predictions.total', 2);
})->with(['wnba', 'nba', 'cbb']);

it('keeps selected-source failures unavailable instead of substituting legacy diagnostics', function (string $sport) {
    config(['prediction_lifecycle.canonical_reads.'.$sport => true]);
    Sanctum::actingAs(User::factory()->admin()->create());
    $prediction = app(SportContextResolver::class)->resolve($sport)->models['prediction'];
    $prediction::factory()->create(['game_id' => selectedInspectorGame($sport)->id]);
    $reader = Mockery::mock(CanonicalSportPredictionQuery::class);
    $reader->shouldReceive('supports')->andReturn(true);
    $reader->shouldReceive('queryForSport')->once()->andThrow(new RuntimeException('Selected source unavailable.'));
    app()->instance(CanonicalSportPredictionQuery::class, $reader);

    $this->getJson('/api/v2/admin/payload-inspector?profile=dashboard&date=2026-06-03&sports='.$sport.'&include_payload=true')
        ->assertOk()
        ->assertJsonPath('data.payload.sports.0.predictions.prediction_source', 'canonical')
        ->assertJsonPath('data.payload.sports.0.predictions.available', false)
        ->assertJsonPath('data.payload.sports.0.predictions.total', 0)
        ->assertJsonPath('data.payload.sports.0.predictions.latest_updated_at', null)
        ->assertJsonPath('data.payload.sports.0.dashboard_contract.warnings.0.code', 'dashboard_predictions_unavailable');
})->with(['wnba', 'nba', 'cbb']);
