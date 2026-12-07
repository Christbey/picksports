<?php

use App\Application\Predictions\Data\CalculationReleaseData;
use App\Application\Predictions\Data\EventInputSnapshotData;
use App\Application\Predictions\Data\PredictionMarketOutput;
use App\Application\Predictions\Data\PredictionOutput;
use App\Contracts\Predictions\EventInputSnapshotBuilder;
use App\Contracts\Predictions\SportCalculator;
use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CalculationRelease;
use App\Models\CalculationRun;
use App\Models\CanonicalPrediction;
use App\Models\EventInputSnapshot;
use App\Models\SportEvent;
use App\Services\Predictions\PredictionLifecycleOrchestrator;
use Carbon\CarbonImmutable;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

it('refuses persisted input drift before run claim calculator or publication', function (string $hazard) {
    $this->travelTo('2026-12-06T18:20:16-06:00');
    $event = SportEvent::factory()->create(['sport' => 'nfl', 'starts_at' => now()->addDay()]);
    CalculationRelease::factory()->approved()->create(['sport' => 'nfl']);
    $builder = new class($hazard) implements EventInputSnapshotBuilder
    {
        public function __construct(private string $hazard) {}

        public function build(SportEvent $event, CalculationReleaseData $release): EventInputSnapshotData
        {
            return new EventInputSnapshotData($release->inputSchemaVersion,
                ['nested' => $this->hazard === 'object' ? (object) ['z' => 1, 'a' => 2] : ['a' => 2]],
                now()->toImmutable(), CarbonImmutable::instance($event->starts_at),
                now()->toImmutable()->subMinute()->setMicrosecond($this->hazard === 'precision' ? 123456 : 0), [], 'verified');
        }
    };
    $calculator = Mockery::mock(SportCalculator::class);
    $calculator->shouldNotReceive('calculate');
    expect(fn () => app(PredictionLifecycleOrchestrator::class)->generateAndPublish($event, $builder, $calculator))
        ->toThrow(PredictionLifecycleException::class, 'integrity refused before calculation');
    expect(CalculationRun::count())->toBe(0)->and(CanonicalPrediction::count())->toBe(0)
        ->and(EventInputSnapshot::count())->toBe(1);
    $row = EventInputSnapshot::sole();
    $original = $row->getAttributes();
    expect(fn () => app(PredictionLifecycleOrchestrator::class)->generateAndPublish($event, $builder, $calculator))
        ->toThrow(PredictionLifecycleException::class);
    expect($row->fresh()->getAttributes())->toBe($original)->and(EventInputSnapshot::count())->toBe(1);
})->with(['object', 'precision']);

it('preserves generic NFL generation outside the pregame integrity contract', function (string $phase) {
    $this->travelTo('2026-12-06T18:20:16-06:00');
    $event = SportEvent::factory()->create(['sport' => 'nfl', 'starts_at' => now()->subHour()]);
    CalculationRelease::factory()->approved()->create(['sport' => 'nfl', 'phase' => $phase]);
    $builder = new class implements EventInputSnapshotBuilder
    {
        public function build(SportEvent $event, CalculationReleaseData $release): EventInputSnapshotData
        {
            return new EventInputSnapshotData($release->inputSchemaVersion, ['synthetic_score' => 7], now()->toImmutable());
        }
    };
    $calculator = Mockery::mock(SportCalculator::class);
    $calculator->shouldReceive('calculate')->once()->andReturn(new PredictionOutput([
        new PredictionMarketOutput('moneyline', 'home', probability: 0.6),
        new PredictionMarketOutput('moneyline', 'away', probability: 0.4),
    ]));
    $prediction = app(PredictionLifecycleOrchestrator::class)->generate($event, $builder, $calculator, phase: $phase);
    expect($prediction->phase)->toBe($phase)->and($prediction->publication_state)->toBe('draft')
        ->and(CalculationRun::sole()->status)->toBe('succeeded')->and(EventInputSnapshot::sole()->phase)->toBe($phase);
})->with(['live']);
