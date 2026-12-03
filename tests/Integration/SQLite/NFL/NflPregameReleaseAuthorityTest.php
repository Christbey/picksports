<?php

use App\Application\Predictions\Data\CalculationReleaseData;
use App\Application\Predictions\Data\EventInputSnapshotData;
use App\Contracts\Predictions\EventInputSnapshotBuilder;
use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CalculationRelease;
use App\Models\CanonicalPrediction;
use App\Models\PredictionPublicationEffect;
use App\Models\SportEvent;
use App\Services\NFL\Predictions\NflCalculationReleaseDefinition;
use App\Services\NFL\Predictions\NflCalculationReleaseRegistrar;
use App\Services\NFL\Predictions\NflCalculator;
use App\Services\NFL\Predictions\NflPregameReleaseAuthority;
use App\Services\NFL\Predictions\NflRecommendationInputBuilder;
use App\Services\NFL\Predictions\NflTabularCanonicalForecast;
use App\Services\Predictions\CalculationReleaseManager;
use App\Services\Predictions\CalculationReleaseSelector;
use App\Services\Predictions\PredictionLifecycleOrchestrator;
use App\Services\Predictions\PredictionPublisher;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-03T04:00:00Z'));
    DB::table(NflPregameReleaseAuthority::TABLE)->insertOrIgnore(['id' => 1, 'managed' => false, 'generation' => 0]);
    $this->event = SportEvent::factory()->create(['sport' => 'nfl', 'season' => 2026, 'season_type' => '2',
        'starts_at' => now()->addHours(8), 'status' => 'STATUS_SCHEDULED']);
    $this->baseline = app(NflCalculationReleaseRegistrar::class)->register('1.3.2', effectiveAt: now()->subMinute()->toImmutable());
    $this->other = app(NflCalculationReleaseRegistrar::class)->register('1.3.1', effectiveAt: now()->subMinute()->toImmutable());
    $this->sequence = 0;
    $this->draft = function (CalculationRelease $release): CanonicalPrediction {
        $selector = Mockery::mock(CalculationReleaseSelector::class);
        $selector->shouldReceive('select')->once()->andReturn($release);
        app()->instance(CalculationReleaseSelector::class, $selector);
        $data = new EventInputSnapshotData(NflCalculationReleaseDefinition::INPUT_SCHEMA_VERSION, [
            'fence_fixture_sequence' => ++$this->sequence, 'recommendation_context' => [
                'version' => NflRecommendationInputBuilder::VERSION, 'model_version' => 'synthetic-fence-control',
                'outputs' => ['predicted_spread' => 2.0, 'predicted_total' => 44.0, 'win_probability' => 0.6],
            ],
        ], now()->toImmutable(), $this->event->starts_at, now()->toImmutable(), pregameSafetyStatus: 'verified');
        $builder = new class($data) implements EventInputSnapshotBuilder
        {
            public function __construct(private EventInputSnapshotData $data) {}

            public function build(SportEvent $event, CalculationReleaseData $release): EventInputSnapshotData
            {
                return $this->data;
            }
        };

        return app(PredictionLifecycleOrchestrator::class)->generate($this->event, $builder, app(NflCalculator::class));
    };
    // Trusted test fixture only: simulates a completed transition for fencing tests, never actual activation approval.
    $this->managed = function (CalculationRelease $release, int $generation = 1): void {
        DB::table(NflPregameReleaseAuthority::TABLE)->where('id', 1)->update(['managed' => true,
            'generation' => $generation, 'calculation_release_id' => $release->id,
            'changed_at_utc' => now('UTC')->format('Y-m-d H:i:s.u'), 'actor' => 'synthetic-test', 'reason' => 'Synthetic fence protocol control']);
    };
});

afterEach(function () {
    $this->travelBack();
});

it('preserves baseline publication in inactive legacy mode without enabling managed authority', function () {
    $draft = ($this->draft)($this->baseline);
    $published = app(PredictionPublisher::class)->publish($draft);
    expect($published->publication_state)->toBe('published')
        ->and((int) DB::table(NflPregameReleaseAuthority::TABLE)->value('managed'))->toBe(0)
        ->and((int) DB::table(NflPregameReleaseAuthority::TABLE)->value('generation'))->toBe(0);
});

