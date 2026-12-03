<?php

use App\Models\CalculationRelease;
use App\Services\ML\ModelArtifactRegistry;
use App\Services\NFL\Predictions\NflTabularReleaseTransitions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;
use Tests\Support\NflManagedPublicationFixture;

uses(StandaloneEloTestCase::class, NflManagedPublicationFixture::class);

beforeEach(function () {
    $this->prepareNflManagedPublicationFixture(activate: false);
});

afterEach(function () {
    $this->travelBack();
    $this->tearDownCanonicalTrainingLineageFixture();
});

function nflReleaseOperator(string $operation, array $options = []): array
{
    $status = Artisan::call('nfl:tabular-release', ['operation' => $operation, ...$options]);

    return [$status, json_decode(Artisan::output(), true, 64, JSON_THROW_ON_ERROR)];
}

function nflOperatorApproval(): array
{
    return ['--actor' => 'synthetic-local-operator', '--reason' => 'Synthetic protocol control, not real approval', '--approval-reference' => 'synthetic-local-user-approval-reference'];
}

it('inspects source and readiness without changing any source approval or release lifecycle', function () {
    $sources = [$this->baseline, $this->release, $this->recoveryRelease, $this->artifact];
    $before = array_map(fn ($row) => $row->fresh()->getRawOriginal(), $sources);
    [$status, $inspection] = nflReleaseOperator('inspect-source', ['--candidate' => $this->release->public_id]);
    expect($status)->toBe(0)->and($inspection['result']['existing_release_id'])->toBe($this->release->id);
    [$status, $assessment] = nflReleaseOperator('assess', ['--candidate' => $this->release->public_id]);
    expect($status)->toBe(0)->and($assessment['result']['mutations'])->toBeFalse();
    [$status, $view] = nflReleaseOperator('review-activation', ['--candidate' => $this->release->public_id, '--recovery' => $this->recoveryRelease->public_id]);
    expect($status)->toBe(0)->and($view['result']['approval_granted'])->toBeFalse()
        ->and(array_map(fn ($row) => $row->fresh()->getRawOriginal(), $sources))->toBe($before)
        ->and(DB::table(NflTabularReleaseTransitions::RECEIPTS)->count())->toBe(0);
});

it('registers only exact inspected neutral candidate and recovery drafts and retains them on reuse', function () {
    $source = $this->artifact->fresh()->getRawOriginal();
    $options = ['--artifact' => $this->artifact->id, '--baseline' => $this->baseline->public_id,
        '--market' => ['spread'], '--release-version' => '1.4.1'];
    [$status, $inspection] = nflReleaseOperator('inspect-draft', $options);
    expect($status)->toBe(0);
    [$status, $registered] = nflReleaseOperator('register-draft', [...$options, '--plan-sha256' => $inspection['result']['plan_sha256']]);
    expect($status)->toBe(0)->and($registered['result']['release_status'])->toBe('draft');
    $candidate = CalculationRelease::query()->findOrFail($registered['result']['release_id']);
    [$status, $inspection] = nflReleaseOperator('inspect-draft', $options);
    [$status, $retained] = nflReleaseOperator('register-draft', [...$options, '--plan-sha256' => $inspection['result']['plan_sha256']]);
    expect($status)->toBe(0)->and($retained['result']['release_id'])->toBe($candidate->id);
    $recoveryOptions = ['--candidate' => $candidate->public_id, '--release-version' => '1.5.1'];
    [$status, $inspection] = nflReleaseOperator('inspect-recovery-draft', $recoveryOptions);
    expect($status)->toBe(0);
    [$status, $registered] = nflReleaseOperator('register-recovery-draft', [...$recoveryOptions, '--plan-sha256' => $inspection['result']['plan_sha256']]);
    $recovery = CalculationRelease::query()->findOrFail($registered['result']['release_id']);
    expect($status)->toBe(0)->and($candidate->approved_at)->toBeNull()->and($recovery->status)->toBe('draft')
        ->and($recovery->approved_at)->toBeNull()->and($this->baseline->fresh()->status)->toBe('approved')
        ->and($this->artifact->fresh()->getRawOriginal())->toBe($source)
        ->and(DB::table(NflTabularReleaseTransitions::RECEIPTS)->count())->toBe(0);
});

