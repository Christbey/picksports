<?php

use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CalculationRelease;
use App\Models\CFB\Team;
use App\Services\CFB\Predictions\CfbCalculationReleaseDefinition;
use App\Services\CFB\Predictions\CfbCalculator;
use App\Services\CFB\Predictions\CfbInputSnapshotBuilder;
use App\Services\Predictions\CalculationReleaseManager;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Predictions\CanonicalRulesReleaseRegistrar;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);
beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-29T12:00:00Z'));
    config(['app.code_version' => str_repeat('a', 40)]);
});
afterEach(fn () => $this->travelBack());

function registerSyntheticCanonicalDraft(): CalculationRelease
{
    return app(CanonicalRulesReleaseRegistrar::class)->register(app(CfbCalculationReleaseDefinition::class),
        CfbCalculator::class, CfbInputSnapshotBuilder::class, approve: false);
}

it('never treats a creation callback status substitution as actual draft approval', function (): void {
    $dispatcher = CalculationRelease::getEventDispatcher();
    CalculationRelease::setEventDispatcher(clone $dispatcher);
    CalculationRelease::creating(function (CalculationRelease $row): void {
        $row->forceFill(['status' => 'approved', 'approved_at' => now(), 'approved_at_utc' => now()->utc(),
            'effective_at' => now(), 'effective_at_utc' => now()->utc(), 'approved_by' => 'synthetic-substitution',
            'approval_reason' => 'Not an actual Manager approval.']);
    });
    try {
        expect(fn () => registerSyntheticCanonicalDraft())->toThrow(PredictionLifecycleException::class);
        expect(DB::table('calculation_releases')->count())->toBe(0);
    } finally {
        CalculationRelease::setEventDispatcher($dispatcher);
    }
});

it('rolls back a failed new draft definition instead of leaving a partial registered row', function (): void {
    $dispatcher = CalculationRelease::getEventDispatcher();
    CalculationRelease::setEventDispatcher(clone $dispatcher);
    CalculationRelease::creating(function (CalculationRelease $row): void {
        $configuration = $row->configuration;
        $configuration['synthetic_registration_replacement'] = true;
        $row->configuration = $configuration;
    });
    try {
        expect(fn () => registerSyntheticCanonicalDraft())->toThrow(PredictionLifecycleException::class);
        expect(DB::table('calculation_releases')->count())->toBe(0)
            ->and(DB::connection()->transactionLevel())->toBe(0);
    } finally {
        CalculationRelease::setEventDispatcher($dispatcher);
    }
});

it('rejects a raw created callback definition replacement before acknowledging the original draft', function (): void {
    $dispatcher = CalculationRelease::getEventDispatcher();
    CalculationRelease::setEventDispatcher(clone $dispatcher);
    CalculationRelease::created(function (CalculationRelease $row): void {
        $configuration = $row->configuration;
        $configuration['synthetic_registration_replacement'] = true;
        DB::table('calculation_releases')->where('id', $row->id)->update([
            'configuration' => json_encode($configuration, JSON_THROW_ON_ERROR),
            'configuration_hash' => app(CanonicalPayloadHasher::class)->hash($configuration),
        ]);
    });
    try {
        expect(fn () => registerSyntheticCanonicalDraft())->toThrow(PredictionLifecycleException::class);
        expect(DB::table('calculation_releases')->count())->toBe(0);
    } finally {
        CalculationRelease::setEventDispatcher($dispatcher);
    }
});

it('does not acknowledge a callback-replaced hydration status on an existing draft', function (): void {
    $draft = registerSyntheticCanonicalDraft();
    $before = (array) DB::table('calculation_releases')->where('id', $draft->id)->first();
    $dispatcher = CalculationRelease::getEventDispatcher();
    CalculationRelease::setEventDispatcher(clone $dispatcher);
    CalculationRelease::retrieved(function (CalculationRelease $row): void {
        $row->setRawAttributes([...$row->getAttributes(), 'status' => 'approved'], true);
    });
    try {
        expect(fn () => registerSyntheticCanonicalDraft())->toThrow(PredictionLifecycleException::class);
        expect((array) DB::table('calculation_releases')->where('id', $draft->id)->first())->toBe($before);
    } finally {
        CalculationRelease::setEventDispatcher($dispatcher);
    }
});

