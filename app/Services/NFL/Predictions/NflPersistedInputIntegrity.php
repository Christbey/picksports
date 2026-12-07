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
