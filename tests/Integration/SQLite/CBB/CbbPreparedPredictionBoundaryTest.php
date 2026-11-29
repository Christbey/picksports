<?php

use App\Actions\CBB\GeneratePrediction;
use App\Exceptions\EloAdmissionRefused;
use App\Jobs\Predictions\GeneratePredictionNarrative;
use App\Models\CBB\Game;
use App\Models\CBB\Team;
use App\Models\ModelRun;
use App\Models\PredictionFeatureSnapshot;
use App\Models\SportEvent;
use App\Services\CBB\CbbSeasonInitializer;
use App\Services\CBB\CbbSeasonInputs;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

beforeEach(function (): void {
    $this->travelTo('2026-11-02 12:00:00');
    Http::preventStrayRequests();
    Queue::fake();
    $this->mock(CbbSeasonInitializer::class)->shouldReceive('initialize')->andReturn(0);
    $this->home = Team::factory()->create(['elo_rating' => 1700]);
    $this->away = Team::factory()->create(['elo_rating' => 1400]);
    $event = SportEvent::factory()->create([
        'sport' => 'cbb', 'season' => 2027, 'season_type' => '2',
        'status' => 'STATUS_SCHEDULED', 'starts_at' => '2026-11-03 01:00:00',
    ]);
    $this->game = Game::factory()->create([
        'sport_event_id' => $event->id,
        'home_team_id' => $this->home->id, 'away_team_id' => $this->away->id,
        'season' => 2027, 'season_type' => 2, 'game_date' => '2026-11-03',
        'game_time' => '01:00:00', 'status' => 'STATUS_SCHEDULED',
    ]);
});

it('refuses changed persisted CBB source identity after standalone input preparation', function (string $source): void {
    $changed = false;
    $this->mock(CbbSeasonInputs::class)->shouldReceive('forTeam')->andReturnUsing(function () use (&$changed, $source): array {
        if (! $changed) {
            $changed = true;
            if ($source === 'game') {
                $this->game->update(['neutral_site' => ! $this->game->neutral_site]);
            } elseif ($source === 'event') {
                $event = $this->game->sportEvent()->firstOrFail();
                $event->update(['neutral_site' => ! $event->neutral_site]);
            } else {
                $this->home->update(['elo_rating' => 1800]);
            }
        }

        return ['metric' => null, 'evidence' => ['source' => 'baseline', 'provisional' => true]];
    });
    expect(fn () => app(GeneratePrediction::class)->execute($this->game))->toThrow(EloAdmissionRefused::class, 'cbb_prediction_source_changed_during_preview');
    expect($changed)->toBeTrue()
        ->and($this->game->prediction()->exists())->toBeFalse()
        ->and(PredictionFeatureSnapshot::where('sport', 'cbb')->count())->toBe(0)
        ->and(ModelRun::where('sport', 'cbb')->count())->toBe(0);
    Queue::assertNothingPushed();
})->with(['game', 'team', 'event']);

it('publishes no CBB rows or narrative when preparation crosses tipoff', function (): void {
    $this->mock(CbbSeasonInputs::class)->shouldReceive('forTeam')->andReturnUsing(function (): array {
        $this->travelTo('2026-11-03 12:00:00');

        return ['metric' => null, 'evidence' => ['source' => 'baseline', 'provisional' => true]];
    });
    expect(fn () => app(GeneratePrediction::class)->execute($this->game))->toThrow(LogicException::class, 'rolled back');
    expect($this->game->prediction()->exists())->toBeFalse()
        ->and(PredictionFeatureSnapshot::where('sport', 'cbb')->count())->toBe(0)
        ->and(ModelRun::where('sport', 'cbb')->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('persists prepared CBB data and dispatches its narrative only after publication commits', function (): void {
    $this->mock(CbbSeasonInputs::class)->shouldReceive('forTeam')->andReturn([
        'metric' => null, 'evidence' => ['source' => 'baseline', 'provisional' => true],
    ]);
    $action = new class extends GeneratePrediction
    {
        public ?int $narrativeTransactionLevel = null;

        protected function dispatchNarrativeGeneration(Model $prediction): void
        {
            $this->narrativeTransactionLevel = DB::connection()->transactionLevel();
            expect($prediction->exists)->toBeTrue();
            parent::dispatchNarrativeGeneration($prediction);
        }
    };
    $prediction = $action->execute($this->game);
    expect($prediction)->not->toBeNull()
        ->and($action->narrativeTransactionLevel)->toBe(0)
        ->and(PredictionFeatureSnapshot::where('sport', 'cbb')->where('prediction_id', $prediction->id)->count())->toBe(1);
    Queue::assertPushed(GeneratePredictionNarrative::class);
});

it('refuses a foreign CBB caller connection before initializer or source reads', function (): void {
    config(['database.connections.cbb_foreign' => array_replace(config('database.connections.sqlite'), ['database' => ':memory:'])]);
    $foreign = (clone $this->game)->setConnection('cbb_foreign');
    $initializer = Mockery::mock(CbbSeasonInitializer::class);
    $initializer->shouldNotReceive('initialize');
    $this->app->instance(CbbSeasonInitializer::class, $initializer);
    try {
        expect(fn () => app(GeneratePrediction::class)->execute($foreign))->toThrow(EloAdmissionRefused::class, 'cbb_prediction_connection_changed_during_preview');
        expect($this->game->prediction()->exists())->toBeFalse()
            ->and(PredictionFeatureSnapshot::where('sport', 'cbb')->count())->toBe(0);
        Queue::assertNothingPushed();
    } finally {
        DB::purge('cbb_foreign');
    }
});

it('refuses a CBB game with one repeated participant without publishing rows', function (): void {
    $this->game->update(['away_team_id' => $this->home->id]);
    $initializer = Mockery::mock(CbbSeasonInitializer::class);
    $initializer->shouldNotReceive('initialize');
    $this->app->instance(CbbSeasonInitializer::class, $initializer);
    expect(fn () => app(GeneratePrediction::class)->execute($this->game->fresh()))->toThrow(EloAdmissionRefused::class, 'cbb_prediction_participants_invalid');
    expect($this->game->prediction()->exists())->toBeFalse()
        ->and(PredictionFeatureSnapshot::where('sport', 'cbb')->count())->toBe(0);
    Queue::assertNothingPushed();
});