it('unwinds only registration-owned leaked frames and discards their after-commit callback', function (bool $callerTransaction): void {
    $connection = DB::connection();
    $team = Team::factory()->create(['elo_rating' => 1500]);
    if ($callerTransaction) {
        $connection->beginTransaction();
        DB::table('cfb_teams')->where('id', $team->id)->update(['elo_rating' => 1501]);
    }
    $callbacks = 0;
    $dispatcher = CalculationRelease::getEventDispatcher();
    CalculationRelease::setEventDispatcher(clone $dispatcher);
    CalculationRelease::created(function () use ($connection, &$callbacks): void {
        $connection->afterCommit(function () use (&$callbacks): void {
            $callbacks++;
        });
        $connection->beginTransaction();
    });
    try {
        expect(fn () => registerSyntheticCanonicalDraft())->toThrow(PredictionLifecycleException::class);
        expect($connection->transactionLevel())->toBe($callerTransaction ? 1 : 0)
            ->and($connection->getPdo()->inTransaction())->toBe($callerTransaction)
            ->and(DB::table('calculation_releases')->count())->toBe(0)
            ->and((float) DB::table('cfb_teams')->where('id', $team->id)->value('elo_rating'))->toBe($callerTransaction ? 1501.0 : 1500.0)
            ->and($callbacks)->toBe(0);
    } finally {
        CalculationRelease::setEventDispatcher($dispatcher);
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack(0);
        }
    }
})->with([false, true]);

it('keeps ordinary registration idempotent and distinguishes an existing genuine approval', function (): void {
    $draft = registerSyntheticCanonicalDraft();
    $before = (array) DB::table('calculation_releases')->where('id', $draft->id)->first();
    expect($draft->status)->toBe('draft')->and(registerSyntheticCanonicalDraft()->id)->toBe($draft->id)
        ->and((array) DB::table('calculation_releases')->where('id', $draft->id)->first())->toBe($before);
    foreach (['effective_at', 'approved_at', 'retired_at', 'invalidated_at',
        'effective_at_utc', 'approved_at_utc', 'retired_at_utc', 'invalidated_at_utc'] as $field) {
        expect($before[$field])->toBeNull();
    }
    $approved = app(CalculationReleaseManager::class)->approve($draft, 'synthetic-owner', 'Genuine registration compatibility control.');
    $approvedBefore = (array) DB::table('calculation_releases')->where('id', $approved->id)->first();
    expect(registerSyntheticCanonicalDraft()->status)->toBe('approved')
        ->and((array) DB::table('calculation_releases')->where('id', $approved->id)->first())->toBe($approvedBefore)
        ->and(DB::table('calculation_releases')->count())->toBe(1);
});

it('refuses lifecycle clocks on both new and existing drafts', function (bool $existing): void {
    $draft = $existing ? registerSyntheticCanonicalDraft() : null;
    if ($draft !== null) {
        DB::table('calculation_releases')->where('id', $draft->id)->update(['retired_at_utc' => '2026-11-29 12:00:00.000000']);
    }
    $before = DB::table('calculation_releases')->get()->map(fn ($r) => (array) $r)->all();
    $dispatcher = CalculationRelease::getEventDispatcher();
    CalculationRelease::setEventDispatcher(clone $dispatcher);
    if (! $existing) {
        CalculationRelease::creating(fn (CalculationRelease $row) => $row->forceFill(['approved_by' => 'not-approved']));
    }
    try {
        expect(fn () => registerSyntheticCanonicalDraft())->toThrow(PredictionLifecycleException::class);
        expect(DB::table('calculation_releases')->get()->map(fn ($r) => (array) $r)->all())->toBe($before)
            ->and(DB::connection()->transactionLevel())->toBe(0);
    } finally {
        CalculationRelease::setEventDispatcher($dispatcher);
    }
})->with([false, true]);

