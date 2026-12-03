<?php

namespace App\Services\NFL\Predictions;

use App\Application\Predictions\Data\EventInputSnapshotData;
use App\Models\EventInputSnapshot;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Sports\Elo\EloFixedScale;
use App\Services\Sports\Elo\EloSqlClockPolicy;
use Carbon\CarbonImmutable;
use RuntimeException;

/** New capture clocks only. Never augment historical rows or derive missing UTC6 facts from second-precision storage. */
final class NflFrozenInputSnapshot
{
    public const CLOCK = 'nfl-canonical-snapshot-clock-v1';

    public function record(EventInputSnapshotData $data): EventInputSnapshotData
    {
        if ($data->cutoffAt === null || $data->latestSourceAvailableAt === null || isset($data->inputs['nfl_snapshot_clock'])) {
            throw new RuntimeException('NFL managed capture requires complete original clocks and no existing clock overlay.');
        }

        // Legacy SQL predicates compare application wall clocks. Preserve the exact instant separately,
        // but never mix a UTC availability wall value with an application-zone capture wall value.
        $captured = $data->capturedAt->setTimezone((string) config('app.timezone'));
        $cutoff = $data->cutoffAt->setTimezone((string) config('app.timezone'));
        $latest = $data->latestSourceAvailableAt->setTimezone((string) config('app.timezone'));

        return new EventInputSnapshotData($data->schemaVersion, [...$data->inputs, 'nfl_snapshot_clock' => [
            'version' => self::CLOCK, 'application_timezone' => config('app.timezone'),
            'sql_wall' => ['captured_at' => $captured->format('Y-m-d H:i:s'),
                'cutoff_at' => $cutoff->format('Y-m-d H:i:s'),
                'latest_source_available_at' => $latest->format('Y-m-d H:i:s')], 'captured_at_utc' => $data->capturedAt->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'cutoff_at_utc' => $data->cutoffAt->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'latest_source_available_at_utc' => $data->latestSourceAvailableAt->utc()->format('Y-m-d\TH:i:s.u\Z')]],
            $captured, $cutoff, $latest, $data->sourceTimestamps,
            $data->pregameSafetyStatus, $data->objectUri, $data->metadata, $data->sqlClockToken);
    }

    public function restore(EventInputSnapshot $snapshot): EventInputSnapshotData
    {
        $inputs = $snapshot->inlineInputs();
        $clock = data_get($inputs, 'nfl_snapshot_clock');
        if ($snapshot->sport !== 'nfl' || $snapshot->phase !== 'pregame' || $snapshot->schema_version !== NflCalculationReleaseDefinition::INPUT_SCHEMA_VERSION
            || $snapshot->object_uri !== null || ! is_array($inputs) || ! is_array($clock) || ($clock['version'] ?? null) !== self::CLOCK || ($clock['application_timezone'] ?? null) !== config('app.timezone')) {
            throw new RuntimeException('NFL publication requires its original inline UTC6 snapshot clock contract.');
        }
        $captured = $this->instant($clock['captured_at_utc'] ?? null);
        $cutoff = $this->instant($clock['cutoff_at_utc'] ?? null);
        $latest = $this->instant($clock['latest_source_available_at_utc'] ?? null);
        foreach (['captured_at' => $captured, 'cutoff_at' => $cutoff, 'latest_source_available_at' => $latest] as $key => $value) {
            if ($snapshot->getRawOriginal($key) === null || $snapshot->getRawOriginal($key) !== data_get($clock, 'sql_wall.'.$key)) {
                throw new RuntimeException('NFL stored snapshot wall clock differs from its original UTC6 fact.');
            }
        }
        if ($snapshot->pregame_safety_status !== 'verified' || $captured->gte($cutoff) || $latest->gt($captured)) {
            throw new RuntimeException('NFL stored snapshot chronology is not pregame-safe.');
        }
        $provenance = null;
        $evidence = data_get($snapshot->metadata, 'elo_input_admission');
        if ($evidence !== null) {
            if (! is_array($evidence) || ($evidence['sport'] ?? null) !== 'nfl'
                || (int) ($evidence['game_id'] ?? 0) !== (int) data_get($inputs, 'event.game_id')
                || ! EloSqlClockPolicy::matchesPortablePolicy(data_get($snapshot->metadata, 'elo_sql_clock_policy'))
                || ! $this->instant($evidence['admitted_at_utc'] ?? null)->eq($captured)
                || ! $this->instant($evidence['cutoff_at_utc'] ?? null)->eq($cutoff)) {
                throw new RuntimeException('NFL stored snapshot managed provenance differs from its clock or game.');
            }
            foreach (['home', 'away'] as $side) {
                $id = (int) data_get($inputs, $side.'.team_id');
                if ($id < 1 || app(EloFixedScale::class)->rating(data_get($inputs, $side.'.elo')) !== data_get($evidence, 'heads.'.$id.'.rating')) {
                    throw new RuntimeException('NFL stored snapshot Elo values differ from their admitted heads.');
                }
            }
            unset($evidence['admitted_at_utc']);
            $provenance = ['version' => 'managed-snapshot-provenance-v1', 'elo_input_admission' => $evidence, 'sql_clock_policy' => EloSqlClockPolicy::policy()];
        }
        $timestamps = (array) $snapshot->source_timestamps;
        $hash = app(CanonicalPayloadHasher::class)->hash(['schema_version' => $snapshot->schema_version, 'phase' => $snapshot->phase,
            'inputs' => $inputs, 'source_timestamps' => $timestamps, 'cutoff_at' => $cutoff, 'latest_source_available_at' => $latest,
            ...($provenance === null ? [] : ['managed_input_provenance' => $provenance])]);
        if (! hash_equals((string) $snapshot->content_hash, $hash)) {
            throw new RuntimeException('NFL stored snapshot content hash does not match its exact frozen facts.');
        }

        return new EventInputSnapshotData($snapshot->schema_version, $inputs, $captured, $cutoff, $latest,
            $timestamps, $snapshot->pregame_safety_status, $snapshot->object_uri, (array) $snapshot->metadata);
    }

    private function instant(mixed $value): CarbonImmutable
    {
        if (! is_string($value) || preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z\z/D', $value) !== 1) {
            throw new RuntimeException('NFL snapshot requires an explicit recorded UTC6 instant.');
        }
        $time = CarbonImmutable::parse($value, 'UTC');
        if ($time->format('Y-m-d\TH:i:s.u\Z') !== $value) {
            throw new RuntimeException('NFL snapshot UTC6 instant is invalid.');
        }

        return $time;
    }
}
