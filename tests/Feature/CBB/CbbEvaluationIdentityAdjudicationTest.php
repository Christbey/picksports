<?php

use App\Actions\CBB\EvaluateCanonicalPrediction;
use App\Models\CalculationRun;
use App\Models\CanonicalPrediction;
use App\Models\CBB\Game;
use App\Models\CBB\Team;
use App\Models\EventInputSnapshot;
use App\Models\PredictionEvaluation;
use App\Models\PredictionMarket;
use App\Models\ProviderImportManifest;
use App\Models\ProviderSourceFile;
use App\Models\SportEvent;
use App\Models\SportEventResult;
use App\Services\CBB\Predictions\CbbEvaluationIdentityAdjudication;
use App\Services\CBB\Predictions\CbbForecastResultIdentity;
use App\Services\Predictions\CanonicalPredictionEvaluator;
use App\Services\Predictions\CanonicalTeamGameEvaluator;
use App\Services\Predictions\SportEventResultRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

function cbbIdentityDecisionFixture(string $action = 'equivalent', bool $markets = false): array
{
    Storage::fake('provider-object-storage');
    $gameId = $action === 'equivalent' ? 7620 : 7146;
    $home = Team::factory()->create(['espn_id' => '2426']);
    $frozen = Team::factory()->create(['espn_id' => '131640', 'school' => 'Penn State Berks']);
    $actual = Team::factory()->create(['espn_id' => '124686', 'school' => 'Penn State Berks']);
    $event = SportEvent::factory()->create(['sport' => 'cbb', 'season' => 2027, 'starts_at' => now()->subDay(), 'status' => 'STATUS_FINAL']);
    $game = Game::factory()->create(['id' => $gameId, 'sport_event_id' => $event->id, 'espn_event_id' => '401921223', 'season' => 2027, 'home_team_id' => $home->id, 'away_team_id' => $actual->id, 'status' => 'STATUS_FINAL', 'game_clock' => '0:00', 'home_score' => 97, 'away_score' => 46]);
    $snapshot = EventInputSnapshot::factory()->create(['sport_event_id' => $event->id, 'sport' => 'cbb', 'schema_version' => 'cbb-pregame-v2', 'captured_at' => $event->starts_at->subHour(), 'cutoff_at' => $event->starts_at, 'latest_source_available_at' => $event->starts_at->subHours(2), 'inputs' => ['home' => ['team_id' => $home->id, 'name' => 'Navy'], 'away' => ['team_id' => $frozen->id, 'name' => 'Penn State Berks']]]);
    $run = CalculationRun::factory()->create(['sport_event_id' => $event->id, 'event_input_snapshot_id' => $snapshot->id, 'status' => 'succeeded', 'diagnostics' => ['fixture' => ['nested' => true]]]);
    $prediction = CanonicalPrediction::factory()->create(['sport_event_id' => $event->id, 'sport' => 'cbb', 'phase' => 'pregame', 'revision' => 1, 'calculation_run_id' => $run->id, 'publication_state' => $markets ? 'draft' : 'published', 'published_at' => now()->subDays(2), 'generated_at' => $event->starts_at->subHour(), 'output_metadata' => ['market_conventions' => ['spread' => 'sportsbook_home_line']]]);
    if ($markets) {
        foreach ([['moneyline', 'home', 0.6, null], ['spread', 'home', null, -8], ['total', 'combined', null, 140]] as [$market, $selection, $probability, $line]) {
            PredictionMarket::factory()->create(['prediction_id' => $prediction->id, 'market_type' => $market, 'selection' => $selection, 'probability' => $probability, 'projected_line' => $line]);
        }
        $prediction->update(['publication_state' => 'published', 'published_at' => now()->subDays(2)]);
    }
    $result = app(SportEventResultRecorder::class)->record($event, 97, 46, source: 'espn', sourceReference: '401921223', observedAt: now()->toImmutable(), metadata: ['home_team_id' => $home->id, 'away_team_id' => $actual->id]);
    $body = json_encode(['header' => ['id' => '401921223', 'season' => ['year' => 2027], 'competitions' => [['id' => '401921223', 'status' => ['type' => ['completed' => true, 'name' => 'STATUS_FINAL']], 'competitors' => [['homeAway' => 'home', 'score' => '97', 'team' => ['id' => '2426']], ['homeAway' => 'away', 'score' => '46', 'team' => ['id' => '124686']]]]]]], JSON_THROW_ON_ERROR);
    $path = 'synthetic/retained-event.json';
    Storage::disk('provider-object-storage')->put($path, $body);
    $raw = DB::table('event_input_snapshots')->where('id', $snapshot->id)->first();
    $policy = ['game_id' => $gameId, 'event_id' => $event->id, 'provider_event_id' => '401921223', 'action' => $action,
        'review_ref' => 'synthetic-reviewed-identity-v1', 'latest_prediction_id' => $prediction->id,
        'frozen_home_team_id' => $home->id, 'frozen_away_team_id' => $frozen->id, 'actual_home_team_id' => $home->id, 'actual_away_team_id' => $actual->id,
        'inference' => 'reviewed_same_intended_school_not_historical_feature_equivalence',
        'team_bindings' => [$home->id => '2426', $frozen->id => '131640', $actual->id => '124686'],
        'predictions' => [['id' => $prediction->id, 'revision' => 1, 'run_id' => $run->id, 'snapshot_id' => $snapshot->id,
            'content_hash' => $snapshot->content_hash, 'schema_version' => $snapshot->schema_version, 'stored_inputs_sha256' => hash('sha256', $raw->inputs)]],
        'result' => ['id' => $result->id, 'revision' => 1, 'result_hash' => $result->result_hash, 'home_score' => 97, 'away_score' => 46],
        'evidence' => ['source' => 'synthetic_verified_metadata_only'],
        'retained_event' => ['path' => $path, 'sha256' => hash('sha256', $body), 'bytes' => strlen($body)]];
    config(['cbb_evaluation_identity.version' => 'cbb-evaluation-identity-v1', 'cbb_evaluation_identity.cases' => [$gameId => $policy]]);

    return compact('game', 'home', 'frozen', 'actual', 'event', 'snapshot', 'run', 'prediction', 'result', 'policy');
}

