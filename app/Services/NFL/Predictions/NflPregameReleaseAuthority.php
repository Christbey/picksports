<?php

namespace App\Services\NFL\Predictions;

use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Services\Predictions\PredictionPersistenceChecks;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use PDO;
use stdClass;

/** Shared lock order and publication fence. No method here activates a release or disables managed authority. */
final class NflPregameReleaseAuthority
{
    public const TABLE = 'nfl_pregame_release_authority';

    public function lock(Connection $connection): array
    {
        if (! in_array($connection->getDriverName(), ['mysql', 'sqlite'], true)
            || $connection->transactionLevel() < 1 || ! $connection->getPdo()->inTransaction()) {
            throw new PredictionLifecycleException('NFL release authority requires its supported owning transaction.');
        }
        $rows = $connection->table(self::TABLE)->useWritePdo()->orderBy('id')->limit(2)->lockForUpdate()->get()->map(fn ($row) => (array) $row)->all();
        if (count($rows) !== 1 || (int) $rows[0]['id'] !== 1 || ! in_array((string) $rows[0]['managed'], ['0', '1'], true)
            || ! ctype_digit((string) $rows[0]['generation'])
            || ((int) $rows[0]['managed'] === 0 && ((int) $rows[0]['generation'] !== 0 || $rows[0]['calculation_release_id'] !== null))
            || ((int) $rows[0]['managed'] === 1 && ((int) $rows[0]['generation'] < 1 || $rows[0]['calculation_release_id'] === null
                || $rows[0]['changed_at_utc'] === null || trim((string) $rows[0]['actor']) === '' || trim((string) $rows[0]['reason']) === ''))) {
            throw new PredictionLifecycleException('NFL release authority singleton is missing or inconsistent; automatic recreation is forbidden.');
        }

        return $rows[0];
    }

    public function assertOrdinaryTransition(array $authority): void
    {
        if ((int) $authority['managed'] !== 0) {
            throw new PredictionLifecycleException('Managed NFL lifecycle changes require the serialized activation or recovery coordinator.');
        }
    }

    public function guardContext(Connection $connection, PredictionPersistenceChecks $checks): void
    {
        $context = [$connection->getConfig(), $connection->getTablePrefix(), DB::getDefaultConnection(), config('app.timezone')];
        $checks->guardContext(function () use ($connection, $context): void {
            if (DB::connection($connection->getName()) !== $connection || $context !== [$connection->getConfig(), $connection->getTablePrefix(), DB::getDefaultConnection(), config('app.timezone')]) {
                throw new PredictionLifecycleException('NFL release authority SQL target or clock context changed.');
            }
        });
    }

    public function guardOrdinaryTransition(Connection $connection, PredictionPersistenceChecks $checks, array $authority): stdClass
    {
        $state = (object) ['complete' => false];
        $query = $connection->table(self::TABLE)->orderBy('id')->limit(2)->lockForUpdate();
        $sql = $query->toSql();
        $bindings = $connection->prepareBindings($query->getBindings());
        $checks->guardCommit(function (PDO $pdo) use ($state, $authority, $sql, $bindings): void {
            $statement = $pdo->prepare($sql);
            $statement->execute($bindings);
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
            if (! $state->complete || count($rows) !== 1 || $rows[0] != $authority) {
                throw new PredictionLifecycleException('NFL ordinary transition authority changed or committed before completion.');
            }
        });

        return $state;
    }

    /** Runs after the authority lock and before Event/Prediction locks. */
    public function admitPublication(Connection $connection, array $authority, int $releaseId, bool $alreadyPublished): void
    {
        $row = $this->readRelease($connection, $connection->getPdo(), $releaseId);
        $this->assertRelease($authority, $row, $alreadyPublished);
    }