it('publishes only the selected managed release and fences a stale queued release', function () {
    $stale = ($this->draft)($this->baseline);
    $current = ($this->draft)($this->other);
    ($this->managed)($this->other);
    expect(fn () => app(PredictionPublisher::class)->publish($stale))
        ->toThrow(PredictionLifecycleException::class, 'current managed release');
    expect($stale->fresh()->publication_state)->toBe('draft');
    expect(app(PredictionPublisher::class)->publish($current)->publication_state)->toBe('published');
    expect(PredictionPublicationEffect::query()->where('canonical_prediction_id', $stale->id)->count())->toBe(0);
});

it('retains the managed fence after a recovery generation and refuses the previously selected queued release', function () {
    $old = ($this->draft)($this->other);
    $recovery = ($this->draft)($this->baseline);
    ($this->managed)($this->other);
    ($this->managed)($this->baseline, 2);
    expect(fn () => app(PredictionPublisher::class)->publish($old))->toThrow(PredictionLifecycleException::class, 'current managed release');
    expect(app(PredictionPublisher::class)->publish($recovery)->publication_state)->toBe('published')
        ->and((int) DB::table(NflPregameReleaseAuthority::TABLE)->value('generation'))->toBe(2);
});

it('refuses managed-definition publication in legacy mode even if a trusted fixture changes a release marker', function (string $kind) {
    $draft = ($this->draft)($this->baseline);
    DB::table('calculation_releases')->where('id', $this->baseline->id)->update($kind === 'tabular'
        ? ['calculator_name' => NflTabularCanonicalForecast::CALCULATOR] : ['semantic_version' => '1.5.0']);
    expect(fn () => app(PredictionPublisher::class)->publish($draft))->toThrow(PredictionLifecycleException::class, 'explicit managed release authority');
    expect($draft->fresh()->publication_state)->toBe('draft');
})->with(['tabular', 'recovery']);

it('uses stored sport and phase rather than caller labels to admit publication', function () {
    $draft = ($this->draft)($this->baseline);
    ($this->managed)($this->other);
    $draft->sport = 'nba';
    $draft->phase = 'live';
    expect(fn () => app(PredictionPublisher::class)->publish($draft))->toThrow(PredictionLifecycleException::class, 'current managed release');
    expect($draft->fresh()->publication_state)->toBe('draft');
});

it('requires the activation or recovery coordinator for ordinary managed NFL lifecycle changes', function (string $action) {
    $draft = app(NflCalculationReleaseRegistrar::class)->register('1.3.0', approve: false);
    ($this->managed)($this->baseline);
    $target = $action === 'approve' ? $draft : $this->baseline;
    $target->sport = 'nba'; // Caller labels cannot bypass the stored NFL scope.
    expect(fn () => match ($action) {
        'approve' => app(CalculationReleaseManager::class)->approve($target, 'synthetic-test', 'Synthetic approval refusal'),
        'retire' => app(CalculationReleaseManager::class)->retire($target),
        'invalidate' => app(CalculationReleaseManager::class)->invalidate($target, 'Synthetic invalidation refusal'),
    })->toThrow(PredictionLifecycleException::class, 'serialized activation or recovery coordinator');
    expect($draft->fresh()->status)->toBe('draft')->and($this->baseline->fresh()->status)->toBe('approved');
})->with(['approve', 'retire', 'invalidate']);

it('refuses missing authority rather than recreating or silently disabling the managed fence', function () {
    $draft = ($this->draft)($this->baseline);
    DB::table(NflPregameReleaseAuthority::TABLE)->delete();
    expect(fn () => app(PredictionPublisher::class)->publish($draft))->toThrow(PredictionLifecycleException::class, 'automatic recreation is forbidden');
    expect(DB::table(NflPregameReleaseAuthority::TABLE)->count())->toBe(0)->and($draft->fresh()->publication_state)->toBe('draft');
});

it('rolls back publication and effects when authority or kickoff changes in a committing callback', function (string $mutation) {
    $draft = ($this->draft)($this->baseline);
    ($this->managed)($this->baseline);
    $connection = DB::connection();
    $dispatcher = $connection->getEventDispatcher();
    $connection->setEventDispatcher(clone $dispatcher);
    $connection->getEventDispatcher()->listen(TransactionCommitting::class, function ($event) use ($connection, $mutation) {
        if ($event->connection === $connection && $connection->transactionLevel() === 1) {
            if ($mutation === 'authority') {
                DB::table(NflPregameReleaseAuthority::TABLE)->where('id', 1)->update(['generation' => 2]);
            } else {
                $this->travelTo($this->event->starts_at);
            }
        }
    });
    try {
        expect(fn () => app(PredictionPublisher::class)->publish($draft))->toThrow(PredictionLifecycleException::class);
    } finally {
        $connection->setEventDispatcher($dispatcher);
    }
    expect($draft->fresh()->publication_state)->toBe('draft')->and(PredictionPublicationEffect::query()->count())->toBe(0)
        ->and((int) DB::table(NflPregameReleaseAuthority::TABLE)->value('generation'))->toBe(1);
})->with(['authority', 'cutoff']);