it('inspects without writes then admits only reviewed intended identity without rewriting frozen inputs', function () {
    $f = cbbIdentityDecisionFixture();
    $service = app(CbbEvaluationIdentityAdjudication::class);
    $before = [DB::table('predictions')->get()->toArray(), DB::table('event_input_snapshots')->get()->toArray(), Storage::disk('provider-object-storage')->allFiles()];
    $plan = $service->inspect(7620);
    expect($plan['admission'])->toBe('not_registered')->and($plan['max_write_footprint']['source_rows'])->toBe(2)
        ->and(ProviderSourceFile::count())->toBe(0)->and(ProviderImportManifest::count())->toBe(0)
        ->and([DB::table('predictions')->get()->toArray(), DB::table('event_input_snapshots')->get()->toArray(), Storage::disk('provider-object-storage')->allFiles()])->toEqual($before);
    expect(fn () => app(CbbForecastResultIdentity::class)->scores($f['prediction']->fresh(), $f['result']))->toThrow(RuntimeException::class);
    $applied = $service->apply(7620, $plan['fingerprint']);
    $identity = app(CbbForecastResultIdentity::class)->scores($f['prediction']->fresh(), $f['result']);
    expect($applied['status'])->toBe('applied')->and($identity['away_team_id'])->toBe($f['frozen']->id)
        ->and($identity['actual_away_team_id'])->toBe($f['actual']->id)->and($identity['home_score'])->toBe(97)
        ->and($identity['identity_adjudication']['authority'])->toBe('reviewed_internal_derived_identity')
        ->and(DB::table('event_input_snapshots')->get()->toArray())->toEqual($before[1]);
    $again = $service->inspect(7620);
    expect($again['admission'])->toBe('already_applied')->and($again['max_write_footprint']['business_rows'])->toBe(0)
        ->and($service->apply(7620, $again['fingerprint'])['status'])->toBe('already_applied')->and(ProviderSourceFile::count())->toBe(2);
});

