<?php

use App\Actions\CBB\GeneratePrediction;
use App\Jobs\Predictions\GeneratePredictionNarrative;
use App\Models\CBB\Game;
use App\Models\CBB\Prediction;
use App\Models\CBB\Team;
use App\Models\ModelRun;
use App\Models\PredictionFeatureSnapshot;
use App\Models\SportEvent;
use App\Services\CBB\CbbSeasonInitializer;
use App\Services\CBB\CbbSeasonInputs;
use App\Services\Predictions\ModelRunRecorder;
use App\Services\Predictions\PredictionFeatureSnapshotArchive;
use App\Services\Predictions\PredictionFeatureSnapshotRecorder;
use App\Services\Predictions\SnapshotMetadataStorage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

function preparedPersistenceRows(): array
{
    $tables = ['cbb_games', 'cbb_teams', 'sport_events', 'cbb_predictions', 'prediction_feature_snapshots',
        'model_runs', 'snapshot_metadata_payloads', 'shadow_model_outputs'];
    $rows = [];
    foreach ($tables as $table) {
        $key = $table === 'snapshot_metadata_payloads' ? 'sha256' : 'id';
        $current = DB::table($table)->orderBy($key)->limit(101)->get()->map(fn ($row): array => (array) $row)->all();
        expect(count($current))->toBeLessThanOrEqual(100);
        $rows[$table] = $current;
    }

    return $rows;
}

function preparedPersistenceTrace(array $row): void
{
    $path = getenv('REVIEW_PREPARED_PERSISTENCE_TRACE');
    if ($path === false || $path === '') {
        return;
    }
    $encoded = json_encode($row, JSON_THROW_ON_ERROR)."\n";
    if (is_link($path) || strlen($encoded) + (is_file($path) ? filesize($path) : 0) > 4194304) {
        throw new RuntimeException('Owned prepared persistence trace exceeds its bound.');
    }
    if (file_put_contents($path, $encoded, FILE_APPEND | LOCK_EX) !== strlen($encoded)) {
        throw new RuntimeException('Owned prepared persistence trace could not be saved.');
    }
}

beforeEach(function (): void {
    $this->travelTo('2026-11-02 12:00:00');
    Http::preventStrayRequests();
    Queue::fake();
    $this->mock(CbbSeasonInitializer::class)->shouldReceive('initialize')->andReturn(0);
    $this->mock(CbbSeasonInputs::class)->shouldReceive('forTeam')->andReturn([
        'metric' => null, 'evidence' => ['source' => 'baseline', 'provisional' => true],
    ]);
    $home = Team::factory()->create(['elo_rating' => 1700]);
    $away = Team::factory()->create(['elo_rating' => 1400]);
    $event = SportEvent::factory()->create(['sport' => 'cbb', 'season' => 2027, 'season_type' => '2',
        'status' => 'STATUS_SCHEDULED', 'starts_at' => '2026-11-03 01:00:00', 'neutral_site' => false]);
    $this->game = Game::factory()->create(['sport_event_id' => $event->id,
        'home_team_id' => $home->id, 'away_team_id' => $away->id, 'neutral_site' => false,
        'season' => 2027, 'season_type' => 2, 'game_date' => '2026-11-03',
        'game_time' => '01:00:00', 'status' => 'STATUS_SCHEDULED']);
    $this->generator = new class extends GeneratePrediction
    {
        public ?array $preparedValues = null;

        protected function makePredictionData(Model $game, bool $allowCompleted = false): ?array
        {
            return $this->preparedValues = parent::makePredictionData($game, $allowCompleted);
        }
    };
});

