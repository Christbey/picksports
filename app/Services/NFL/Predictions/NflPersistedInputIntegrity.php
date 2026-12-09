<?php

namespace App\Services\NFL\Predictions;

use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\EventInputSnapshot;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Sports\Elo\EloSqlClockPolicy;

/** Admission only: never repair immutable evidence or reinterpret its stored hash. */
final class NflPersistedInputIntegrity
{
    public function assert(EventInputSnapshot $snapshot): void
    {
        if ($snapshot->sport !== 'nfl' || $snapshot->phase !== 'pregame') {
            throw new PredictionLifecycleException('NFL persisted snapshot identity refused.');
        }
        $inputs = $snapshot->inlineInputs();
        $storage = data_get($snapshot->metadata, 'nfl_json_storage');
        if ($storage !== null) {
            $keys = is_array($storage) ? array_keys($storage) : [];
            sort($keys);
            $expected = ['version', 'original_canonical_inputs_sha256', 'normalized_inputs_sha256', 'driver', 'storage_engine_version_sha256', 'code_revision', 'original_inputs_scope'];
            sort($expected);
            if ($keys !== $expected || $storage['version'] !== NflSnapshotJsonStorage::VERSION
                || $storage['original_inputs_scope'] !== 'builder_inputs_before_optional_clock_overlay'
                || ! in_array($storage['driver'], ['mysql', 'sqlite'], true)
                || $storage['normalized_inputs_sha256'] !== app(CanonicalPayloadHasher::class)->hash($inputs)
                || ! is_string($storage['original_canonical_inputs_sha256']) || ! preg_match('/\A[a-f0-9]{64}\z/D', $storage['original_canonical_inputs_sha256'])
                || ! is_string($storage['storage_engine_version_sha256']) || ! preg_match('/\A[a-f0-9]{64}\z/D', $storage['storage_engine_version_sha256'])
                || ($storage['code_revision'] !== null && (! is_string($storage['code_revision']) || ! preg_match('/\A[a-f0-9]{40}\z/D', $storage['code_revision'])))) {
                throw new PredictionLifecycleException('NFL native JSON capture provenance refused.');
            }
        }
        if (isset($inputs['nfl_snapshot_clock'])) {
            app(NflFrozenInputSnapshot::class)->restore($snapshot);

            return;
        }
        $provenance = null;
        $admission = data_get($snapshot->metadata, 'elo_input_admission');
        if ($admission !== null) {
            if (! is_array($admission) || ! EloSqlClockPolicy::matchesPortablePolicy(data_get($snapshot->metadata, 'elo_sql_clock_policy'))) {
                throw new PredictionLifecycleException('NFL persisted snapshot provenance refused.');
            }
            unset($admission['admitted_at_utc']);
            $provenance = ['version' => 'managed-snapshot-provenance-v1', 'elo_input_admission' => $admission,
                'sql_clock_policy' => EloSqlClockPolicy::policy()];
        }
        $hash = app(CanonicalPayloadHasher::class)->hash([
            'schema_version' => $snapshot->schema_version, 'phase' => $snapshot->phase,
            'inputs' => $inputs, 'source_timestamps' => $snapshot->source_timestamps,
            'cutoff_at' => $snapshot->cutoff_at, 'latest_source_available_at' => $snapshot->latest_source_available_at,
            ...($provenance === null ? [] : ['managed_input_provenance' => $provenance]),
        ]);
        if (! hash_equals((string) $snapshot->content_hash, $hash)) {
            throw new PredictionLifecycleException('NFL persisted snapshot integrity refused before calculation.');
        }
    }
}