it('refuses an early physical commit triggered by the first authority read', function () {
    $draft = ($this->draft)($this->baseline);
    $connection = DB::connection();
    $dispatcher = $connection->getEventDispatcher();
    $connection->setEventDispatcher(clone $dispatcher);
    $attempted = false;
    $connection->getEventDispatcher()->listen(QueryExecuted::class, function ($event) use (&$attempted) {
        if (! $attempted && str_contains($event->sql, NflPregameReleaseAuthority::TABLE)) {
            $attempted = true;
            DB::commit();
        }
    });
    try {
        expect(fn () => app(PredictionPublisher::class)->publish($draft))->toThrow(PredictionLifecycleException::class, 'owning operation completes');
    } finally {
        $connection->setEventDispatcher($dispatcher);
    }
    expect($attempted)->toBeTrue()->and($draft->fresh()->publication_state)->toBe('draft')
        ->and(PredictionPublicationEffect::query()->count())->toBe(0)->and($connection->transactionLevel())->toBe(0);
});

it('rechecks authority at the physical outer commit after a nested publication returns', function () {
    $draft = ($this->draft)($this->baseline);
    ($this->managed)($this->baseline);
    DB::beginTransaction();
    try {
        app(PredictionPublisher::class)->publish($draft);
        DB::table(NflPregameReleaseAuthority::TABLE)->where('id', 1)->update(['generation' => 2]);
        expect(fn () => DB::commit())->toThrow(PredictionLifecycleException::class, 'physical commit');
    } finally {
        if (DB::connection()->transactionLevel() > 0) {
            DB::rollBack();
        }
    }
    expect($draft->fresh()->publication_state)->toBe('draft')->and(PredictionPublicationEffect::query()->count())->toBe(0);
});

it('preserves idempotent receipt wake-up for an existing publication after its release retires and authority changes', function () {
    $draft = ($this->draft)($this->baseline);
    $published = app(PredictionPublisher::class)->publish($draft);
    $effects = PredictionPublicationEffect::query()->count();
    app(CalculationReleaseManager::class)->retire($this->baseline);
    ($this->managed)($this->other);
    $this->travel(9)->hours();
    expect(app(PredictionPublisher::class)->publish($published)->id)->toBe($published->id)
        ->and($published->fresh()->publication_state)->toBe('published')->and(PredictionPublicationEffect::query()->count())->toBe($effects);
});

it('refuses future or uncertain UTC windows for a managed release', function (string $boundary) {
    $draft = ($this->draft)($this->baseline);
    ($this->managed)($this->baseline);
    DB::table('calculation_releases')->where('id', $this->baseline->id)->update($boundary === 'future_effective'
        ? ['effective_at_utc' => now('UTC')->addHour()->format('Y-m-d H:i:s.u')]
        : ['retired_at' => now()->subHour()->format('Y-m-d H:i:s'), 'retired_at_utc' => null]);
    expect(fn () => app(PredictionPublisher::class)->publish($draft))
        ->toThrow(PredictionLifecycleException::class, 'open UTC approval window');
    expect($draft->fresh()->publication_state)->toBe('draft')->and(PredictionPublicationEffect::query()->count())->toBe(0);
})->with(['future_effective', 'unknown_retirement']);

it('rolls back an ordinary legacy transition if a committing callback rewrites its admitted release row', function () {
    $before = $this->baseline->getRawOriginal();
    $connection = DB::connection();
    $dispatcher = $connection->getEventDispatcher();
    $connection->setEventDispatcher(clone $dispatcher);
    $connection->getEventDispatcher()->listen(TransactionCommitting::class, function ($event) use ($connection) {
        if ($event->connection === $connection && $connection->transactionLevel() === 1) {
            DB::table('calculation_releases')->where('id', $this->baseline->id)->update(['approved_by' => 'synthetic-late-rewrite']);
        }
    });
    try {
        expect(fn () => app(CalculationReleaseManager::class)->retire($this->baseline))->toThrow(RuntimeException::class);
    } finally {
        $connection->setEventDispatcher($dispatcher);
    }
    expect($this->baseline->fresh()->getRawOriginal())->toBe($before);
});
