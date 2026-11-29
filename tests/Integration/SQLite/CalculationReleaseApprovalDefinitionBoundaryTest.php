<?php

use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CalculationRelease;
use App\Services\Predictions\CalculationReleaseManager;
use App\Services\Predictions\CanonicalPayloadHasher;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

it('refuses a calculation approval whose frozen definition changes during persistence callbacks', function (string $phase): void {
    $release = CalculationRelease::factory()->create(['release_type' => 'rules', 'status' => 'draft',
        'configuration' => ['synthetic' => 'reviewed'],
        'configuration_hash' => app(CanonicalPayloadHasher::class)->hash(['synthetic' => 'reviewed'])]);
    $original = $release->fresh()->getAttributes();
    $dispatcher = CalculationRelease::getEventDispatcher();
    CalculationRelease::setEventDispatcher(clone $dispatcher);
    $calls = 0;
    $callback = function (CalculationRelease $row) use ($release, $phase, &$calls): void {
        $status = str_starts_with($phase, 'draft_') ? 'draft' : 'approved';
        if ($row->id !== $release->id || $row->status !== $status) {
            return;
        }
        $calls++;
        $configuration = ['synthetic' => 'unreviewed-callback'];
        $hash = app(CanonicalPayloadHasher::class)->hash($configuration);
        if ($phase === 'saving' || str_ends_with($phase, '_hydration')) {
            $row->configuration = $configuration;
            $row->configuration_hash = $hash;
        } else {
            DB::table('calculation_releases')->where('id', $row->id)->update([
                'configuration' => json_encode($configuration, JSON_THROW_ON_ERROR),
                'configuration_hash' => $hash,
            ]);
        }
    };
    $event = in_array($phase, ['saving', 'saved'], true) ? $phase : 'retrieved';
    CalculationRelease::{$event}($callback);
    $caught = false;
    try {
        try {
            app(CalculationReleaseManager::class)->approve($release, 'synthetic-owner', 'Approve the original frozen definition only.');
        } catch (PredictionLifecycleException $error) {
            $caught = $error->getMessage() === 'Calculation release definition changed during persistence.';
        }
    } finally {
        CalculationRelease::setEventDispatcher($dispatcher);
    }
    expect($calls)->toBeGreaterThan(0)->and($caught)->toBeTrue()
        ->and($release->fresh()->getAttributes())->toBe($original)
        ->and(DB::connection()->transactionLevel())->toBe(0);
})->with(['saving', 'saved', 'draft_hydration', 'draft_raw', 'approved_hydration', 'approved_raw']);