it('refuses a true-returning prediction callback rewrite and rolls back every publication row', function (string $state): void {
    if ($state === 'existing') {
        $this->generator->execute($this->game, false);
    }
    Queue::fake();
    $before = preparedPersistenceRows();
    $dispatcher = Prediction::getEventDispatcher();
    expect($dispatcher)->not->toBeNull();
    Prediction::setEventDispatcher(clone $dispatcher);
    $hits = 0;
    Prediction::saving(function (Prediction $prediction) use (&$hits): bool {
        $hits++;
        $prediction->predicted_spread = (float) $prediction->predicted_spread + 7.0;

        return true;
    });
    $failure = null;
    try {
        $this->generator->execute($this->game->fresh());
    } catch (Throwable $error) {
        $failure = $error;
    } finally {
        Prediction::setEventDispatcher($dispatcher);
    }
    $after = preparedPersistenceRows();
    preparedPersistenceTrace(['case' => 'prediction-'.$state, 'callback_hits' => $hits,
        'prepared_spread' => $this->generator->preparedValues['predicted_spread'] ?? null,
        'narrative_jobs' => Queue::pushed(GeneratePredictionNarrative::class)->count(),
        'exception' => $failure === null ? null : ['class' => $failure::class, 'message' => $failure->getMessage()],
        'before' => $before, 'after' => $after]);
    if ($failure !== null && (! $failure instanceof RuntimeException && ! $failure instanceof LogicException || $failure instanceof QueryException)) {
        throw $failure;
    }
    expect($hits)->toBeGreaterThan(0);
    expect($failure)->not->toBeNull('A callback rewrite must not acknowledge a different forecast.');
    expect($after)->toBe($before);
    Queue::assertNothingPushed();
})->with(['new', 'existing']);

it('refuses a true-returning snapshot creation rewrite and rolls back its prediction and run', function (): void {
    $before = preparedPersistenceRows();
    $dispatcher = PredictionFeatureSnapshot::getEventDispatcher();
    expect($dispatcher)->not->toBeNull();
    PredictionFeatureSnapshot::setEventDispatcher(clone $dispatcher);
    $hits = 0;
    PredictionFeatureSnapshot::creating(function (PredictionFeatureSnapshot $snapshot) use (&$hits): bool {
        $hits++;
        $outputs = $snapshot->outputs;
        $outputs['predicted_spread'] = (float) $outputs['predicted_spread'] + 7.0;
        $snapshot->outputs = $outputs;

        return true;
    });
    $failure = null;
    try {
        $this->generator->execute($this->game);
    } catch (Throwable $error) {
        $failure = $error;
    } finally {
        PredictionFeatureSnapshot::setEventDispatcher($dispatcher);
    }
    $after = preparedPersistenceRows();
    preparedPersistenceTrace(['case' => 'snapshot-create', 'callback_hits' => $hits,
        'prepared_spread' => $this->generator->preparedValues['predicted_spread'] ?? null,
        'narrative_jobs' => Queue::pushed(GeneratePredictionNarrative::class)->count(),
        'exception' => $failure === null ? null : ['class' => $failure::class, 'message' => $failure->getMessage()],
        'before' => $before, 'after' => $after]);
    if ($failure !== null && (! $failure instanceof RuntimeException && ! $failure instanceof LogicException || $failure instanceof QueryException)) {
        throw $failure;
    }
    expect($hits)->toBeGreaterThan(0);
    expect($failure)->not->toBeNull('A snapshot callback rewrite must not acknowledge different outputs.');
    expect($after)->toBe($before);
    Queue::assertNothingPushed();
});

it('persists the actual prepared forecast and snapshot outputs without callback faults', function (): void {
    $prediction = $this->generator->execute($this->game, false);
    $snapshot = PredictionFeatureSnapshot::where('sport', 'cbb')->where('prediction_id', $prediction->id)->firstOrFail();
    preparedPersistenceTrace(['case' => 'positive', 'prepared_spread' => $this->generator->preparedValues['predicted_spread'],
        'narrative_jobs' => Queue::pushed(GeneratePredictionNarrative::class)->count(),
        'after' => preparedPersistenceRows()]);
    expect((float) $prediction->fresh()->predicted_spread)->toBe((float) $this->generator->preparedValues['predicted_spread'])
        ->and((float) $snapshot->outputs['predicted_spread'])->toBe((float) $this->generator->preparedValues['predicted_spread']);
    Queue::assertNothingPushed();
});

