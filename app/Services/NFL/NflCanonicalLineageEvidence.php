<?php

namespace App\Services\NFL;

use Illuminate\Support\Str;
use RuntimeException;
use stdClass;

/** Content inspection only. Callers must separately admit and fence the registered artifact and training run. */
final class NflCanonicalLineageEvidence
{
    private const MAX_JSON = 65536;

    private const MAX_CSV = 67108864;

    private const MAX_LINE = 65536;

    public function inspect(string $runDirectory): array
    {
        $manifestBytes = $this->bytes($runDirectory.'/manifest.json', self::MAX_JSON);
        $manifest = $this->decode($manifestBytes);
        foreach (['artifact_id', 'model_run_id'] as $field) {
            if (! Str::isUuid($manifest->{$field} ?? '')) {
                throw new RuntimeException('NFL lineage requires valid artifact and model-run identities.');
            }
        }
        if (($manifest->execution_format ?? null) !== 'picksports-nfl-tabular-numeric-v1'
            || ($manifest->feature_schema_version ?? null) !== 'nfl-pregame-ml-v3') {
            throw new RuntimeException('NFL lineage requires the supported numeric schema contract.');
        }
        $schemaBytes = $this->bytes($runDirectory.'/feature_schema.json', self::MAX_JSON);
        $schema = $this->decode($schemaBytes);
        $descriptor = $manifest->artifacts->{'feature_schema.json'} ?? null;
        if (! $descriptor instanceof stdClass || ($descriptor->bytes ?? null) !== strlen($schemaBytes)
            || ($descriptor->sha256 ?? null) !== hash('sha256', $schemaBytes)
            || ($schema->schema_version ?? null) !== $manifest->feature_schema_version
            || ! ($schema->features ?? null) instanceof stdClass || ! ($schema->targets ?? null) instanceof stdClass
            || ! ($schema->dataset ?? null) instanceof stdClass || ! ($schema->training ?? null) instanceof stdClass) {
            throw new RuntimeException('NFL lineage schema bytes or sections differ from the verified manifest.');
        }
        $schemaHash = $this->jsonHash($schema);
        $ordered = array_keys(get_object_vars($schema->features));
        if (($manifest->feature_schema_hash ?? null) !== $schemaHash
            || ($manifest->ordered_feature_hash ?? null) !== $this->jsonHash($ordered)) {
            // Do not silently substitute PHP formatting for an unsupported Python JSON representation.
            throw new RuntimeException('NFL lineage schema semantic hash or feature order differs.');
        }
        $dataset = dirname(rtrim($runDirectory, '/')).'/dataset/training-data.csv';
        if (! is_file($dataset) || is_link($dataset) || ! is_int($size = filesize($dataset)) || $size < 1 || $size > self::MAX_CSV
            || ! is_string($expected = $manifest->dataset_hash ?? null) || preg_match('/\A[a-f0-9]{64}\z/D', $expected) !== 1
            || ! hash_equals($expected, NflTabularFiles::hash($dataset, $size))) {
            throw new RuntimeException('NFL lineage exact CSV bytes are absent or changed.');
        }
        $required = $schema->dataset->required_provenance_columns ?? null;
        if (! is_array($required) || ! array_is_list($required)) {
            throw new RuntimeException('NFL lineage requires declared CSV provenance columns.');
        }
        $required = array_unique([...$required, 'snapshot_run_id', 'game_id', 'season', ...$ordered, ...array_values(get_object_vars($schema->targets))]);
        $handle = fopen($dataset, 'rb');
        if ($handle === false) {
            throw new RuntimeException('NFL lineage CSV cannot be opened.');
        }
        $count = 0;
        $seasons = $snapshots = $games = [];
        $digest = hash_init('sha256');
        try {
            $header = $this->record($handle);
            if ($header === null || count($header) > 1024 || count(array_unique($header)) !== count($header)
                || array_diff($required, $header) !== []) {
                throw new RuntimeException('NFL lineage CSV header is incomplete or ambiguous.');
            }
            $positions = array_flip($header);
            while (($record = $this->record($handle)) !== null) {
                if (++$count > 100000 || count($record) !== count($header)) {
                    throw new RuntimeException('NFL lineage CSV row or column budget differs.');
                }
                $uuid = strtolower($record[$positions['snapshot_run_id']]);
                $game = filter_var($record[$positions['game_id']], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $season = filter_var($record[$positions['season']], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1900, 'max_range' => 2200]]);
                if (! Str::isUuid($uuid) || $game === false || $season === false || isset($snapshots[$uuid]) || isset($games[$game])) {
                    throw new RuntimeException('NFL lineage CSV source identity is invalid or duplicated.');
                }
                $snapshots[$uuid] = $games[$game] = true;
                $seasons[$season] = ($seasons[$season] ?? 0) + 1;
                hash_update($digest, json_encode([$uuid, $game, $season], JSON_THROW_ON_ERROR)."\n");
            }
        } finally {
            fclose($handle);
        }
        ksort($seasons, SORT_NUMERIC);
        $refit = $manifest->deployment_refit ?? null;
        if (! $refit instanceof stdClass || $count < 1 || ($refit->row_count ?? null) !== $count
            || ($refit->seasons ?? null) !== array_keys($seasons)
            || ! ($refit->rows_by_season ?? null) instanceof stdClass
            || $this->jsonHash($refit->rows_by_season) !== $this->jsonHash((object) $seasons)
            || ! hash_equals($expected, NflTabularFiles::hash($dataset, $size))) {
            throw new RuntimeException('NFL lineage CSV partition counts differ from the frozen deployment refit.');
        }