it('refuses frozen input drift without registering a decision', function () {
    $f = cbbIdentityDecisionFixture();
    $service = app(CbbEvaluationIdentityAdjudication::class);
    $plan = $service->inspect(7620);
    DB::table('event_input_snapshots')->where('id', $f['snapshot']->id)->update(['inputs' => json_encode(['home' => ['team_id' => $f['home']->id], 'away' => ['team_id' => $f['actual']->id]])]);
    expect(fn () => $service->apply(7620, $plan['fingerprint']))->toThrow(RuntimeException::class)
        ->and(ProviderSourceFile::count())->toBe(0);
});

it('withdraws the reviewed latest forecast without changing old inputs or grading it', function () {
    $f = cbbIdentityDecisionFixture('withdraw');
    $service = app(CbbEvaluationIdentityAdjudication::class);
    $plan = $service->inspect(7146);
    $service->apply(7146, $plan['fingerprint']);
    expect($f['prediction']->fresh()->publication_state)->toBe('withdrawn')
        ->and($service->withdrawn($f['prediction']->fresh())['action'])->toBe('withdraw')
        ->and(DB::table('prediction_evaluations')->count())->toBe(0);
});

it('fails closed on changed current authority and exact-case input', function (string $kind) {
    $f = cbbIdentityDecisionFixture();
    $service = app(CbbEvaluationIdentityAdjudication::class);
    $service->apply(7620, $service->inspect(7620)['fingerprint']);
    switch ($kind) {
        case 'snapshot': DB::table('event_input_snapshots')->where('id', $f['snapshot']->id)->update(['inputs' => '{}']);
            break;
        case 'result': DB::table('sport_event_results')->where('id', $f['result']->id)->update(['result_hash' => str_repeat('b', 64)]);
            break;
        case 'result_identity': DB::table('sport_event_results')->where('id', $f['result']->id)->update(['metadata' => json_encode(['home_team_id' => $f['actual']->id, 'away_team_id' => $f['home']->id])]);
            break;
        case 'new_result': SportEventResult::factory()->create(['sport_event_id' => $f['event']->id, 'revision' => 2]);
            break;
        case 'team_binding': DB::table('cbb_teams')->where('id', $f['actual']->id)->update(['espn_id' => '9999999']);
            break;
        case 'new_forecast': CanonicalPrediction::factory()->create(['sport_event_id' => $f['event']->id, 'sport' => 'cbb', 'phase' => 'pregame', 'revision' => 2]);
            break;
        case 'source_path': DB::table('provider_source_files')->where('dataset', CbbEvaluationIdentityAdjudication::DATASET)->update(['object_key' => 'wrong.json']);
            break;
        case 'link': DB::table('provider_import_manifests')->where('dataset', CbbEvaluationIdentityAdjudication::DATASET)->update(['options' => '{}']);
            break;
        case 'source_bytes': $file = ProviderSourceFile::where('dataset', CbbEvaluationIdentityAdjudication::DATASET)->firstOrFail();
            Storage::disk('provider-object-storage')->put($file->object_key, str_repeat('x', $file->size_bytes));
            break;
        case 'application_bytes': $file = ProviderSourceFile::where('dataset', CbbEvaluationIdentityAdjudication::APPLICATION)->firstOrFail();
            Storage::disk('provider-object-storage')->put($file->object_key, str_repeat('x', $file->size_bytes));
            break;
        case 'unknown_policy_field': config(['cbb_evaluation_identity.cases.7620.unreviewed' => true]);
            break;
        case 'retained_event': Storage::disk('provider-object-storage')->put($f['policy']['retained_event']['path'], '{}');
            break;
    }
    expect(fn () => $service->proof(7620))->toThrow(RuntimeException::class);
})->with(['snapshot', 'result', 'result_identity', 'new_result', 'team_binding', 'new_forecast', 'source_path', 'link', 'source_bytes', 'application_bytes', 'unknown_policy_field', 'retained_event']);

