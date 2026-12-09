<?php

namespace App\Services\Predictions\Basketball;

use App\Application\Predictions\Data\EventInputSnapshotData;
use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\EventInputSnapshot;
use App\Services\CBB\Predictions\CbbFullModelReleaseDefinition;
use App\Services\NBA\Predictions\NbaFullModelReleaseDefinition;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Sports\Elo\EloFixedScale;
use App\Services\Sports\Elo\EloSqlClockPolicy;
use App\Services\WCBB\Predictions\WcbbFullModelReleaseDefinition;
use Carbon\CarbonImmutable;

/** New managed full-model captures only; never recover missing clocks from historical rows. */
final class EstablishedBasketballSnapshotClock
{
    public const CLOCK = 'established-basketball-snapshot-clock-v1';

    private const CONTRACTS = [
        'nba' => ['schema' => NbaFullModelReleaseDefinition::INPUT_SCHEMA_VERSION, 'source' => NbaFullModelReleaseDefinition::FORECAST_SOURCE],
        'cbb' => ['schema' => CbbFullModelReleaseDefinition::INPUT_SCHEMA_VERSION, 'source' => CbbFullModelReleaseDefinition::FORECAST_SOURCE],
        'wcbb' => ['schema' => WcbbFullModelReleaseDefinition::INPUT_SCHEMA_VERSION, 'source' => WcbbFullModelReleaseDefinition::FORECAST_SOURCE],
    ];

    public static function applies(EventInputSnapshotData $data, string $sport): bool
    {
        $contract = self::CONTRACTS[$sport] ?? null;

        return $contract !== null && $data->sqlClockToken !== null
            && $data->schemaVersion === $contract['schema']
            && data_get($data->inputs, 'established_model.version') === $contract['source'];
    }

    public function record(EventInputSnapshotData $data, string $sport): EventInputSnapshotData
    {
        $this->need(self::applies($data, $sport) && $data->cutoffAt !== null && $data->latestSourceAvailableAt !== null
            && $data->objectUri === null && ! array_key_exists('established_basketball_snapshot_clock', $data->inputs),
            'Established basketball managed capture requires original clocks and no existing clock envelope.');
        $evidence = data_get($data->metadata, 'elo_input_admission');
        $this->need(is_array($evidence), 'Established basketball managed capture requires its original admission.');
        $admitted = $this->instant($evidence['admitted_at_utc'] ?? null);
        $this->admission($data->inputs, $data->metadata, $data->capturedAt, $data->cutoffAt, $admitted, $sport);
        $this->need($data->pregameSafetyStatus === 'verified' && $data->latestSourceAvailableAt->lte($data->capturedAt)
            && $data->capturedAt->lt($data->cutoffAt), 'Established basketball managed capture clocks are not pregame-safe.');

        // Existing SQL predicates consume application-wall second carriers. Record the original
        // UTC6 facts separately before ORM serialization; never round the hash-bound instants.
        $captured = $data->capturedAt->setTimezone((string) config('app.timezone'));
        $cutoff = $data->cutoffAt->setTimezone((string) config('app.timezone'));
        $latest = $data->latestSourceAvailableAt->setTimezone((string) config('app.timezone'));
        $clock = ['version' => self::CLOCK, 'sport' => $sport, 'application_timezone' => config('app.timezone'),
            'sql_wall' => ['captured_at' => $captured->format('Y-m-d H:i:s'),
                'cutoff_at' => $cutoff->format('Y-m-d H:i:s'),
                'latest_source_available_at' => $latest->format('Y-m-d H:i:s')],
            'captured_at_utc' => $data->capturedAt->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'cutoff_at_utc' => $data->cutoffAt->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'latest_source_available_at_utc' => $data->latestSourceAvailableAt->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'elo_admitted_at_utc' => $evidence['admitted_at_utc']];

        return new EventInputSnapshotData($data->schemaVersion, [...$data->inputs, 'established_basketball_snapshot_clock' => $clock],
            $captured, $cutoff, $latest, $data->sourceTimestamps, $data->pregameSafetyStatus,
            $data->objectUri, $data->metadata, $data->sqlClockToken);
    }