        return ['artifact_id' => $manifest->artifact_id, 'model_run_id' => $manifest->model_run_id,
            'source_hash' => $manifest->source_hash ?? null, 'config_hash' => $manifest->config_hash ?? null,
            'manifest_sha256' => hash('sha256', $manifestBytes), 'schema_file_sha256' => hash('sha256', $schemaBytes),
            'schema_hash' => $schemaHash, 'schema_version' => $manifest->feature_schema_version,
            'ordered_features' => $ordered, 'ordered_feature_hash' => $manifest->ordered_feature_hash,
            'schema_definition' => $schema, 'dataset_path' => $dataset, 'dataset_sha256' => $expected,
            'dataset_bytes' => $size, 'row_count' => $count, 'seasons' => array_keys($seasons), 'rows_by_season' => $seasons,
            'source_table' => 'prediction_feature_snapshots', 'source_max_id' => null,
            'source_identifier_kind' => 'snapshot_run_uuid_and_game', 'source_identifier_digest' => hash_final($digest),
            'historical_availability_attested' => false];
    }

    private function bytes(string $path, int $maximum): string
    {
        if (! is_file($path) || is_link($path) || ! is_int($size = filesize($path)) || $size < 1 || $size > $maximum) {
            throw new RuntimeException('NFL lineage JSON exceeds its regular-file contract.');
        }
        $bytes = file_get_contents($path, length: $maximum + 1);
        if (! is_string($bytes) || strlen($bytes) !== $size) {
            throw new RuntimeException('NFL lineage JSON changed while reading.');
        }

        return $bytes;
    }

    private function decode(string $bytes): stdClass
    {
        NflTabularJsonBudget::inspect($bytes, self::MAX_JSON, 10000, 24);
        $value = json_decode($bytes, false, 24, JSON_THROW_ON_ERROR);
        if (! $value instanceof stdClass) {
            throw new RuntimeException('NFL lineage JSON must be a map.');
        }

        return $value;
    }

    private function jsonHash(mixed $value): string
    {
        $sort = function (mixed $item) use (&$sort): mixed {
            if ($item instanceof stdClass) {
                $properties = get_object_vars($item);
                ksort($properties, SORT_STRING);

                return (object) array_map($sort, $properties);
            }
            if (is_array($item)) {
                return array_map($sort, $item);
            }
            if (is_float($item) && ! is_finite($item)) {
                throw new RuntimeException('NFL lineage JSON numbers must be finite.');
            }

            return $item;
        };

        return hash('sha256', json_encode($sort($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** This numeric export contract requires bounded single-physical-line CSV records. */
    private function record($handle): ?array
    {
        $line = fgets($handle, self::MAX_LINE + 2);
        if ($line === false) {
            if (! feof($handle)) {
                throw new RuntimeException('NFL lineage CSV read failed.');
            }

            return null;
        }
        if (strlen($line) > self::MAX_LINE || (! str_ends_with($line, "\n") && ! feof($handle))) {
            throw new RuntimeException('NFL lineage CSV record exceeds its physical-line budget.');
        }

        return str_getcsv(rtrim($line, "\r\n"), ',', '"', '');
    }
}