it('rolls back withdrawal and every provenance row after a late write callback changes an unowned field', function () {
    $f = cbbIdentityDecisionFixture('withdraw');
    $service = app(CbbEvaluationIdentityAdjudication::class);
    $plan = $service->inspect(7146);
    $before = DB::table('predictions')->where('id', $f['prediction']->id)->first();
    $dispatcher = CanonicalPrediction::getEventDispatcher();
    CanonicalPrediction::setEventDispatcher(clone $dispatcher);
    try {
        CanonicalPrediction::updated(function () use ($f) {
            DB::table('cbb_games')->where('id', $f['game']->id)->update(['home_score' => 1]);
        });
        expect(fn () => $service->apply(7146, $plan['fingerprint']))->toThrow(RuntimeException::class);
    } finally {
        CanonicalPrediction::setEventDispatcher($dispatcher);
    }
    expect(DB::table('predictions')->where('id', $f['prediction']->id)->first())->toEqual($before)
        ->and($f['game']->fresh()->home_score)->toBe(97)->and(ProviderSourceFile::count())->toBe(0)
        ->and(ProviderImportManifest::count())->toBe(0)->and(DB::table('prediction_evaluations')->count())->toBe(0);
});

it('records actual microsecond application time and seconds SQL projection without pretending to preserve dry-run time', function () {
    $f = cbbIdentityDecisionFixture('withdraw');
    $service = app(CbbEvaluationIdentityAdjudication::class);
    $plan = $service->inspect(7146);
    $this->travelTo(CarbonImmutable::parse('2026-12-09T03:00:01.123456Z'));
    try {
        $service->apply(7146, $plan['fingerprint']);
        $file = ProviderSourceFile::where('dataset', CbbEvaluationIdentityAdjudication::APPLICATION)->firstOrFail();
        $document = json_decode(Storage::disk('provider-object-storage')->get($file->object_key), true, 64, JSON_THROW_ON_ERROR);
        expect($document['write_clock']['utc6'])->toBe('2026-12-09T03:00:01.123456Z')
            ->and($document['write_clock']['sql_projection'])->toBe('2026-12-08 21:00:01')
            ->and($document['write_clock']['sql_timezone'])->toBe('America/Chicago')
            ->and(DB::table('predictions')->where('id', $f['prediction']->id)->value('withdrawn_at'))->toBe('2026-12-08 21:00:01')
            ->and($document['reviewed_plan']['fingerprint'])->toBe($plan['fingerprint']);
    } finally {
        $this->travelBack();
    }
});

it('keeps read-only fact authority across unrelated deployment while refusing a stale execution fingerprint', function () {
    $f = cbbIdentityDecisionFixture();
    $service = app(CbbEvaluationIdentityAdjudication::class);
    $plan = $service->inspect(7620);
    config(['app.code_version' => 'changed-synthetic-revision']);
    expect(fn () => $service->apply(7620, $plan['fingerprint']))->toThrow(RuntimeException::class)
        ->and(ProviderSourceFile::count())->toBe(0);
    $service->apply(7620, $service->inspect(7620)['fingerprint']);
    $proof = $service->proof(7620);
    config(['app.code_version' => 'later-unrelated-synthetic-revision']);
    expect($service->proof(7620))->toBe($proof);
});

it('binds the read-only SQL identity exception to snapshots current results and actual receipt rows', function () {
    $f = cbbIdentityDecisionFixture();
    $service = app(CbbEvaluationIdentityAdjudication::class);
    $service->apply(7620, $service->inspect(7620)['fingerprint']);
    $query = CanonicalPrediction::query()->matchingCbbIdentity(true)->whereKey($f['prediction']->id);
    expect((clone $query)->exists())->toBeTrue();
    // Build SQL while proof is valid, then change a pinned source row before it executes.
    DB::table('provider_source_files')->where('dataset', CbbEvaluationIdentityAdjudication::DATASET)->update(['uri' => 'storage://changed']);
    expect($query->exists())->toBeFalse();
});