    /** Register before any publication callback can attempt an early physical commit. */
    public function guardPublication(Connection $connection, PredictionPersistenceChecks $checks, array $authority,
        int $releaseId, int $predictionId, bool $alreadyPublished): stdClass
    {
        $state = (object) ['complete' => false, 'event_id' => null, 'event_start' => null, 'cutoff_utc' => null];
        $authorityQuery = $connection->table(self::TABLE)->orderBy('id')->limit(2)->lockForUpdate();
        $predictionQuery = $connection->table('predictions')->where('id', $predictionId)->limit(2)->lockForUpdate()
            ->select(['id', 'sport', 'phase', 'sport_event_id', 'calculation_run_id', 'publication_state']);
        $runQuery = $connection->table('calculation_runs')->join('predictions', 'predictions.calculation_run_id', '=', 'calculation_runs.id')
            ->where('predictions.id', $predictionId)->limit(2)->select('calculation_runs.calculation_release_id')->lockForUpdate();
        $eventQuery = $connection->table('sport_events')->join('predictions', 'predictions.sport_event_id', '=', 'sport_events.id')
            ->where('predictions.id', $predictionId)->limit(2)->select(['sport_events.id', 'sport_events.sport', 'sport_events.starts_at'])->lockForUpdate();
        $queries = [];
        foreach (['authority' => $authorityQuery, 'prediction' => $predictionQuery, 'run' => $runQuery, 'event' => $eventQuery,
            'release' => $this->releaseQuery($connection, $releaseId)] as $key => $query) {
            $queries[$key] = [$query->toSql(), $connection->prepareBindings($query->getBindings())];
        }
        $checks->guardCommit(function (PDO $pdo) use ($state, $queries, $authority, $releaseId, $alreadyPublished): void {
            if (! $state->complete) {
                throw new PredictionLifecycleException('NFL publication cohort cannot commit before admission is complete.');
            }
            $read = function (string $key) use ($pdo, $queries): array {
                $statement = $pdo->prepare($queries[$key][0]);
                $statement->execute($queries[$key][1]);

                return $statement->fetchAll(PDO::FETCH_ASSOC);
            };
            $current = $read('authority');
            $prediction = $read('prediction');
            $runs = $read('run');
            $events = $read('event');
            $releases = $read('release');
            if (count($current) !== 1 || $current[0] != $authority || count($prediction) !== 1 || count($runs) !== 1
                || count($events) !== 1 || count($releases) !== 1 || (int) $runs[0]['calculation_release_id'] !== $releaseId
                || $prediction[0]['sport'] !== 'nfl' || $prediction[0]['phase'] !== 'pregame'
                || $prediction[0]['publication_state'] !== 'published' || (int) $prediction[0]['sport_event_id'] !== $state->event_id
                || (int) $events[0]['id'] !== $state->event_id || $events[0]['sport'] !== 'nfl'
                || $events[0]['starts_at'] !== $state->event_start) {
                throw new PredictionLifecycleException('NFL publication authority or stored cohort changed at physical commit.');
            }
            $this->assertRelease($authority, $releases[0], $alreadyPublished);
            if (! $alreadyPublished && (! is_string($state->cutoff_utc) || CarbonImmutable::now('UTC')->gte(CarbonImmutable::parse($state->cutoff_utc, 'UTC')))) {
                throw new PredictionLifecycleException('NFL publication crossed its pregame cutoff at physical commit.');
            }
        });

        return $state;
    }

    private function readRelease(Connection $connection, PDO $pdo, int $id): array
    {
        $query = $this->releaseQuery($connection, $id);
        $statement = $pdo->prepare($query->toSql());
        $statement->execute($connection->prepareBindings($query->getBindings()));
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== 1) {
            throw new PredictionLifecycleException('NFL publication release is missing.');
        }

        return $rows[0];
    }

    private function releaseQuery(Connection $connection, int $id): Builder
    {
        $source = $connection->getDriverName() === 'mysql'
            ? "JSON_UNQUOTE(JSON_EXTRACT(configuration, '$.forecast.source'))" : "json_extract(configuration, '$.forecast.source')";

        return $connection->table('calculation_releases')->where('id', $id)->limit(2)->lockForUpdate()
            ->select(['id', 'sport', 'phase', 'status', 'calculator_name', 'semantic_version', 'effective_at_utc', 'approved_at_utc',
                'retired_at', 'retired_at_utc', 'invalidated_at', 'invalidated_at_utc'])->selectRaw("SUBSTR($source, 1, 128) AS forecast_source");
    }

    private function assertRelease(array $authority, array $release, bool $alreadyPublished): void
    {
        if ($release['sport'] !== 'nfl' || $release['phase'] !== 'pregame'
            || ! in_array($release['status'], ['approved', 'retired'], true)
            || $release['invalidated_at'] !== null || $release['invalidated_at_utc'] !== null) {
            throw new PredictionLifecycleException('NFL publication requires an admitted non-invalidated release.');
        }
        if ($alreadyPublished) {
            return; // Existing immutable publications retain their idempotent receipt wake-up path after retirement.
        }
        $managedDefinition = $release['calculator_name'] === NflTabularCanonicalForecast::CALCULATOR
            || preg_match('/\Av?1\.4(?:\.|\z)/iD', $release['semantic_version']) === 1
            || preg_match('/\Av?1\.5(?:\.|\z)/iD', $release['semantic_version']) === 1
            || $release['forecast_source'] === NflTabularCanonicalForecast::SOURCE;
        if ((int) $authority['managed'] === 0) {
            if ($managedDefinition) {
                throw new PredictionLifecycleException('NFL tabular and recovery publication requires explicit managed release authority.');
            }

            return;
        }
        $now = CarbonImmutable::now('UTC');
        if ((int) $authority['calculation_release_id'] !== (int) $release['id'] || $release['status'] !== 'approved'
            || $release['effective_at_utc'] === null || $release['approved_at_utc'] === null
            || ($release['retired_at'] !== null && $release['retired_at_utc'] === null)
            || CarbonImmutable::parse($release['effective_at_utc'], 'UTC')->gt($now)
            || CarbonImmutable::parse($release['approved_at_utc'], 'UTC')->gt($now)
            || ($release['retired_at_utc'] !== null && CarbonImmutable::parse($release['retired_at_utc'], 'UTC')->lte($now))) {
            throw new PredictionLifecycleException('NFL publication requires the current managed release and its open UTC approval window.');
        }
    }
}
