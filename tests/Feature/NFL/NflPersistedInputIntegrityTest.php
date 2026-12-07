<?php

use App\Application\Predictions\Data\EventInputSnapshotData;
use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\EventInputSnapshot;
use App\Services\NFL\Predictions\NflCalculationReleaseDefinition;
use App\Services\NFL\Predictions\NflFrozenInputSnapshot;
use App\Services\NFL\Predictions\NflPersistedInputIntegrity;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Sports\Elo\EloFixedScale;
use App\Services\Sports\Elo\EloSqlClockPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

function persistedNflIntegrityFixture(array $inputs, bool $frozen = false, bool $managed = false): EventInputSnapshot
{
    $data = new EventInputSnapshotData(NflCalculationReleaseDefinition::INPUT_SCHEMA_VERSION, $inputs,
        CarbonImmutable::parse('2026-12-06T18:20:16.123456-06:00'),
        CarbonImmutable::parse('2026-12-07T19:15:00-06:00'),
        CarbonImmutable::parse('2026-12-06T18:10:16-06:00'), ['game' => '2026-12-06T18:10:16-06:00'], 'verified');
    $provenance = null;
    if ($managed) {
        $admission = ['sport' => 'nfl', 'game_id' => 19,
            'admitted_at_utc' => $data->capturedAt->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'cutoff_at_utc' => $data->cutoffAt->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'heads' => [1 => ['rating' => app(EloFixedScale::class)->rating(1500)],
                2 => ['rating' => app(EloFixedScale::class)->rating(1490)]]];
        $policy = EloSqlClockPolicy::policy();
        $data = new EventInputSnapshotData($data->schemaVersion,
            [...$data->inputs, 'event' => ['game_id' => 19], 'home' => ['team_id' => 1, 'elo' => 1500], 'away' => ['team_id' => 2, 'elo' => 1490]],
            $data->capturedAt, $data->cutoffAt, $data->latestSourceAvailableAt, $data->sourceTimestamps, 'verified',
            metadata: ['elo_input_admission' => $admission, 'elo_sql_clock_policy' => $policy]);
        unset($admission['admitted_at_utc']);
        $provenance = ['version' => 'managed-snapshot-provenance-v1', 'elo_input_admission' => $admission, 'sql_clock_policy' => $policy];
    }
    if ($frozen) {
        $data = app(NflFrozenInputSnapshot::class)->record($data);
    }
    $hash = app(CanonicalPayloadHasher::class)->hash(['schema_version' => $data->schemaVersion, 'phase' => 'pregame',
        'inputs' => $data->inputs, 'source_timestamps' => $data->sourceTimestamps,
        'cutoff_at' => $data->cutoffAt, 'latest_source_available_at' => $data->latestSourceAvailableAt,
        ...($provenance === null ? [] : ['managed_input_provenance' => $provenance])]);

    return EventInputSnapshot::factory()->create(['sport' => 'nfl', 'phase' => 'pregame', 'schema_version' => $data->schemaVersion,
        'inputs' => $data->inputs, 'source_timestamps' => $data->sourceTimestamps, 'content_hash' => $hash,
        'captured_at' => $data->capturedAt, 'cutoff_at' => $data->cutoffAt,
        'latest_source_available_at' => $data->latestSourceAvailableAt, 'object_uri' => null, 'metadata' => $data->metadata])->fresh();
}

it('admits persisted scalar and structural JSON round trips without changing evidence', function (bool $frozen) {
    $row = persistedNflIntegrityFixture(['negative_zero' => -0.0, 'fraction' => 0.12345678901234568,
        'tiny' => 1.0e-15, 'null' => null, 'boolean' => false, 'string' => '1.00',
        'list' => [1, 2], 'empty' => [], 'numeric_keys' => [7 => 'seven', 2 => 'two']], $frozen);
    $before = $row->getAttributes();
    app(NflPersistedInputIntegrity::class)->assert($row);
    expect($row->fresh()->getAttributes())->toBe($before);
})->with([false, true]);

it('refuses object to array canonicalization drift without rewriting the stored hash', function () {
    $row = persistedNflIntegrityFixture(['nested' => (object) ['z' => 1, 'a' => 2]]);
    $before = $row->getAttributes();
    expect(fn () => app(NflPersistedInputIntegrity::class)->assert($row))->toThrow(PredictionLifecycleException::class, 'integrity refused before calculation');
    expect($row->fresh()->getAttributes())->toBe($before);
});

it('refuses second precision clock drift without inventing a fractional instant', function () {
    $row = persistedNflIntegrityFixture(['safe' => 1]);
    // Synthetic raw corruption only: immutable production rows are never repaired.
    DB::table('event_input_snapshots')->where('id', $row->id)->update(['latest_source_available_at' => '2026-12-06 18:10:17']);
    $row->refresh();
    $before = $row->getAttributes();
    expect(fn () => app(NflPersistedInputIntegrity::class)->assert($row))->toThrow(PredictionLifecycleException::class);
    expect($row->fresh()->getAttributes())->toBe($before);
});

it('admits exact managed provenance with and without the original frozen clock', function (bool $frozen) {
    $row = persistedNflIntegrityFixture(['safe' => 1], $frozen, true);
    $before = $row->getAttributes();
    app(NflPersistedInputIntegrity::class)->assert($row);
    expect($row->fresh()->getAttributes())->toBe($before);
})->with([false, true]);