it('applies an exact reviewed activation through the serialized authority without promoting its artifact or generating picks', function () {
    $source = $this->artifact->fresh()->getRawOriginal();
    $targets = ['--candidate' => $this->release->public_id, '--recovery' => $this->recoveryRelease->public_id];
    [$status, $view] = nflReleaseOperator('review-activation', $targets);
    expect($status)->toBe(0);
    [$status, $applied] = nflReleaseOperator('activate', [...$targets, '--plan-sha256' => $view['result']['plan_sha256'], ...nflOperatorApproval()]);
    expect($status)->toBe(0)->and($applied['result']['status'])->toBe('applied_activation')
        ->and($this->release->fresh()->status)->toBe('approved')->and($this->baseline->fresh()->status)->toBe('retired')
        ->and($this->artifact->fresh()->getRawOriginal())->toBe($source)
        ->and(DB::table('predictions')->count())->toBe(0)->and(DB::table('prediction_publication_effects')->count())->toBe(0);
    [$status, $receipt] = nflReleaseOperator('receipt');
    expect($status)->toBe(0)->and($receipt['result']['approval_reference'])->toBe(nflOperatorApproval()['--approval-reference'])
        ->and((int) $receipt['result']['generation'])->toBe(1);
});

it('refuses missing approval, stale plans, disabled qualification and unrelated options without changing release authority', function () {
    $targets = ['--candidate' => $this->release->public_id, '--recovery' => $this->recoveryRelease->public_id];
    foreach ([['activate', [...$targets, '--plan-sha256' => str_repeat('0', 64)]],
        ['activate', [...$targets, '--plan-sha256' => str_repeat('0', 64), ...nflOperatorApproval()]],
        ['inspect-source', ['--candidate' => $this->release->public_id, '--actor' => 'wrong-operation']],
        ['inspect-draft', ['--artifact' => $this->artifact->id, '--baseline' => $this->baseline->public_id, '--market' => ['total']]],
        ['inspect-source', ['--candidate' => (string) $this->release->id]],
    ] as [$operation, $options]) {
        [$status, $result] = nflReleaseOperator($operation, $options);
        expect($status)->toBe(1)->and($result['status'])->toBe('operation_failed');
    }
    [$status, $view] = nflReleaseOperator('review-activation', $targets);
    config(['nfl_ml.canonical_activation.enabled' => false]);
    [$status, $result] = nflReleaseOperator('activate', [...$targets, '--plan-sha256' => $view['result']['plan_sha256'], ...nflOperatorApproval()]);
    expect($status)->toBe(1)->and($this->release->fresh()->status)->toBe('draft')
        ->and($this->baseline->fresh()->status)->toBe('approved')
        ->and((int) DB::table('nfl_pregame_release_authority')->value('generation'))->toBe(0)
        ->and(DB::table(NflTabularReleaseTransitions::RECEIPTS)->count())->toBe(0);
});

it('retains the actual SQL witness gate even if an evaluator reports passing live counts', function () {
    DB::table('prediction_feature_snapshots')->update(['pregame_safe' => false]);
    [$status, $result] = nflReleaseOperator('review-activation', ['--candidate' => $this->release->public_id, '--recovery' => $this->recoveryRelease->public_id]);
    expect($status)->toBe(1)->and($result['error'])->toContain('actual source-matched live witnesses')
        ->and($this->release->fresh()->status)->toBe('draft')->and($this->baseline->fresh()->status)->toBe('approved');
});

it('recovers through its reviewed receipt with activation disabled and candidate files unavailable', function () {
    $targets = ['--candidate' => $this->release->public_id, '--recovery' => $this->recoveryRelease->public_id];
    [$status, $view] = nflReleaseOperator('review-activation', $targets);
    [$status] = nflReleaseOperator('activate', [...$targets, '--plan-sha256' => $view['result']['plan_sha256'], ...nflOperatorApproval()]);
    expect($status)->toBe(0);
    config(['nfl_ml.canonical_activation.enabled' => false, 'nfl_ml.canonical_activation.qualified_code_revision' => null]);
    rename($this->root.'/owned.zip', $this->root.'/unavailable.zip');
    try {
        [$status, $view] = nflReleaseOperator('review-recovery');
        expect($status)->toBe(0);
        [$status, $result] = nflReleaseOperator('recover', ['--plan-sha256' => $view['result']['plan_sha256'], ...nflOperatorApproval()]);
        expect($status)->toBe(0)->and($result['result']['status'])->toBe('applied_recovery')
            ->and($this->recoveryRelease->fresh()->status)->toBe('approved')->and($this->release->fresh()->status)->toBe('retired')
            ->and((int) DB::table('nfl_pregame_release_authority')->value('generation'))->toBe(2);
    } finally {
        rename($this->root.'/unavailable.zip', $this->root.'/owned.zip');
    }
});

it('returns a bounded operator error without exposing a transport URL or token', function () {
    $registry = Mockery::mock(ModelArtifactRegistry::class);
    $registry->shouldReceive('materializeArtifact')->andThrow(new RuntimeException('https://private.invalid/object?token=synthetic-secret'));
    app()->instance(ModelArtifactRegistry::class, $registry);
    [$status, $result] = nflReleaseOperator('inspect-source', ['--candidate' => $this->release->public_id]);
    expect($status)->toBe(1)->and($result['error'])->not->toContain('synthetic-secret', 'private.invalid')
        ->and($this->release->fresh()->status)->toBe('draft');
});
