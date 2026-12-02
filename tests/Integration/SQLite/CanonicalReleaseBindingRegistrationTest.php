<?php

use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CalculationRelease;
use App\Services\CFB\Predictions\CfbCalculationReleaseDefinition;
use App\Services\CFB\Predictions\CfbCalculator;
use App\Services\CFB\Predictions\CfbInputSnapshotBuilder;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Predictions\CanonicalRulesReleaseRegistrar;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);
beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-02T12:00:00Z'));
    config(['app.code_version' => str_repeat('a', 40)]);
});
afterEach(fn () => $this->travelBack());

function registerSyntheticBoundDraft(array $metadata, ?string $publicId): CalculationRelease
{
    return app(CanonicalRulesReleaseRegistrar::class)->register(app(CfbCalculationReleaseDefinition::class),
        CfbCalculator::class, CfbInputSnapshotBuilder::class, approve: false, metadata: $metadata, publicId: $publicId);
}

it('binds an explicit public identity and nested metadata before draft creation', function (): void {
    $id = strtolower((string) Str::ulid());
    $binding = ['review_binding' => ['target' => 'synthetic-target', 'source' => 'synthetic-source']];
    $row = registerSyntheticBoundDraft($binding, $id);
    expect($row->public_id)->toBe($id)->and($row->status)->toBe('draft')
        ->and($row->metadata['review_binding'])->toBe($binding['review_binding'])
        ->and($row->metadata['calculator_class'])->toBe(CfbCalculator::class)
        ->and($row->metadata['snapshot_builder_class'])->toBe(CfbInputSnapshotBuilder::class)
        ->and($row->approved_by)->toBeNull()->and(DB::table('calculation_releases')->count())->toBe(1);
});

it('compares nested bindings canonically while preserving an existing database JSON representation', function (): void {
    $id = strtolower((string) Str::ulid());
    $binding = ['review_binding' => ['target' => 'synthetic-target', 'source' => 'synthetic-source']];
    $first = registerSyntheticBoundDraft($binding, $id);
    $wire = [...$first->metadata, 'review_binding' => array_reverse($binding['review_binding'], true)];
    DB::table('calculation_releases')->where('id', $first->id)->update(['metadata' => json_encode($wire, JSON_THROW_ON_ERROR)]);
    $before = (array) DB::table('calculation_releases')->where('id', $first->id)->first();
    $second = registerSyntheticBoundDraft($binding, $id);
    expect($second->id)->toBe($first->id)
        ->and(app(CanonicalPayloadHasher::class)->hash($second->metadata))->toBe(app(CanonicalPayloadHasher::class)->hash($first->metadata))
        ->and((array) DB::table('calculation_releases')->where('id', $first->id)->first())->toBe($before);
});

it('refuses a different nested binding for an existing identity without editing the draft', function (): void {
    $id = strtolower((string) Str::ulid());
    $first = registerSyntheticBoundDraft(['review_binding' => ['target' => 'first']], $id);
    $before = (array) DB::table('calculation_releases')->where('id', $first->id)->first();
    expect(fn () => registerSyntheticBoundDraft(['review_binding' => ['target' => 'replacement']], $id))->toThrow(PredictionLifecycleException::class);
    expect((array) DB::table('calculation_releases')->where('id', $first->id)->first())->toBe($before);
});

it('refuses a different explicit public identity for an existing definition', function (): void {
    $first = registerSyntheticBoundDraft([], strtolower((string) Str::ulid()));
    $before = (array) DB::table('calculation_releases')->where('id', $first->id)->first();
    expect(fn () => registerSyntheticBoundDraft([], strtolower((string) Str::ulid())))->toThrow(PredictionLifecycleException::class);
    expect((array) DB::table('calculation_releases')->where('id', $first->id)->first())->toBe($before)
        ->and(DB::table('calculation_releases')->count())->toBe(1);
});

it('refuses malformed explicit public identities before inserting a draft', function (string $id): void {
    expect(fn () => registerSyntheticBoundDraft([], $id))->toThrow(PredictionLifecycleException::class);
    expect(DB::table('calculation_releases')->count())->toBe(0);
})->with(['not-an-ulid', 'zzzzzzzzzzzzzzzzzzzzzzzzzz']);

it('refuses metadata that overrides implementation identity or uses ambiguous keys', function (array $metadata): void {
    expect(fn () => registerSyntheticBoundDraft($metadata, null))->toThrow(PredictionLifecycleException::class);
    expect(DB::table('calculation_releases')->count())->toBe(0);
})->with([
    'calculator' => [['calculator_class' => 'WrongCalculator']],
    'builder' => [['snapshot_builder_class' => 'WrongBuilder']],
    'numeric' => [[0 => 'not-a-named-binding']],
]);

it('rolls back a creating callback replacement of the requested public identity', function (): void {
    $dispatcher = CalculationRelease::getEventDispatcher();
    CalculationRelease::setEventDispatcher(clone $dispatcher);
    CalculationRelease::creating(fn (CalculationRelease $row) => $row->forceFill(['public_id' => '00000000000000000000000000']));
    try {
        expect(fn () => registerSyntheticBoundDraft([], strtolower((string) Str::ulid())))->toThrow(PredictionLifecycleException::class);
        expect(DB::table('calculation_releases')->count())->toBe(0)->and(DB::connection()->transactionLevel())->toBe(0);
    } finally {
        CalculationRelease::setEventDispatcher($dispatcher);
    }
});

it('retains an explicitly null metadata value as a present immutable binding', function (): void {
    $row = registerSyntheticBoundDraft(['review_binding' => null], null);
    expect(array_key_exists('review_binding', $row->metadata))->toBeTrue()->and($row->metadata['review_binding'])->toBeNull()
        ->and(registerSyntheticBoundDraft(['review_binding' => null], $row->public_id)->id)->toBe($row->id);
});