function preparedPersistenceRefuses(object $test, string $case, Closure $install): void
{
    $before = preparedPersistenceRows();
    $hits = 0;
    $restore = $install($hits);
    $failure = null;
    try {
        $test->generator->execute($test->game);
    } catch (Throwable $error) {
        $failure = $error;
    } finally {
        $restore();
    }
    $after = preparedPersistenceRows();
    preparedPersistenceTrace(['case' => $case, 'callback_hits' => $hits,
        'exception' => $failure === null ? null : ['class' => $failure::class, 'message' => $failure->getMessage()],
        'before' => $before, 'after' => $after,
        'narrative_jobs' => Queue::pushed(GeneratePredictionNarrative::class)->count(),
        'transaction_depth' => DB::connection()->transactionLevel(), 'pdo_in_transaction' => DB::connection()->getPdo()->inTransaction()]);
    if ($failure !== null && ((! $failure instanceof RuntimeException && ! $failure instanceof LogicException) || $failure instanceof QueryException)) {
        throw $failure;
    }
    expect($hits)->toBeGreaterThan(0);
    expect($failure)->not->toBeNull();
    expect($after)->toBe($before)
        ->and(DB::connection()->transactionLevel())->toBe(0)
        ->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
    Queue::assertNothingPushed();
}

it('keeps an existing forecast and appends its intended snapshot without callback faults', function (): void {
    $first = $this->generator->execute($this->game, false);
    $before = preparedPersistenceRows();
    $second = $this->generator->execute($this->game->fresh(), false);
    $after = preparedPersistenceRows();
    expect($second->id)->toBe($first->id)
        ->and($after['cbb_predictions'])->toBe($before['cbb_predictions'])
        ->and(count($after['prediction_feature_snapshots']))->toBe(count($before['prediction_feature_snapshots']) + 1)
        ->and((float) $second->predicted_spread)->toBe((float) $this->generator->preparedValues['predicted_spread']);
    Queue::assertNothingPushed();
});

it('detects a later snapshot callback corrupting the already saved forecast', function (): void {
    preparedPersistenceRefuses($this, 'later-corrupts-forecast', function (int &$hits): Closure {
        $dispatcher = PredictionFeatureSnapshot::getEventDispatcher();
        PredictionFeatureSnapshot::setEventDispatcher(clone $dispatcher);
        PredictionFeatureSnapshot::created(function (PredictionFeatureSnapshot $snapshot) use (&$hits): void {
            $hits++;
            DB::table('cbb_predictions')->where('id', $snapshot->prediction_id)->update(['predicted_spread' => 18.2]);
        });

        return fn () => PredictionFeatureSnapshot::setEventDispatcher($dispatcher);
    });
});

it('refuses a callback rewrite of the frozen model run code context', function (): void {
    preparedPersistenceRefuses($this, 'model-run-context', function (int &$hits): Closure {
        $dispatcher = ModelRun::getEventDispatcher();
        ModelRun::setEventDispatcher(clone $dispatcher);
        ModelRun::creating(function (ModelRun $run) use (&$hits): bool {
            $hits++;
            $run->code_version = 'callback-rewritten-revision';

            return true;
        });

        return fn () => ModelRun::setEventDispatcher($dispatcher);
    });
});

