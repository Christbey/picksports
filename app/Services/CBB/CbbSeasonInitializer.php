<?php

namespace App\Services\CBB;

use App\Exceptions\EloAdmissionRefused;
use App\Models\CBB\EloRating;
use App\Models\CBB\Team;
use App\Models\ModelRun;
use App\Services\Predictions\ModelRunRecorder;
use App\Services\Predictions\PredictionPersistenceChecks;
use App\Services\Sports\Elo\EloAdmissionMode;
use App\Services\Sports\Elo\EloLegacyPersistence;
use App\Services\Sports\Elo\EloPersistenceBatch;
use App\Support\BasketballSeason;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use PDO;

class CbbSeasonInitializer
{
    private const MAXIMUM_TEAMS = 1000;

    public function initialize(int $season): int
    {
        if ($season !== BasketballSeason::forDate()) {
            return 0;
        }
        $connection = (new Team)->getConnection();
        $pdo = $connection->getPdo();
        if ($connection->transactionLevel() !== 0 || $pdo->inTransaction()) {
            throw new EloAdmissionRefused('cbb_initialization_requires_standalone_owner', [], []);
        }
        foreach ([new EloRating, new ModelRun] as $model) {
            if ($model->getConnection() !== $connection || $model->getConnection()->getPdo() !== $pdo) {
                throw new EloAdmissionRefused('cbb_initialization_owner_changed', [], []);
            }
        }

        return Cache::lock('cbb-season-initialization:'.$season, 300)->block(10, function () use ($season, $connection, $pdo): int {
            if ($connection->getRawPdo() !== $pdo || $connection->transactionLevel() !== 0 || $pdo->inTransaction()) {
                throw new EloAdmissionRefused('cbb_initialization_owner_changed', [], []);
            }

            return $connection->transaction(function () use ($season, $connection, $pdo): int {
                // Admission owns the durable sport gate before any Team/history locks.
                if (app(EloAdmissionMode::class)->managed('cbb', $connection)) {
                    throw new EloAdmissionRefused('cbb_legacy_initialization_requires_reviewed_managed_admission', [], []);
                }
                if ($this->alreadyInitialized($season)) {
                    return 0;
                }
                $mean = (float) config('cbb.elo.default', 1500);
                $regression = max(0.0, min(1.0, (float) config('cbb.elo.offseason_regression_factor', 0.3)));
                $teams = Team::query()->orderBy('id')->lockForUpdate()->limit(self::MAXIMUM_TEAMS + 1)->get(['id', 'elo_rating']);
                if ($teams->count() > self::MAXIMUM_TEAMS) {
                    throw new EloAdmissionRefused('cbb_initialization_team_budget', ['teams' => $teams->count()], ['teams' => self::MAXIMUM_TEAMS]);
                }
                $batch = new EloPersistenceBatch($connection);
                $checks = new PredictionPersistenceChecks($connection, $pdo);
                $sources = [];
                foreach ($teams as $team) {
                    $selected = $this->priorSource($connection, (int) $team->id, $season - 1)->lockForUpdate()->first();
                    $sources[(int) $team->id] = $selected === null ? null : $this->sourceIdentity((array) $selected);
                    $prior = $selected?->elo_rating;
                    $baseline = is_numeric($prior) ? (float) $prior : $mean;
                    $batch->save($team, ['elo_rating' => round($baseline * (1 - $regression) + $mean * $regression)]);
                }
                app(ModelRunRecorder::class)->create(
                    sport: 'cbb', runType: 'season_initialization', modelVersion: 'cbb-season-v2',
                    featureVersion: 'core-v1', blendVersion: 'season-baseline-v1',
                    parameters: ['season' => $season, 'regression_factor' => $regression],
                    metadata: ['teams_initialized' => $teams->count(), 'new_team_baseline' => $mean],
                    status: 'completed', completedAt: now(), checks: $checks,
                );

                if (app(EloAdmissionMode::class)->managed('cbb', $connection)) {
                    throw new EloAdmissionRefused('cbb_initialization_mode_changed', [], []);
                }

                $checks->verify(1);
                $batch->verify();
                // No listener-triggering SQL follows the final source selection read.
                $this->verifySources($connection, $pdo, $season - 1, $sources);

                return $teams->count();
            });
        });
    }

    private function priorSource(Connection $connection, int $teamId, int $season): Builder
    {
        return $connection->table((new EloRating)->getTable())->useWritePdo()
            ->where('team_id', $teamId)->where('season', $season)
            ->orderByDesc('season')->orderByDesc('date')->orderByDesc('id')
            ->select(['id', 'team_id', 'season', 'date', 'elo_rating'])->limit(1);
    }

    private function sourceIdentity(array $source): array
    {
        $scalar = app(EloLegacyPersistence::class);

        return ['id' => $scalar->decimal($source['id']), 'team_id' => $scalar->decimal($source['team_id']),
            'season' => $scalar->decimal($source['season']), 'date' => $scalar->scalar('date', $source['date']),
            'elo_rating' => $scalar->decimal($source['elo_rating'])];
    }

    private function verifySources(Connection $connection, PDO $pdo, int $season, array $sources): void
    {
        foreach ($sources as $teamId => $expected) {
            if ($connection->getRawPdo() !== $pdo || $connection->transactionLevel() !== 1 || ! $pdo->inTransaction()) {
                throw new EloAdmissionRefused('cbb_initialization_owner_changed', [], []);
            }
            // Project only typed identity/date/decimal columns. A direct captured-PDO read cannot
            // dispatch a query listener that changes an earlier source after it was verified.
            $query = $this->priorSource($connection, $teamId, $season);
            $statement = $pdo->prepare($query->toSql());
            $statement->execute($connection->prepareBindings($query->getBindings()));
            $selected = $statement->fetch(PDO::FETCH_ASSOC);
            $statement->closeCursor();
            if (($selected === false ? null : $this->sourceIdentity($selected)) !== $expected) {
                throw new EloAdmissionRefused('cbb_initialization_prior_source_changed', [], []);
            }
        }
    }

    private function alreadyInitialized(int $season): bool
    {
        return EloRating::query()->where('season', $season)->exists()
            || ModelRun::query()->where('sport', 'cbb')->where('run_type', 'season_initialization')
                ->where('status', 'completed')->where('parameters->season', $season)->exists();
    }
}
