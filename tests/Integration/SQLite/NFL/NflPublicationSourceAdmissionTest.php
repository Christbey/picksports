<?php

use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\PredictionPublicationEffect;
use App\Services\NFL\Predictions\NflTabularReleaseTransitions;
use App\Services\Predictions\PredictionPublisher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\StandaloneEloTestCase;
use Tests\Support\NflManagedPublicationFixture;

uses(StandaloneEloTestCase::class, NflManagedPublicationFixture::class);

// Synthetic local protocol controls only: no real promotion evidence or fitted-model qualification.
beforeEach(function () {
    $this->prepareNflManagedPublicationFixture();
});

afterEach(function () {
    $this->travelBack();
    $this->tearDownCanonicalTrainingLineageFixture();
});

it('publishes an activated candidate from its exact frozen source and transition receipt', function () {
    $draft = ($this->generateDraft)();
    $published = app(PredictionPublisher::class)->publish($draft);
    expect($published->publication_state)->toBe('published')
        ->and($published->calculationRun->calculation_release_id)->toBe($this->release->id)
        ->and($published->markets->firstWhere('market_type', 'spread')->projected_line)->toEqual(-3.0)
        ->and($this->inferenceCalls)->toBe(1);
});

it('publishes qualified recovery after candidate files and activation enablement are unavailable', function () {
    config(['nfl_ml.canonical_activation.enabled' => false, 'nfl_ml.canonical_activation.qualified_code_revision' => null]);
    rename($this->root.'/owned.zip', $this->root.'/unavailable.zip');
    try {
        $transitions = app(NflTabularReleaseTransitions::class);
        $plan = $transitions->inspectRecovery();
        $transitions->recover($plan['plan_sha256'], 'synthetic-operator', 'Synthetic local recovery test', 'synthetic-local-recovery');
        $draft = ($this->generateDraft)($this->recoveryRelease->fresh());
        $published = app(PredictionPublisher::class)->publish($draft);
        expect($published->publication_state)->toBe('published')
            ->and($published->markets->firstWhere('market_type', 'spread')->projected_line)->toEqual(-1.0)
            ->and($this->inferenceCalls)->toBe(0);
    } finally {
        rename($this->root.'/unavailable.zip', $this->root.'/owned.zip');
    }
});

it('rolls back candidate publication and preserves the visible revision when a late callback changes protected sources', function (string $mutation) {
    $published = app(PredictionPublisher::class)->publish(($this->generateDraft)());
    $this->travel(1)->seconds();
    $draft = ($this->generateDraft)();
    expect($draft->id)->not->toBe($published->id);
    $effects = PredictionPublicationEffect::query()->count();
    $changed = false;
    $dispatcher = DB::connection()->getEventDispatcher();
    DB::connection()->setEventDispatcher(clone $dispatcher);
    DB::connection()->getEventDispatcher()->listen(TransactionCommitting::class, function () use ($mutation, $draft, &$changed): void {
        if ($changed) {
            return;
        }
        $changed = true;
        switch ($mutation) {
            case 'artifact':
                DB::table('model_artifacts')->where('id', $this->artifact->id)->update(['status' => 'challenger']);
                break;
            case 'schema':
                DB::table('feature_schemas')->update(['metadata' => '{}']);
                break;
            case 'dataset':
                DB::table('dataset_export_manifests')->where('public_id', data_get($this->release->configuration, 'forecast.tabular.dataset_manifest_public_id'))->update(['metadata' => '{}']);
                break;
            case 'game':
                DB::table('nfl_games')->where('id', $this->game->id)->update(['home_score' => 99]);
                break;
            case 'snapshot':
                DB::table('event_input_snapshots')->where('id', $draft->calculationRun->event_input_snapshot_id)->update(['inputs' => '{}']);
                break;
            case 'training':
                DB::table('model_runs')->where('id', $this->training->id)->update(['metadata' => '{}']);
                break;
            case 'run':
                DB::table('calculation_runs')->where('id', $draft->calculation_run_id)->update(['output_hash' => str_repeat('0', 64)]);
                break;
            case 'receipt':
                DB::table(NflTabularReleaseTransitions::RECEIPTS)->update(['reason' => 'changed after admission']);
                break;
            case 'market':
                DB::table('prediction_markets')->where('prediction_id', $draft->id)->where('market_type', 'spread')->update(['projected_line' => -4]);
                break;
            case 'extra_market':
                $row = (array) DB::table('prediction_markets')->where('prediction_id', $draft->id)->first();
                unset($row['id']);
                DB::table('prediction_markets')->insert([...$row, 'public_id' => (string) Str::ulid(), 'selection' => 'source-control']);
                break;
            case 'component':
                DB::table('calculation_release_components')->where('calculation_release_id', $this->release->id)->where('market_type', 'spread')->delete();
                break;
            case 'extra_game':
                $row = (array) DB::table('nfl_games')->where('id', $this->game->id)->first();
                unset($row['id']);
                DB::table('nfl_games')->insert([...$row, 'espn_event_id' => 'synthetic-duplicate']);
                break;
        }
    });
    try {
        expect(fn () => app(PredictionPublisher::class)->publish($draft))->toThrow(RuntimeException::class);
    } finally {
        DB::connection()->setEventDispatcher($dispatcher);
    }
    expect($changed)->toBeTrue()->and($draft->fresh()->publication_state)->toBe('draft')
        ->and($published->fresh()->publication_state)->toBe('published')
        ->and(PredictionPublicationEffect::query()->count())->toBe($effects);
})->with(['artifact', 'schema', 'dataset', 'game', 'snapshot', 'training', 'run', 'receipt', 'market', 'extra_market', 'component', 'extra_game']);