    public function restore(EventInputSnapshot $snapshot): EventInputSnapshotData
    {
        $contract = self::CONTRACTS[$snapshot->sport] ?? null;
        $inputs = $snapshot->inlineInputs();
        $clock = data_get($inputs, 'established_basketball_snapshot_clock');
        $this->need($contract !== null && $snapshot->phase === 'pregame'
            && $snapshot->schema_version === $contract['schema']
            && $snapshot->object_uri === null && is_array($inputs)
            && data_get($inputs, 'established_model.version') === $contract['source']
            && is_array($clock) && ($clock['version'] ?? null) === self::CLOCK
            && ($clock['sport'] ?? null) === $snapshot->sport
            && ($clock['application_timezone'] ?? null) === config('app.timezone'),
            'Established basketball persisted managed full-model input requires its original UTC6 clock envelope.');
        $keys = array_keys($clock);
        sort($keys);
        $expected = ['version', 'sport', 'application_timezone', 'sql_wall', 'captured_at_utc', 'cutoff_at_utc',
            'latest_source_available_at_utc', 'elo_admitted_at_utc'];
        sort($expected);
        $this->need($keys === $expected, 'Established basketball persisted clock envelope fields differ.');
        $captured = $this->instant($clock['captured_at_utc']);
        $cutoff = $this->instant($clock['cutoff_at_utc']);
        $latest = $this->instant($clock['latest_source_available_at_utc']);
        $admitted = $this->instant($clock['elo_admitted_at_utc']);
        foreach (['captured_at' => $captured, 'cutoff_at' => $cutoff, 'latest_source_available_at' => $latest] as $key => $value) {
            $wall = $value->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s');
            $this->need($snapshot->getRawOriginal($key) === $wall && data_get($clock, 'sql_wall.'.$key) === $wall,
                'Established basketball stored snapshot wall clock differs from its original UTC6 fact.');
        }
        $this->need($snapshot->pregame_safety_status === 'verified' && $captured->lt($cutoff) && $latest->lte($captured),
            'Established basketball persisted snapshot chronology is not pregame-safe.');
        $metadata = (array) $snapshot->metadata;
        $provenance = $this->admission($inputs, $metadata, $captured, $cutoff, $admitted, $snapshot->sport);
        $timestamps = (array) $snapshot->source_timestamps;
        $hash = app(CanonicalPayloadHasher::class)->hash(['schema_version' => $snapshot->schema_version,
            'phase' => $snapshot->phase, 'inputs' => $inputs, 'source_timestamps' => $timestamps,
            'cutoff_at' => $cutoff, 'latest_source_available_at' => $latest, 'managed_input_provenance' => $provenance]);
        $this->need(hash_equals((string) $snapshot->content_hash, $hash),
            'Established basketball persisted snapshot content hash differs from its original frozen facts.');

        return new EventInputSnapshotData($snapshot->schema_version, $inputs, $captured, $cutoff, $latest,
            $timestamps, $snapshot->pregame_safety_status, $snapshot->object_uri, $metadata);
    }

    private function admission(array $inputs, array $metadata, CarbonImmutable $captured, CarbonImmutable $cutoff, CarbonImmutable $admitted, string $sport): array
    {
        $evidence = data_get($metadata, 'elo_input_admission');
        $this->need(is_array($evidence) && ($evidence['sport'] ?? null) === $sport
            && (int) data_get($inputs, 'event.game_id') > 0
            && (int) ($evidence['game_id'] ?? 0) === (int) data_get($inputs, 'event.game_id')
            && ($evidence['admitted_at_utc'] ?? null) === $admitted->format('Y-m-d\TH:i:s.u\Z')
            && ($evidence['cutoff_at_utc'] ?? null) === $cutoff->utc()->format('Y-m-d\TH:i:s.u\Z')
            && $admitted->lte($captured) && EloSqlClockPolicy::matchesPortablePolicy(data_get($metadata, 'elo_sql_clock_policy')),
            'Established basketball persisted snapshot admission differs from its original clock or game.');
        $ids = [];
        foreach (['home', 'away'] as $side) {
            $id = (int) data_get($inputs, $side.'.team_id');
            $ids[] = $id;
            $this->need($id > 0 && app(EloFixedScale::class)->rating(data_get($inputs, $side.'.elo')) === data_get($evidence, 'heads.'.$id.'.rating'),
                'Established basketball persisted snapshot Elo values differ from their admitted heads.');
        }
        $this->need(count(array_unique($ids)) === 2, 'Established basketball persisted snapshot participants differ.');
        unset($evidence['admitted_at_utc']);

        return ['version' => 'managed-snapshot-provenance-v1', 'elo_input_admission' => $evidence,
            'sql_clock_policy' => EloSqlClockPolicy::policy()];
    }

    private function instant(mixed $value): CarbonImmutable
    {
        $this->need(is_string($value) && preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z\z/D', $value) === 1,
            'Established basketball snapshot requires an original explicit UTC6 instant.');
        $instant = CarbonImmutable::parse($value, 'UTC');
        $this->need($instant->format('Y-m-d\TH:i:s.u\Z') === $value, 'Established basketball snapshot UTC6 instant is invalid.');

        return $instant;
    }

    private function need(bool $condition, string $reason): void
    {
        if (! $condition) {
            throw new PredictionLifecycleException($reason);
        }
    }
}