it('observes raw SQL effects of the final retrieved callback before acknowledgment', function (): void {
    $draft = registerSyntheticCanonicalDraft();
    $before = (array) DB::table('calculation_releases')->where('id', $draft->id)->first();
    $dispatcher = CalculationRelease::getEventDispatcher();
    CalculationRelease::setEventDispatcher(clone $dispatcher);
    $retrieved = 0;
    CalculationRelease::retrieved(function (CalculationRelease $row) use (&$retrieved): void {
        if (++$retrieved === 2) {
            DB::table('calculation_releases')->where('id', $row->id)->update(['status' => 'invalidated']);
        }
    });
    try {
        expect(fn () => registerSyntheticCanonicalDraft())->toThrow(PredictionLifecycleException::class);
        expect($retrieved)->toBe(2)
            ->and((array) DB::table('calculation_releases')->where('id', $draft->id)->first())->toBe($before);
    } finally {
        CalculationRelease::setEventDispatcher($dispatcher);
    }
});

it('refuses a vetoed draft insert without leaving rows or transaction frames', function (): void {
    $dispatcher = CalculationRelease::getEventDispatcher();
    CalculationRelease::setEventDispatcher(clone $dispatcher);
    CalculationRelease::creating(fn () => false);
    try {
        expect(fn () => registerSyntheticCanonicalDraft())->toThrow(PredictionLifecycleException::class);
        expect(DB::table('calculation_releases')->count())->toBe(0)
            ->and(DB::connection()->transactionLevel())->toBe(0);
    } finally {
        CalculationRelease::setEventDispatcher($dispatcher);
    }
});

it('preserves operator metadata and the caller transaction on successful idempotent registration', function (): void {
    $draft = registerSyntheticCanonicalDraft();
    $metadata = [...$draft->metadata, 'operator_note' => 'Synthetic compatibility annotation.'];
    $draft->update(['metadata' => $metadata]);
    $before = (array) DB::table('calculation_releases')->where('id', $draft->id)->first();
    $connection = DB::connection();
    $connection->beginTransaction();
    try {
        $registered = registerSyntheticCanonicalDraft();
        expect($registered->id)->toBe($draft->id)
            ->and($registered->metadata['operator_note'])->toBe($metadata['operator_note'])
            ->and(app(CanonicalPayloadHasher::class)->hash($registered->metadata))->toBe(app(CanonicalPayloadHasher::class)->hash($metadata))
            ->and((array) DB::table('calculation_releases')->where('id', $draft->id)->first())->toBe($before)
            ->and($connection->transactionLevel())->toBe(1)->and($connection->getPdo()->inTransaction())->toBeTrue();
        $connection->rollBack();
        expect(DB::table('calculation_releases')->count())->toBe(1);
    } finally {
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack(0);
        }
    }
});

it('does not acknowledge lookup callback changes to an existing genuine approved row', function (string $field): void {
    $draft = registerSyntheticCanonicalDraft();
    $approved = app(CalculationReleaseManager::class)->approve($draft, 'synthetic-owner', 'Genuine approval before idempotent lookup.');
    $before = (array) DB::table('calculation_releases')->where('id', $approved->id)->first();
    $dispatcher = CalculationRelease::getEventDispatcher();
    CalculationRelease::setEventDispatcher(clone $dispatcher);
    CalculationRelease::retrieved(function (CalculationRelease $row) use ($field): void {
        $value = $field === 'approved_by' ? 'callback-substitution' : json_encode([...$row->metadata, 'callback_annotation' => true], JSON_THROW_ON_ERROR);
        DB::table('calculation_releases')->where('id', $row->id)->update([$field => $value]);
        $row->setRawAttributes([...$row->getAttributes(), $field => $value], true);
    });
    try {
        expect(fn () => registerSyntheticCanonicalDraft())->toThrow(PredictionLifecycleException::class);
        expect((array) DB::table('calculation_releases')->where('id', $approved->id)->first())->toBe($before);
    } finally {
        CalculationRelease::setEventDispatcher($dispatcher);
    }
})->with(['approved_by', 'metadata']);