it('retains idempotent published candidate history after recovery without loading unavailable candidate files', function () {
    $published = app(PredictionPublisher::class)->publish(($this->generateDraft)());
    $transitions = app(NflTabularReleaseTransitions::class);
    $plan = $transitions->inspectRecovery();
    $transitions->recover($plan['plan_sha256'], 'synthetic-operator', 'Synthetic history recovery test', 'synthetic-local-recovery');
    config(['nfl_ml.canonical_activation.enabled' => false, 'nfl_ml.canonical_activation.qualified_code_revision' => null]);
    rename($this->root.'/owned.zip', $this->root.'/unavailable.zip');
    try {
        expect(app(PredictionPublisher::class)->publish($published)->id)->toBe($published->id)
            ->and($published->fresh()->publication_state)->toBe('published')->and($this->inferenceCalls)->toBe(1);
    } finally {
        rename($this->root.'/unavailable.zip', $this->root.'/owned.zip');
    }
});

it('refuses an early physical commit before managed candidate publication has completed', function () {
    $draft = ($this->generateDraft)();
    $connection = DB::connection();
    $dispatcher = $connection->getEventDispatcher();
    $connection->setEventDispatcher(clone $dispatcher);
    $attempted = false;
    $connection->getEventDispatcher()->listen(QueryExecuted::class, function ($event) use ($connection, &$attempted): void {
        if (! $attempted && $event->connection === $connection && $connection->transactionLevel() === 1
            && str_contains($event->sql, 'nfl_pregame_release_authority')) {
            $attempted = true;
            $connection->commit();
        }
    });
    try {
        expect(fn () => app(PredictionPublisher::class)->publish($draft))->toThrow(PredictionLifecycleException::class, 'before its owning operation completes');
    } finally {
        $connection->setEventDispatcher($dispatcher);
    }
    expect($attempted)->toBeTrue()->and($draft->fresh()->publication_state)->toBe('draft')
        ->and(PredictionPublicationEffect::query()->count())->toBe(0);
});

it('refuses new managed publication from an inherited transaction before materializing source files', function () {
    $draft = ($this->generateDraft)();
    DB::transaction(function () use ($draft): void {
        expect(fn () => app(PredictionPublisher::class)->publish($draft))->toThrow(RuntimeException::class, 'standalone source preparation');
    });
    expect($draft->fresh()->publication_state)->toBe('draft')->and(PredictionPublicationEffect::query()->count())->toBe(0);
});
