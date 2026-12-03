<?php

use App\Models\CalculationRelease;
use App\Models\CalculationReleaseComponent;
use App\Services\NFL\NflCanonicalTrainingLineage;
use App\Services\NFL\Predictions\NflCalculationReleaseRegistrar;
use App\Services\NFL\Predictions\NflTabularReleaseRegistrar;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;
use Tests\Support\NflCanonicalTrainingLineageFixture;

uses(StandaloneEloTestCase::class, NflCanonicalTrainingLineageFixture::class);

beforeEach(function () {
    config(['app.code_version' => str_repeat('a', 40)]);
    $this->setUpCanonicalTrainingLineageFixture();
    $lineage = app(NflCanonicalTrainingLineage::class);
    $inspection = $lineage->inspect($this->artifact->id);
    $lineage->apply($this->artifact->id, $inspection['plan_sha256']);
    $this->baseline = app(NflCalculationReleaseRegistrar::class)->register('1.3.2', effectiveAt: now()->subMinute()->toImmutable());
});

afterEach(function () {
    $this->tearDownCanonicalTrainingLineageFixture();
});

it('inspects actual registered lineage without creating a hybrid release or changing approval', function () {
    $before = $this->artifact->fresh()->getRawOriginal();
    $preview = app(NflTabularReleaseRegistrar::class)->inspect($this->artifact->id, $this->baseline->public_id, ['win_probability', 'spread']);
    expect($preview['status'])->toBe('inspection_only')->and($preview['plan']['definition']['release_type'])->toBe('hybrid')
        ->and(CalculationRelease::query()->count())->toBe(1)->and(CalculationReleaseComponent::query()->count())->toBe(0)
        ->and($this->artifact->fresh()->getRawOriginal())->toBe($before);
});

it('registers exactly one neutral hybrid draft and reuses its components without approval or clock renewal', function () {
    $registrar = app(NflTabularReleaseRegistrar::class);
    $preview = $registrar->inspect($this->artifact->id, $this->baseline->public_id, ['win_probability', 'spread']);
    $before = $this->artifact->fresh()->getRawOriginal();
    $result = $registrar->register($this->artifact->id, $this->baseline->public_id, ['win_probability', 'spread'], $preview['plan_sha256']);
    $release = CalculationRelease::query()->findOrFail($result['release_id']);
    expect($result['status'])->toBe('registered_draft')->and($release->status)->toBe('draft')
        ->and($release->release_type)->toBe('hybrid')->and($release->approved_at_utc)->toBeNull()
        ->and($release->effective_at_utc)->toBeNull()->and($release->approved_by)->toBeNull()
        ->and($release->components()->count())->toBe(3)->and($this->baseline->fresh()->status)->toBe('approved')
        ->and($this->artifact->fresh()->getRawOriginal())->toBe($before);
    $raw = $release->getRawOriginal();
    $components = $release->components()->orderBy('market_type')->get()->map->getRawOriginal()->all();
    $again = $registrar->register($this->artifact->id, $this->baseline->public_id, ['win_probability', 'spread'], $preview['plan_sha256']);
    expect($again['status'])->toBe('retained')->and($again['release_id'])->toBe($release->id)
        ->and($release->fresh()->getRawOriginal())->toBe($raw)
        ->and($release->components()->orderBy('market_type')->get()->map->getRawOriginal()->all())->toBe($components);
});

it('refuses a model callback that tries to physically commit an incomplete component cohort', function () {
    $registrar = app(NflTabularReleaseRegistrar::class);
    $preview = $registrar->inspect($this->artifact->id, $this->baseline->public_id, ['spread']);
    $dispatcher = CalculationReleaseComponent::getEventDispatcher();
    CalculationReleaseComponent::setEventDispatcher(clone $dispatcher);
    CalculationReleaseComponent::created(function () {
        DB::commit();
    });
    try {
        expect(fn () => $registrar->register($this->artifact->id, $this->baseline->public_id, ['spread'], $preview['plan_sha256']))
            ->toThrow(RuntimeException::class);
    } finally {
        CalculationReleaseComponent::setEventDispatcher($dispatcher);
    }
    expect(CalculationRelease::query()->count())->toBe(1)->and(CalculationReleaseComponent::query()->count())->toBe(0);
});

