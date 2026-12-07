<?php

use App\Application\Predictions\Data\CalculationReleaseData;
use App\Models\CalculationRelease;
use App\Models\NFL\Game;
use App\Models\NFL\Team;
use App\Models\SportEvent;
use App\Services\NFL\Predictions\NflCalculationReleaseDefinition;
use App\Services\NFL\Predictions\NflInputSnapshotBuilder;
use App\Services\NFL\Predictions\NflPregameMarketSnapshot;
use App\Services\NFL\Predictions\NflRecommendationInputBuilder;
use App\Services\Predictions\CanonicalPayloadHasher;
use Carbon\CarbonImmutable;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

it('identifies the real baseline builder training observation precision path', function (bool $training, bool $fractional) {
    config(['app.timezone' => 'America/Chicago']);
    $this->travelTo('2026-12-06T18:20:16.123456-06:00');
    $event = SportEvent::factory()->create(['sport' => 'nfl', 'starts_at' => now()->addDay()]);
    $game = Game::factory()->create(['sport_event_id' => $event->id, 'home_team_id' => Team::factory(),
        'away_team_id' => Team::factory(), 'season' => 2026, 'season_type' => 2, 'status' => 'STATUS_SCHEDULED',
        'game_date' => now()->addDay()->toDateString(), 'game_time' => now()->addDay()->format('H:i:s'), 'odds_data' => []]);
    foreach ([$event, $game, $game->homeTeam, $game->awayTeam] as $source) {
        $source->getConnection()->table($source->getTable())->where('id', $source->id)->update(['updated_at' => '2026-12-06 17:20:16']);
    }
    $event->refresh();
    $release = CalculationRelease::factory()->create(['sport' => 'nfl', 'input_schema_version' => NflCalculationReleaseDefinition::INPUT_SCHEMA_VERSION]);
    // Dependency payload matches NflTabularInputCapture::observe's original UTC6 contract.
    // All source selection, timestamp aggregation, and final DTO creation remain real.
    $context = ['version' => NflRecommendationInputBuilder::VERSION, 'outputs' => ['win_probability' => 0.6],
        'model_metadata' => ['true_epa' => ['applied' => false]],
        ...($training ? ['training_capture' => ['status' => 'captured', 'observed_at_utc' => now()->utc()->setMicrosecond($fractional ? 123456 : 0)->format('Y-m-d\TH:i:s.u\Z')]] : [])];
    $this->mock(NflRecommendationInputBuilder::class, fn ($m) => $m->shouldReceive('capture')->once()->andReturn($context));
    $this->mock(NflPregameMarketSnapshot::class, fn ($m) => $m->shouldReceive('capture')->once()->andReturn([
        'available' => true, 'captured_at' => now()->subMinute()->toIso8601String(), 'quotes' => [],
    ]));
    $dto = app(NflInputSnapshotBuilder::class)->build($event, CalculationReleaseData::fromModel($release));
    $hash = app(CanonicalPayloadHasher::class);
    $decoded = json_decode(json_encode($dto->inputs, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
    expect($hash->hash($dto->inputs))->toBe($hash->hash($decoded))
        ->and($dto->latestSourceAvailableAt->microsecond)->toBe($training && $fractional ? 123456 : 0)
        ->and(isset($dto->inputs['nfl_snapshot_clock']))->toBe($training);
    if ($training) {
        expect($dto->inputs['nfl_snapshot_clock']['latest_source_available_at_utc'])->toBe($fractional ? '2026-12-07T00:20:16.123456Z' : '2026-12-07T00:20:16.000000Z');
    }
    $sql = $dto->latestSourceAvailableAt->format('Y-m-d H:i:s');
    expect($hash->hash($dto->latestSourceAvailableAt) === $hash->hash(CarbonImmutable::parse($sql, config('app.timezone'))))->toBe(! ($training && $fractional));
})->with(['ordinary' => [false, false], 'whole UTC training clock' => [true, false], 'fractional UTC training clock' => [true, true]]);