it('binds a prebuilt SQL identity exception to the current result head and actual JSON bytes', function (string $drift) {
    $f = cbbIdentityDecisionFixture();
    $service = app(CbbEvaluationIdentityAdjudication::class);
    $service->apply(7620, $service->inspect(7620)['fingerprint']);
    $query = CanonicalPrediction::query()->matchingCbbIdentity(true)->whereKey($f['prediction']->id);
    expect((clone $query)->exists())->toBeTrue();
    if ($drift === 'new_result') {
        SportEventResult::factory()->create(['sport_event_id' => $f['event']->id, 'revision' => 2]);
    } else {
        DB::table('event_input_snapshots')->where('id', $f['snapshot']->id)->update(['inputs' => '{}']);
    }
    expect($query->exists())->toBeFalse();
})->with(['new_result', 'actual_json']);

it('selects a reviewed withdrawn latest CBB forecast terminally without reviving its superseded predecessor', function () {
    $f = cbbIdentityDecisionFixture('withdraw');
    // Seed a previous immutable published revision with the same original wrong intended opponent.
    DB::table('predictions')->where('id', $f['prediction']->id)->update(['revision' => 2]);
    $olderRun = CalculationRun::factory()->create(['sport_event_id' => $f['event']->id, 'event_input_snapshot_id' => $f['snapshot']->id]);
    $older = CanonicalPrediction::factory()->create(['sport_event_id' => $f['event']->id, 'sport' => 'cbb', 'phase' => 'pregame', 'revision' => 1,
        'calculation_run_id' => $olderRun->id, 'publication_state' => 'superseded', 'published_at' => now()->subDays(2), 'superseded_at' => now()->subDay()]);
    $policy = $f['policy'];
    $pin = $policy['predictions'][0];
    $policy['predictions'][0]['revision'] = 2;
    $pin['id'] = $older->id;
    $pin['run_id'] = $olderRun->id;
    $policy['predictions'][] = $pin;
    config(['cbb_evaluation_identity.cases.7146' => $policy]);
    $oldRow = DB::table('predictions')->where('id', $older->id)->first();
    $service = app(CbbEvaluationIdentityAdjudication::class);
    $plan = $service->inspect(7146);
    $service->apply(7146, $plan['fingerprint']);
    $evaluator = app(CanonicalTeamGameEvaluator::class);
    expect($evaluator->evaluate($f['game']->fresh(), 'cbb'))->toBeNull()
        ->and($evaluator->pendingGameIds(collect([$f['game']->fresh()]), 'cbb')->all())->toBe([])
        ->and($evaluator->reviewedUngradable($f['game']->fresh())['action'])->toBe('withdraw')
        ->and(DB::table('predictions')->where('id', $older->id)->first())->toEqual($oldRow)
        ->and(DB::table('prediction_evaluations')->count())->toBe(0);
    $this->artisan('cbb:evaluate-canonical-predictions', ['--game' => 7146])
        ->expectsOutputToContain('1 reviewed withdrawn/ungradable forecasts')
        ->assertSuccessful();
    expect($service->apply(7146, $plan['fingerprint'])['status'])->toBe('already_applied');
});

it('appends identity-qualified current grading with raw actual participants and frozen intended participants separate', function () {
    $f = cbbIdentityDecisionFixture('equivalent', true);
    $service = app(CbbEvaluationIdentityAdjudication::class);
    $service->apply(7620, $service->inspect(7620)['fingerprint']);
    $evaluator = app(CanonicalPredictionEvaluator::class);
    $grade = $evaluator->evaluate($f['prediction']->fresh(), $f['result']);
    expect($grade->actuals['away_team_id'])->toBe($f['frozen']->id)
        ->and($grade->actuals['actual_away_team_id'])->toBe($f['actual']->id)
        ->and($grade->market_comparison['identity_adjudication']['authority'])->toBe('reviewed_internal_derived_identity')
        ->and($evaluator->hasCurrentEvaluation($f['prediction']->fresh(), $f['result']))->toBeTrue();
    $same = $evaluator->evaluate($f['prediction']->fresh(), $f['result']);
    expect($same->id)->toBe($grade->id)->and(PredictionEvaluation::count())->toBe(1);
});