it('refuses a late extra component inserted by a committing listener', function () {
    $registrar = app(NflTabularReleaseRegistrar::class);
    $preview = $registrar->inspect($this->artifact->id, $this->baseline->public_id, ['spread']);
    $connection = DB::connection();
    $dispatcher = $connection->getEventDispatcher();
    $connection->setEventDispatcher(clone $dispatcher);
    $connection->getEventDispatcher()->listen(TransactionCommitting::class, function ($event) use ($connection) {
        if ($event->connection === $connection && $connection->transactionLevel() === 1) {
            $id = $connection->table('calculation_releases')->where('calculator_name', 'nfl-pregame-tabular')->value('id');
            if ($id !== null) {
                $connection->table('calculation_release_components')->insert(['calculation_release_id' => $id,
                    'component_type' => 'rules', 'role' => 'unexpected', 'market_type' => 'total', 'weight' => 1]);
            }
        }
    });
    try {
        expect(fn () => $registrar->register($this->artifact->id, $this->baseline->public_id, ['spread'], $preview['plan_sha256']))
            ->toThrow(RuntimeException::class, 'final component set changed');
    } finally {
        $connection->setEventDispatcher($dispatcher);
    }
    expect(CalculationRelease::query()->count())->toBe(1)->and(CalculationReleaseComponent::query()->count())->toBe(0)
        ->and($connection->transactionLevel())->toBe(0);
});

it('refuses stale inspected sources and preserves the existing baseline', function () {
    $registrar = app(NflTabularReleaseRegistrar::class);
    $preview = $registrar->inspect($this->artifact->id, $this->baseline->public_id, ['spread']);
    $this->artifact->update(['model_version' => 'changed-control']);
    expect(fn () => $registrar->register($this->artifact->id, $this->baseline->public_id, ['spread'], $preview['plan_sha256']))
        ->toThrow(RuntimeException::class, 'inspected source changed');
    expect(CalculationRelease::query()->count())->toBe(1)->and(CalculationReleaseComponent::query()->count())->toBe(0)
        ->and($this->baseline->fresh()->status)->toBe('approved');
});

it('uses a separately chosen explicit patch version for a different market binding', function () {
    $registrar = app(NflTabularReleaseRegistrar::class);
    foreach (['1.4.0' => ['spread'], '1.4.1' => ['win_probability', 'spread']] as $version => $markets) {
        $preview = $registrar->inspect($this->artifact->id, $this->baseline->public_id, $markets, $version);
        $result = $registrar->register($this->artifact->id, $this->baseline->public_id, $markets, $preview['plan_sha256'], $version);
        expect($result['release_status'])->toBe('draft');
    }
    expect(CalculationRelease::query()->count())->toBe(3)->and(CalculationReleaseComponent::query()->count())->toBe(6);
});

it('retains operator annotations while reusing the exact immutable draft definition', function () {
    $registrar = app(NflTabularReleaseRegistrar::class);
    $preview = $registrar->inspect($this->artifact->id, $this->baseline->public_id, ['spread']);
    $result = $registrar->register($this->artifact->id, $this->baseline->public_id, ['spread'], $preview['plan_sha256']);
    $release = CalculationRelease::query()->findOrFail($result['release_id']);
    $release->update(['metadata' => [...$release->metadata, 'operator_note' => 'keep this annotation']]);
    $before = $release->fresh()->getRawOriginal();
    expect($registrar->register($this->artifact->id, $this->baseline->public_id, ['spread'], $preview['plan_sha256'])['status'])->toBe('retained')
        ->and($release->fresh()->getRawOriginal())->toBe($before);
});

it('refuses an oversized extra component during inspection instead of filtering it out of the cohort', function () {
    $registrar = app(NflTabularReleaseRegistrar::class);
    $preview = $registrar->inspect($this->artifact->id, $this->baseline->public_id, ['spread']);
    $result = $registrar->register($this->artifact->id, $this->baseline->public_id, ['spread'], $preview['plan_sha256']);
    DB::table('calculation_release_components')->insert(['calculation_release_id' => $result['release_id'],
        'component_type' => 'rules', 'role' => 'unexpected', 'market_type' => 'total', 'weight' => 1,
        'configuration' => json_encode(['synthetic' => str_repeat('x', 70000)], JSON_THROW_ON_ERROR)]);
    expect(fn () => $registrar->inspect($this->artifact->id, $this->baseline->public_id, ['spread']))
        ->toThrow(RuntimeException::class, 'existing payload byte budget');
    expect(CalculationReleaseComponent::query()->count())->toBe(4)
        ->and(CalculationRelease::query()->findOrFail($result['release_id'])->status)->toBe('draft');
});
