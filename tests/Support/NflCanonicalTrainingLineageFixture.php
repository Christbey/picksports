<?php

namespace Tests\Support;

use App\Models\ModelArtifact;
use App\Models\ModelRun;
use App\Services\ML\ModelArtifactRegistry;
use App\Services\ML\RemoteTrainingPreparation;
use App\Services\NFL\NflTabularModelBundle;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use Symfony\Component\Yaml\Yaml;

/** Inert bundle transport with real SQL and filesystem archive coordination. */
trait NflCanonicalTrainingLineageFixture
{
    protected function setUpCanonicalTrainingLineageFixture(): void
    {
        Storage::fake('lineage-archive');
        Storage::fake('lineage-cache');
        foreach (['lineage-archive', 'lineage-cache'] as $name) {
            $root = Storage::disk($name)->path('');
            chmod($root, 0700);
            config(['filesystems.disks.'.$name => ['driver' => 'local', 'root' => $root, 'visibility' => 'private']]);
        }
        config(['ml.storage.disk' => 'lineage-archive', 'ml.storage.cache_disk' => 'lineage-cache', 'ml.storage.prefix' => 'synthetic-lineage']);
        $this->root = sys_get_temp_dir().'/nfl-registration-control-'.Str::uuid();
        mkdir($this->root, 0700);
        mkdir($this->root.'/run', 0700);
        mkdir($this->root.'/dataset', 0700);
        $schema = Yaml::parseFile(config('nfl_ml.weekly_training.schema_path'), Yaml::PARSE_OBJECT_FOR_MAP);
        $schemaBytes = json_encode($schema, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        file_put_contents($this->root.'/run/feature_schema.json', $schemaBytes);
        $configHash = hash('sha256', 'synthetic registration configuration');
        $pythonRun = (string) Str::uuid();
        $this->training = ModelRun::query()->create([
            'id' => (string) Str::uuid(), 'sport' => 'nfl', 'run_type' => 'training', 'status' => 'completed',
            'model_version' => 'nfl-tabular-v3', 'feature_version' => 'nfl-pregame-ml-v3', 'blend_version' => 'baseline-anchored-v2',
            'config_hash' => $configHash, 'code_version' => 'synthetic-registration-control',
            'parameters' => ['feature_schema_hash' => '75c2fdeb6940d7e3a6fd7da83ba536d47fec78a8fb129d971913874f98a9eab0'],
            'metadata' => ['python_model_run_id' => $pythonRun], 'started_at' => now()->subMinute(), 'completed_at' => now(),
        ]);
        $header = array_values(array_unique([...$schema->dataset->required_provenance_columns,
            ...array_keys(get_object_vars($schema->features)), ...array_values(get_object_vars($schema->targets))]));
        $file = fopen($this->root.'/dataset/training-data.csv', 'xb');
        fputcsv($file, $header, ',', '"', '');
        $fixtureSeasons = $this->lineageFixtureSeasons ?? [2024, 2025];
        foreach ($fixtureSeasons as $index => $season) {
            $row = array_fill_keys($header, 0);
            $row = [...$row, 'snapshot_run_id' => (string) Str::uuid(), 'model_run_id' => $this->training->id,
                'config_hash' => $configHash, 'code_version' => 'synthetic', 'game_id' => $index + 11,
                'season' => $season, 'game_start_at' => $season.'-10-01T18:00:00Z',
                'features_available_at' => $season.'-10-01T17:00:00Z', 'pregame_safe' => 1,
                'availability_status' => 'observed_pregame', 'historical_profile' => 'full-historical',
                'feature_version' => 'nfl-pregame-ml-v3', 'feature_hash' => hash('sha256', 'synthetic features'.$index),
                'target_hash' => hash('sha256', 'synthetic targets'.$index)];
            fputcsv($file, array_map(fn ($name) => $row[$name], $header), ',', '"', '');
        }
        fclose($file);
        file_put_contents($this->root.'/owned.zip', 'Synthetic inert transport; not a trained model bundle.');
        $dataset = $this->root.'/dataset/training-data.csv';
        $this->artifact = ModelArtifact::query()->create([
            'id' => (string) Str::uuid(), 'training_run_id' => $this->training->id, 'sport' => 'nfl',
            'market_type' => 'multi_market', 'model_type' => 'nfl_tabular_bundle', 'model_version' => 'nfl-tabular-v3',
            'feature_version' => 'nfl-pregame-ml-v3', 'dataset_hash' => hash_file('sha256', $dataset),
            'artifact_path' => $this->root.'/owned.zip', 'artifact_hash' => hash_file('sha256', $this->root.'/owned.zip'),
            'artifact_size' => filesize($this->root.'/owned.zip'), 'artifact_content_type' => 'application/zip',
            'status' => 'promotion_eligible', 'promoted_at' => null, 'evaluation_report_hash' => hash('sha256', 'synthetic evaluation'),
        ]);
        $manifest = [
            'artifact_id' => $this->artifact->id, 'model_run_id' => $pythonRun, 'execution_format' => 'picksports-nfl-tabular-numeric-v1',
            'feature_schema_version' => 'nfl-pregame-ml-v3', 'config_hash' => $configHash,
            'source_hash' => app(RemoteTrainingPreparation::class)->sourceHash('nfl', config('nfl_ml.weekly_training.package_directory')),
            'feature_schema_hash' => '75c2fdeb6940d7e3a6fd7da83ba536d47fec78a8fb129d971913874f98a9eab0',
            'ordered_feature_hash' => '2663220a04300e742f7cc9e01e1af20556d3e78eeddbbb92bcf1429d01455dde',
            'dataset_hash' => $this->artifact->dataset_hash,
            'artifacts' => ['feature_schema.json' => ['bytes' => strlen($schemaBytes), 'sha256' => hash('sha256', $schemaBytes)]],
            'deployment_refit' => ['row_count' => count($fixtureSeasons), 'seasons' => $fixtureSeasons, 'rows_by_season' => (object) array_fill_keys($fixtureSeasons, 1)],
        ];
        file_put_contents($this->root.'/run/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        // Inert materialization/extraction seams isolate SQL/transport coordination; no native model execution is claimed.
        $registry = Mockery::mock(ModelArtifactRegistry::class);
        $registry->shouldReceive('materializeArtifact')->withArgs(fn ($artifact, $persist, $maximum) => $artifact->id === $this->artifact->id && $persist === false && $maximum === 205598720)
            ->andReturn($this->root.'/owned.zip');
        app()->instance(ModelArtifactRegistry::class, $registry);
        $bundle = Mockery::mock(NflTabularModelBundle::class);
        $bundle->shouldReceive('extractAndVerify')->andReturn($this->root.'/run');
        app()->instance(NflTabularModelBundle::class, $bundle);
    }

    protected function tearDownCanonicalTrainingLineageFixture(): void
    {
        foreach (['run/manifest.json', 'run/feature_schema.json', 'dataset/training-data.csv', 'owned.zip'] as $name) {
            if (is_file($this->root.'/'.$name)) {
                unlink($this->root.'/'.$name);
            }
        }
        rmdir($this->root.'/run');
        rmdir($this->root.'/dataset');
        rmdir($this->root);
    }
}
