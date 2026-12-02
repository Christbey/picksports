<?php

use App\Models\CalculationRelease;
use App\Models\CalculationReleaseComponent;
use App\Models\DatasetExportManifest;
use App\Models\FeatureSchema;
use App\Models\ModelArtifact;
use App\Services\Predictions\CalculationReleaseManager;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Predictions\ModelRunRecorder;
use Illuminate\Support\Str;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

it('returns the existing hybrid approval relations with unchanged synthetic evidence', function (): void {
    // Declarative fixture evidence only: no training, artifact loading or real model promotion.
    $featureVersion = 'synthetic-release-compatibility-v1';
    $datasetHash = str_repeat('b', 64);
    $run = app(ModelRunRecorder::class)->create(sport: 'nba', runType: 'training',
        modelVersion: 'synthetic-model-v1', featureVersion: $featureVersion,
        blendVersion: 'synthetic-blend-v1', status: 'completed', completedAt: now());
    $artifact = ModelArtifact::query()->create([
        'id' => (string) Str::uuid(), 'training_run_id' => $run->id, 'sport' => 'nba',
        'market_type' => 'win_probability', 'model_type' => 'platt_calibration',
        'model_version' => 'synthetic-model-v1', 'feature_version' => $featureVersion,
        'dataset_hash' => $datasetHash, 'artifact_path' => 'synthetic-unused-artifact.json',
        'artifact_hash' => str_repeat('c', 64), 'evaluation_report_hash' => str_repeat('d', 64),
        'status' => 'promoted',
    ]);
    FeatureSchema::create(['sport' => 'nba', 'version' => $featureVersion,
        'schema_hash' => app(CanonicalPayloadHasher::class)->hash([]), 'definition' => []]);
    DatasetExportManifest::factory()->create(['sport' => 'nba', 'dataset' => 'synthetic',
        'source_table' => 'nba_games', 'sha256' => $datasetHash]);
    $release = CalculationRelease::factory()->create(['sport' => 'nba', 'release_type' => 'hybrid', 'status' => 'draft']);
    $component = CalculationReleaseComponent::factory()->create(['calculation_release_id' => $release->id,
        'component_type' => 'model', 'model_artifact_id' => $artifact->id]);
    $beforeArtifact = $artifact->fresh()->getAttributes();
    $beforeComponent = $component->fresh()->getAttributes();

    $approved = app(CalculationReleaseManager::class)->approve($release, 'synthetic-owner', 'Synthetic hybrid compatibility only.');

    expect($approved->status)->toBe('approved')->and($approved->relationLoaded('components'))->toBeTrue()
        ->and($approved->components)->toHaveCount(1)
        ->and($approved->components->sole()->relationLoaded('modelArtifact'))->toBeTrue()
        ->and($approved->components->sole()->modelArtifact->id)->toBe($artifact->id)
        ->and($artifact->fresh()->getAttributes())->toBe($beforeArtifact)
        ->and($component->fresh()->getAttributes())->toBe($beforeComponent);
});