it('refuses late source or business drift after the last application-body IO without issuing authority', function (string $kind) {
    $f = cbbIdentityDecisionFixture();
    $service = app(CbbEvaluationIdentityAdjudication::class);
    $service->apply(7620, $service->inspect(7620)['fingerprint']);
    $manager = Storage::getFacadeRoot();
    $disk = Storage::disk('provider-object-storage');
    $calls = 0;
    $proxy = Mockery::mock($disk);
    $proxy->shouldReceive('readStream')->andReturnUsing(function ($path) use ($disk, &$calls, $kind, $f) {
        $stream = $disk->readStream($path);
        $calls++;
        if ($calls === 4) {
            if ($kind === 'source') {
                DB::table('provider_source_files')->where('dataset', CbbEvaluationIdentityAdjudication::DATASET)->update(['metadata' => '{}']);
            } elseif ($kind === 'decision_bytes') {
                $file = ProviderSourceFile::where('dataset', CbbEvaluationIdentityAdjudication::DATASET)->firstOrFail();
                $disk->put($file->object_key, str_repeat('x', $file->size_bytes));
            } elseif ($kind === 'retained_bytes') {
                $disk->put($f['policy']['retained_event']['path'], '{}');
            } elseif ($kind === 'result') {
                DB::table('sport_event_results')->where('id', $f['result']->id)->update(['home_score' => 1]);
            } else {
                DB::beginTransaction();
            }
        }

        return $stream;
    });
    Storage::shouldReceive('disk')->with('provider-object-storage')->andReturn($proxy);
    try {
        expect(fn () => $service->proof(7620))->toThrow(RuntimeException::class);
        expect($calls)->toBeGreaterThanOrEqual(4);
    } finally {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        Storage::swap($manager);
    }
})->with(['source', 'result', 'frame', 'decision_bytes', 'retained_bytes']);

it('ordinary CBB entry records actual current grading and repeated readproof creates no new objects or receipts', function () {
    $f = cbbIdentityDecisionFixture('equivalent', true);
    $service = app(CbbEvaluationIdentityAdjudication::class);
    $service->apply(7620, $service->inspect(7620)['fingerprint']);
    $objects = Storage::disk('provider-object-storage')->allFiles();
    $sources = DB::table('provider_source_files')->get()->toArray();
    $links = DB::table('provider_import_manifests')->get()->toArray();
    $originalResult = DB::table('sport_event_results')->get()->toArray();
    $grade = app(EvaluateCanonicalPrediction::class)->execute($f['game']->fresh());
    expect($grade)->not->toBeNull()->and($grade->actuals['actual_away_team_id'])->toBe($f['actual']->id);
    $proof = $service->proof(7620);
    $this->travel(3)->hours();
    expect($service->proof(7620))->toBe($proof)
        ->and(Storage::disk('provider-object-storage')->allFiles())->toBe($objects)
        ->and(DB::table('provider_source_files')->get()->toArray())->toEqual($sources)
        ->and(DB::table('provider_import_manifests')->get()->toArray())->toEqual($links)
        ->and(DB::table('sport_event_results')->get()->toArray())->toEqual($originalResult);
    $this->travelBack();
});

it('rolls back new grading after late evaluation callbacks change grades or frozen evidence', function (string $kind) {
    $f = cbbIdentityDecisionFixture('equivalent', true);
    $service = app(CbbEvaluationIdentityAdjudication::class);
    $service->apply(7620, $service->inspect(7620)['fingerprint']);
    $dispatcher = PredictionEvaluation::getEventDispatcher();
    PredictionEvaluation::setEventDispatcher(clone $dispatcher);
    try {
        PredictionEvaluation::created(function ($grade) use ($kind, $f) {
            if ($kind === 'grade') {
                DB::table('prediction_evaluations')->where('id', $grade->id)->update(['errors' => '{}']);
            } else {
                DB::table('event_input_snapshots')->where('id', $f['snapshot']->id)->update(['inputs' => '{}']);
            }
        });
        expect(fn () => app(CanonicalPredictionEvaluator::class)->evaluate($f['prediction']->fresh(), $f['result']))->toThrow(RuntimeException::class);
    } finally {
        PredictionEvaluation::setEventDispatcher($dispatcher);
    }
    expect(PredictionEvaluation::count())->toBe(0)->and(ProviderSourceFile::count())->toBe(2)
        ->and($service->proof(7620)['action'])->toBe('equivalent');
})->with(['grade', 'snapshot']);