it('refuses a later callback corrupting the local compressed metadata payload', function (): void {
    config(['snapshot-storage.share_metadata' => true, 'snapshot-storage.sports' => ['cbb'], 'snapshot-storage.minimum_json_bytes' => 1]);
    preparedPersistenceRefuses($this, 'later-corrupts-metadata', function (int &$hits): Closure {
        $dispatcher = PredictionFeatureSnapshot::getEventDispatcher();
        PredictionFeatureSnapshot::setEventDispatcher(clone $dispatcher);
        PredictionFeatureSnapshot::created(function (PredictionFeatureSnapshot $snapshot) use (&$hits): void {
            $reference = json_decode($snapshot->getAttributes()['model_metadata'], true, 64, JSON_THROW_ON_ERROR);
            expect(app(SnapshotMetadataStorage::class)->isReference($reference))->toBeTrue();
            $hits++;
            $hash = substr($reference, strlen(SnapshotMetadataStorage::REFERENCE_PREFIX));
            DB::table('snapshot_metadata_payloads')->where('sha256', $hash)->update(['payload' => base64_encode('corrupted gzip')]);
        });

        return fn () => PredictionFeatureSnapshot::setEventDispatcher($dispatcher);
    });
});

it('accepts the same forecast value expressed with insignificant decimal zeros', function (): void {
    $dispatcher = Prediction::getEventDispatcher();
    Prediction::setEventDispatcher(clone $dispatcher);
    $hits = 0;
    Prediction::saving(function (Prediction $prediction) use (&$hits): bool {
        $hits++;
        $prediction->predicted_spread = number_format((float) $prediction->predicted_spread, 3, '.', '');

        return true;
    });
    try {
        $prediction = $this->generator->execute($this->game, false);
    } finally {
        Prediction::setEventDispatcher($dispatcher);
    }
    expect($hits)->toBe(1)
        ->and((float) $prediction->fresh()->predicted_spread)->toBe((float) $this->generator->preparedValues['predicted_spread']);
});

it('accepts harmless JSON map order while retaining the original prepared feature hash', function (): void {
    $dispatcher = PredictionFeatureSnapshot::getEventDispatcher();
    PredictionFeatureSnapshot::setEventDispatcher(clone $dispatcher);
    $hash = null;
    PredictionFeatureSnapshot::creating(function (PredictionFeatureSnapshot $snapshot) use (&$hash): bool {
        $hash = $snapshot->feature_hash;
        $snapshot->outputs = array_reverse($snapshot->outputs, true);

        return true;
    });
    try {
        $prediction = $this->generator->execute($this->game, false);
    } finally {
        PredictionFeatureSnapshot::setEventDispatcher($dispatcher);
    }
    $snapshot = PredictionFeatureSnapshot::where('prediction_id', $prediction->id)->firstOrFail();
    expect($hash)->not->toBeNull()
        ->and($snapshot->feature_hash)->toBe($hash)
        ->and((float) $snapshot->outputs['predicted_spread'])->toBe((float) $this->generator->preparedValues['predicted_spread']);
});

it('does not conflate a JSON numeric output with a numeric looking string', function (): void {
    preparedPersistenceRefuses($this, 'json-output-type', function (int &$hits): Closure {
        $dispatcher = PredictionFeatureSnapshot::getEventDispatcher();
        PredictionFeatureSnapshot::setEventDispatcher(clone $dispatcher);
        PredictionFeatureSnapshot::creating(function (PredictionFeatureSnapshot $snapshot) use (&$hits): bool {
            $hits++;
            $outputs = $snapshot->outputs;
            $outputs['predicted_spread'] = (string) $outputs['predicted_spread'];
            $snapshot->outputs = $outputs;

            return true;
        });

        return fn () => PredictionFeatureSnapshot::setEventDispatcher($dispatcher);
    });
});

it('bounds the final SQL body read when a query callback grows outputs after the size probe', function (): void {
    $sawGuardedRead = false;
    preparedPersistenceRefuses($this, 'post-probe-growth', function (int &$hits) use (&$sawGuardedRead): Closure {
        $connection = DB::connection();
        $dispatcher = $connection->getEventDispatcher();
        $owned = clone $dispatcher;
        $connection->setEventDispatcher($owned);
        $owned->listen(QueryExecuted::class, function ($event) use (&$hits, &$sawGuardedRead): void {
            if (! str_contains($event->sql, 'prediction_feature_snapshots')) {
                return;
            }
            if (str_contains($event->sql, '__prediction_payload_oversized')) {
                $sawGuardedRead = str_contains(strtolower($event->sql), 'case when');
            }
            if ($hits === 0 && str_contains($event->sql, 'prediction_size_')) {
                $hits++;
                DB::table('prediction_feature_snapshots')->where('sport', 'cbb')->update([
                    'outputs' => json_encode(['oversized' => str_repeat('x', 8388609)], JSON_THROW_ON_ERROR),
                ]);
            }
        });

        return fn () => $connection->setEventDispatcher($dispatcher);
    });
    expect($sawGuardedRead)->toBeTrue();
});

it('unwinds a callback leaked savepoint without leaving an acknowledged partial cohort', function (): void {
    preparedPersistenceRefuses($this, 'leaked-savepoint', function (int &$hits): Closure {
        $dispatcher = PredictionFeatureSnapshot::getEventDispatcher();
        PredictionFeatureSnapshot::setEventDispatcher(clone $dispatcher);
        PredictionFeatureSnapshot::creating(function () use (&$hits): bool {
            $hits++;
            DB::connection()->beginTransaction();

            return true;
        });

        return fn () => PredictionFeatureSnapshot::setEventDispatcher($dispatcher);
    });
});

it('refuses archived descriptors before opening new snapshot SQL or archive IO', function (): void {
    $prediction = Prediction::factory()->create(['game_id' => $this->game->id]);
    $archive = Mockery::mock(PredictionFeatureSnapshotArchive::class);
    $archive->shouldNotReceive('read');
    $this->app->instance(PredictionFeatureSnapshotArchive::class, $archive);
    $before = preparedPersistenceRows();
    expect(fn () => app(PredictionFeatureSnapshotRecorder::class)->record(
        $prediction, $this->game, 'cbb', ['predicted_spread' => 4.5],
        ['features' => ['_picksports_feature_archive' => ['synthetic' => true]]],
    ))->toThrow(InvalidArgumentException::class, 'inline prepared inputs');
    expect(preparedPersistenceRows())->toBe($before);
});

function preparedPersistenceCachedRun(): ModelRun
{
    $versions = new ReflectionClass(GeneratePrediction::class);

    return app(ModelRunRecorder::class)->forPrediction('cbb', $versions->getConstant('MODEL_VERSION'),
        $versions->getConstant('FEATURE_VERSION'), $versions->getConstant('BLEND_VERSION'));
}

it('reuses a legitimate cached run without imposing new descriptive metadata or changing its prior values', function (): void {
    $run = preparedPersistenceCachedRun();
    $before = (array) DB::table('model_runs')->where('id', $run->id)->first();
    $prediction = $this->generator->execute($this->game, false);
    $snapshot = PredictionFeatureSnapshot::query()->sole();
    expect($snapshot->model_run_id)->toBe($run->id)
        ->and(ModelRun::query()->count())->toBe(1)
        ->and((array) DB::table('model_runs')->where('id', $run->id)->first())->toBe($before)
        ->and($run->metadata)->toBe([])
        ->and((float) $prediction->predicted_spread)->toBe((float) $this->generator->preparedValues['predicted_spread']);
    Queue::assertNothingPushed();
});

it('rolls back a later snapshot callback corrupting a legitimately reused cached run', function (): void {
    $run = preparedPersistenceCachedRun();
    preparedPersistenceRefuses($this, 'cached-run-later-corruption', function (int &$hits) use ($run): Closure {
        $dispatcher = PredictionFeatureSnapshot::getEventDispatcher();
        PredictionFeatureSnapshot::setEventDispatcher(clone $dispatcher);
        PredictionFeatureSnapshot::created(function () use (&$hits, $run): void {
            $hits++;
            DB::table('model_runs')->where('id', $run->id)->update(['metadata' => json_encode(['changed' => true], JSON_THROW_ON_ERROR)]);
        });

        return fn () => PredictionFeatureSnapshot::setEventDispatcher($dispatcher);
    });
});
