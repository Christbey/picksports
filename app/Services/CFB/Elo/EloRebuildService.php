<?php

namespace App\Services\CFB\Elo;

use App\Actions\CFB\CalculateElo;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\EloRating;
use App\Models\CFB\EloSeasonInitialization;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Support\CfbSeasonAffiliationResolver;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Builds an independent source replay; only explicit, checked activation replaces live history. */
class EloRebuildService
{
    private const MAX_CANDIDATE_BYTES = 33554432;

    private const HISTORY_COLUMNS = ['id', 'team_id', 'game_id', 'season', 'week', 'date', 'elo_rating',
        'elo_change', 'elo_before', 'model_version', 'result_fingerprint', 'season_type', 'rebuilt_at',
        'season_initialization_id', 'active_slot', 'created_at', 'updated_at', 'recorded_at_utc', 'receipt_hash'];

    private const INITIALIZATION_COLUMNS = ['id', 'team_id', 'season', 'model_version', 'prior_rating',
        'initial_rating', 'regression_factor', 'source_rating_id', 'active_slot', 'created_at', 'updated_at', 'recorded_at_utc', 'receipt_hash'];

    public function __construct(private CalculateElo $calculator, private CfbSeasonAffiliationResolver $affiliations) {}

    public function withExecutionProfile(CfbEloExecutionProfile $profile, ?array $currentReleaseExpectations = null): self
    {
        return new self($this->calculator->withExecutionProfile($profile, $currentReleaseExpectations), $this->affiliations);
    }

    private function resolvedCurrentService(): ?self
    {
        if ($this->calculator->hasExplicitExecutionProfile()) {
            return null;
        }
        $context = app(CfbEloContextResolver::class)->resolve();

        return $context === null ? null : $this->withExecutionProfile($context->profile, $context->expectation->toArray());
    }

    /** Detect upstream corrections even when the scheduler is scoped to the current season. */
    public function assertActiveHistoryCurrent(): void
    {
        if (($resolved = $this->resolvedCurrentService()) !== null) {
            $resolved->assertActiveHistoryCurrent();

            return;
        }
        $this->ownedSourceWorld(function (array $world): void {
            $this->assertActiveHistoryInWorld($world);
        });
    }

    private function assertActiveHistoryInWorld(array $world): void
    {
        $rows = EloRating::query()->orderBy('id')->lockForUpdate()->limit(10001)->get();
        $this->assertBoundedRows($rows->count(), 10000);
        $history = $rows->groupBy('game_id');
        if ($history->isEmpty()) {
            return;
        }
        $allGames = $this->calculator->sourceQuery()->orderBy('id')->lockForUpdate()->limit(10001)->get();
        $this->assertBoundedRows($allGames->count(), 10000);
        $this->calculator->bindSourceTeams($allGames, $world['teams']);
        $allGames = $allGames->keyBy('id');
        if ($allGames->keys()->map(fn ($id) => (int) $id)->all() !== $world['game_ids']) {
            throw new EloAdmissionRefused('cfb_rebuild_source_inventory_changed', [], []);
        }
        $teams = $world['teams'];
        $latest = [];
        foreach ($history as $gameId => $pair) {
            $game = $allGames->get($gameId);
            if (! $game || $pair->count() !== 2 || $pair->pluck('team_id')->unique()->count() !== 2
                || $pair->contains(fn ($row) => $row->result_fingerprint !== $this->calculator->fingerprint($game))) {
                throw new RuntimeException("CFB Elo source history changed or is incomplete at game {$gameId}; rebuild a candidate before calculating.");
            }
            foreach ($pair as $row) {
                $team = $teams->get($row->team_id);
                if (! $team || ! $this->affiliations->isFbs($team, (int) $game->season)) {
                    throw new RuntimeException('Active CFB Elo affiliation changed; rebuild required.');
                }
                $latest[$row->team_id] = max($latest[$row->team_id] ?? '', $this->calculator->orderKey($game));
            }
        }
        foreach ($allGames as $game) {
            if ($game->status !== 'STATUS_FINAL' || $history->has($game->id)) {
                continue;
            }
            $home = $teams->get($game->home_team_id);
            $away = $teams->get($game->away_team_id);
            if ($home && $away && $this->affiliations->isFbs($home, (int) $game->season)
                && $this->affiliations->isFbs($away, (int) $game->season)
                && ($this->calculator->orderKey($game) < ($latest[$home->id] ?? '')
                    || $this->calculator->orderKey($game) < ($latest[$away->id] ?? ''))) {
                throw new RuntimeException("Late-arriving CFB game {$game->id} requires a chronological candidate rebuild.");
            }
        }
    }

    /** Metrics reuse the actual release/cache/source owner; this does not create or activate history. */
    public function withMetricSources(\Closure $operation, ?\Closure $verifySources = null): mixed
    {
        if (($resolved = $this->resolvedCurrentService()) !== null) {
            return $resolved->withMetricSources($operation, $verifySources);
        }
        $profile = $this->calculator->executionProfile();
        if ($profile->modelVersion !== CalculateElo::MODEL_VERSION && ! $this->calculator->hasCurrentReleaseExpectation()) {
            throw new EloAdmissionRefused('cfb_metric_requires_current_release', [], []);
        }

        return $this->ownedSourceWorld(function (array $world) use ($operation, $profile, $verifySources): mixed {
            [$before, $games, $history] = $this->metricSourceState($world);
            if ($profile->modelVersion !== CalculateElo::MODEL_VERSION) {
                $this->calculator->requireLineageSources($games, $history->pluck('id')->map(fn ($id) => (int) $id)->all(), $world['teams']);
                $latest = [];
                foreach ($history as $row) {
                    $key = $this->calculator->orderKey($games->get($row->game_id));
                    if (! isset($latest[$row->team_id]) || $key > $latest[$row->team_id]['key']) {
                        $latest[$row->team_id] = ['key' => $key, 'rating' => (float) $row->elo_rating];
                    }
                }
                foreach ($world['teams'] as $team) {
                    $expected = $latest[$team->id]['rating'] ?? (float) config('cfb.elo.default_rating', 1500);
                    if ((float) $team->elo_rating !== $expected) {
                        throw new EloAdmissionRefused('cfb_metric_team_endpoint_disagrees_with_history', [], []);
                    }
                }
            } elseif ($history->contains(fn ($row) => $row->model_version === CfbEloExecutionProfile::prospectiveFinalRecovery()->modelVersion)) {
                throw new EloAdmissionRefused('cfb_metric_requires_current_release', [], []);
            }
            $result = $operation([...$world, 'profile' => $profile, 'history' => $history]);
            // The callback has finished; retain the digest, not two overlapping model cohorts.
            unset($games, $history);
            $afterWorld = app(CfbEloSourceFence::class)->lock($world['connection']);
            $afterWorld['connection'] = $world['connection'];
            if (! hash_equals($before, $this->metricSourceState($afterWorld)[0])) {
                throw new EloAdmissionRefused('cfb_metric_elo_sources_changed_during_write', [], []);
            }
            // These model reads can dispatch callbacks after the metric's own save.
            $verifySources?->__invoke();

            return $result;
        }, currentMutation: true);
    }

    /** Stream row encodings into a digest rather than allocate a second full JSON source world. */
    private function metricSourceState(array $world): array
    {
        $games = $this->calculator->sourceQuery()->orderBy('id')->lockForUpdate()->limit(10001)->get();
        $history = EloRating::query()->orderBy('id')->lockForUpdate()->limit(10001)->get();
        $initializations = EloSeasonInitialization::query()->orderBy('id')->lockForUpdate()->limit(20001)->get();
        $this->assertBoundedRows($games->count(), 10000);
        $this->assertBoundedRows($history->count(), 10000);
        $this->assertBoundedRows($initializations->count(), 20000);
        if ($games->pluck('id')->map(fn ($id) => (int) $id)->all() !== $world['game_ids']) {
            throw new EloAdmissionRefused('cfb_metric_source_inventory_changed', [], []);
        }
        $this->calculator->bindSourceTeams($games, $world['teams']);
        $hash = hash_init('sha256');
        $hasher = app(CanonicalPayloadHasher::class);
        foreach (['games' => $games, 'teams' => $world['teams'], 'history' => $history, 'initializations' => $initializations] as $kind => $rows) {
            hash_update($hash, $kind."\0");
            foreach ($rows as $row) {
                hash_update($hash, $hasher->encode($row->getAttributes())."\0");
                if ($kind === 'teams') {
                    foreach ($row->getRelation('seasonAffiliations') as $affiliation) {
                        hash_update($hash, $hasher->encode($affiliation->getAttributes())."\0");
                    }
                }
            }
        }

        return [hash_final($hash), $games->keyBy('id'), $history];
    }

    public function build(): array
    {
        if (($resolved = $this->resolvedCurrentService()) !== null) {
            return $resolved->build();
        }

        return $this->ownedSourceWorld(fn (array $world): array => $this->buildInWorld($world));
    }

    private function buildInWorld(array $world): array
    {
        [$payload, $comparison, $digest] = $this->projectWorld($world);
        $connection = $world['connection'];
        $payloadJson = json_encode($payload, JSON_THROW_ON_ERROR);
        $comparisonJson = json_encode($comparison, JSON_THROW_ON_ERROR);
        if (strlen($payloadJson) + strlen($comparisonJson) > self::MAX_CANDIDATE_BYTES) {
            throw new EloAdmissionRefused('cfb_rebuild_candidate_byte_budget', [], ['combined_json_bytes' => self::MAX_CANDIDATE_BYTES]);
        }
        $createdAt = now()->format($connection->getQueryGrammar()->getDateFormat());
        $id = $connection->table('cfb_elo_rebuilds')->insertGetId([
            'model_version' => $this->calculator->executionProfile()->modelVersion, 'status' => 'candidate', 'input_digest' => $digest,
            'payload' => $payloadJson, 'comparison' => $comparisonJson, 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        if (! is_int($id) || $id < 1) {
            throw new EloAdmissionRefused('cfb_rebuild_candidate_create_identity_invalid', [], []);
        }
        $stored = $this->storedCandidate($connection, $id);
        $hasher = app(CanonicalPayloadHasher::class);
        if ($stored === null || $stored->status !== 'candidate' || $stored->model_version !== $this->calculator->executionProfile()->modelVersion
            || $stored->input_digest !== $digest || $stored->created_at !== $createdAt || $stored->updated_at !== $createdAt
            || $hasher->hash(json_decode($stored->payload, true, 64, JSON_THROW_ON_ERROR)) !== $hasher->hash(json_decode($payloadJson, true, 64, JSON_THROW_ON_ERROR))
            || $hasher->hash(json_decode($stored->comparison, true, 64, JSON_THROW_ON_ERROR)) !== $hasher->hash(json_decode($comparisonJson, true, 64, JSON_THROW_ON_ERROR))) {
            throw new EloAdmissionRefused('cfb_rebuild_candidate_create_acknowledgement_failed', [], []);
        }

        return ['id' => $id, 'input_digest' => $digest, ...$comparison];
    }

    /** Deterministic source arithmetic only: no storage writes, receipt time, provider or scientific work. */
    private function projectWorld(array $world): array
    {
        [$games, $teams, $eligibility, $digest] = $this->inputs($world);
        $ratings = [];
        $seasons = [];
        $initializations = [];
        $rows = [];
        $excluded = [];
        $default = (float) config('cfb.elo.default_rating', 1500);
        $factor = (float) config('cfb.elo.offseason_regression_factor', .3);
        foreach ($games as $game) {
            if (! ($eligibility[$game->season][$game->home_team_id] ?? false)
                || ! ($eligibility[$game->season][$game->away_team_id] ?? false)) {
                $excluded[] = $game->id;

                continue;
            }
            $this->calculator->validateResult($game);
            foreach ([$game->home_team_id, $game->away_team_id] as $teamId) {
                if (($seasons[$teamId] ?? null) !== $game->season) {
                    $prior = ($seasons[$teamId] ?? null) === $game->season - 1 ? $ratings[$teamId] : $default;
                    $ratings[$teamId] = round($prior * (1 - $factor) + $default * $factor);
                    $seasons[$teamId] = $game->season;
                    $initializations[$game->season.':'.$teamId] = [
                        'team_id' => $teamId, 'season' => $game->season,
                        'model_version' => $this->calculator->executionProfile()->modelVersion, 'prior_rating' => $prior,
                        'initial_rating' => $ratings[$teamId], 'regression_factor' => $factor,
                    ];
                }
            }
            $result = $this->calculator->calculateFromRatings($game, $ratings[$game->home_team_id], $ratings[$game->away_team_id]);
            foreach (['home' => $game->home_team_id, 'away' => $game->away_team_id] as $side => $teamId) {
                $rows[] = [
                    'team_id' => $teamId, 'game_id' => $game->id, 'season' => $game->season,
                    'week' => $game->week, 'season_type' => $game->season_type,
                    'date' => $game->game_date->format('Y-m-d'),
                    'elo_before' => $ratings[$teamId], 'elo_rating' => $result[$side.'_new_elo'],
                    'elo_change' => $result[$side.'_change'], 'model_version' => $this->calculator->executionProfile()->modelVersion,
                    'result_fingerprint' => $this->calculator->fingerprint($game),
                ];
                $ratings[$teamId] = $result[$side.'_new_elo'];
            }
        }
        $differences = [];
        foreach ($ratings as $id => $rating) {
            $differences[] = ['team_id' => $id, 'team' => $teams[$id]->school,
                'stored' => (float) $teams[$id]->elo_rating, 'candidate' => $rating,
                'difference' => round($rating - (float) $teams[$id]->elo_rating, 2)];
        }
        usort($differences, fn ($a, $b) => abs($b['difference']) <=> abs($a['difference']));
        $payload = ['ratings' => $ratings, 'rows' => $rows, 'initializations' => array_values($initializations),
            'excluded_games' => $excluded, 'source_seasons' => $games->pluck('season')->unique()->values()->all(),
            'initialization_policy' => 'Configured default at first available season; configured regression from immediately preceding season thereafter',
            'retrospective' => true, 'elo_config' => $this->calculator->eloConfiguration()];
        $this->validatePayload($payload);
        $comparison = ['games' => count($rows) / 2, 'teams' => count($ratings), 'excluded_games' => count($excluded),
            'integrity_validated' => true, 'accuracy_validated' => false, 'differences' => $differences];

        return [$payload, $comparison, $digest];
    }

    public function activate(int $id): array
    {
        if (($resolved = $this->resolvedCurrentService()) !== null) {
            return $resolved->activate($id);
        }

        return $this->ownedSourceWorld(function (array $world) use ($id): array {
            $connection = $world['connection'];
            $pdo = $connection->getPdo();
            $candidate = $this->storedCandidate($connection, $id);
            if (! $candidate || $candidate->status !== 'candidate' || $candidate->model_version !== $this->calculator->executionProfile()->modelVersion) {
                throw new RuntimeException('Rebuild is missing, already activated, or uses another model version.');
            }
            $lockedTeams = $world['teams'];
            [$expectedPayload, $expectedComparison, $digest] = $this->projectWorld($world);
            if (! hash_equals($candidate->input_digest, $digest)) {
                throw new RuntimeException('Source results, affiliations, or Elo configuration changed; build a fresh candidate.');
            }
            try {
                $payload = json_decode($candidate->payload, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
                $comparison = json_decode($candidate->comparison, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            } catch (\JsonException) {
                throw new EloAdmissionRefused('cfb_rebuild_candidate_payload_invalid', [], []);
            }
            $hasher = app(CanonicalPayloadHasher::class);
            // Match the original JSON wire's numeric semantics while ignoring SQL JSON key order.
            $expectedPayload = json_decode(json_encode($expectedPayload, JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR);
            $expectedComparison = json_decode(json_encode($expectedComparison, JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR);
            if (! is_array($payload) || ! is_array($comparison)
                || $hasher->hash($payload) !== $hasher->hash($expectedPayload)
                || $hasher->hash($comparison) !== $hasher->hash($expectedComparison)) {
                throw new EloAdmissionRefused('cfb_rebuild_candidate_plan_changed', [], []);
            }
            unset($expectedPayload, $expectedComparison);
            $this->validatePayload($payload);
            if (empty($payload['rows'])) {
                throw new RuntimeException('An empty Elo candidate cannot be activated.');
            }
            // Resetting omitted teams remains part of this explicit full-history activation.
            $batch = new CfbEloPersistenceBatch($connection);
            $oldHistory = $connection->table('cfb_elo_ratings')->where('active_slot', 1)
                ->orderBy('id')->lockForUpdate()->limit(10001)->get(self::HISTORY_COLUMNS);
            $oldInitializations = $connection->table('cfb_elo_season_initializations')->where('active_slot', 1)
                ->orderBy('id')->lockForUpdate()->limit(20001)->get(self::INITIALIZATION_COLUMNS);
            $activeCandidateIds = $connection->table('cfb_elo_rebuilds')->where('status', 'active')
                ->orderBy('id')->lockForUpdate()->limit(2)->pluck('id');
            if ($activeCandidateIds->count() > 1) {
                throw new EloAdmissionRefused('cfb_multiple_active_candidates_require_review', [], []);
            }
            $previousCandidate = $activeCandidateIds->isEmpty() ? null : $this->storedCandidate($connection, (int) $activeCandidateIds->first());
            if ($oldHistory->count() > 10000 || $oldInitializations->count() > 20000
                || $connection->table('cfb_elo_ratings')->where('active_slot', 1)->update(['active_slot' => null]) !== $oldHistory->count()
                || $connection->table('cfb_elo_season_initializations')->where('active_slot', 1)->update(['active_slot' => null]) !== $oldInitializations->count()) {
                throw new EloAdmissionRefused('cfb_rebuild_archive_acknowledgement_failed', [], []);
            }
            $initializationIds = [];
            foreach ($payload['initializations'] as $initialization) {
                $initializationIds[$initialization['season'].':'.$initialization['team_id']] = $batch->create(EloSeasonInitialization::class, $this->calculator->receipts()->initialization([
                    ...$initialization, 'active_slot' => 1, 'created_at' => now(), 'updated_at' => now(),
                ]))->getKey();
            }
            $newHistoryIds = [];
            foreach ($payload['rows'] as $row) {
                $newHistoryIds[] = (int) $batch->create(EloRating::class, $this->calculator->receipts()->history([...$row, 'active_slot' => 1, 'rebuilt_at' => now(),
                    'season_initialization_id' => $initializationIds[$row['season'].':'.$row['team_id']]]))->getKey();
            }
            $knownTeamIds = $lockedTeams->pluck('id')->map(fn ($id) => (int) $id)->all();
            if (array_diff(array_map('intval', array_keys($payload['ratings'])), $knownTeamIds) !== []) {
                throw new EloAdmissionRefused('cfb_rebuild_team_identity_changed', [], []);
            }
            foreach ($lockedTeams as $team) {
                $batch->save($team, ['elo_rating' => $payload['ratings'][$team->id] ?? (float) config('cfb.elo.default_rating', 1500)]);
            }
            $transitionedAt = now()->format($connection->getQueryGrammar()->getDateFormat());
            if ($connection->table('cfb_elo_rebuilds')->where('status', 'active')
                ->update(['status' => 'superseded', 'updated_at' => $transitionedAt]) !== $activeCandidateIds->count()
                || $connection->table('cfb_elo_rebuilds')->where('id', $id)->where('status', 'candidate')
                    ->update(['status' => 'active', 'updated_at' => $transitionedAt]) !== 1
                || DB::connection() !== $connection || $connection->getPdo() !== $pdo) {
                throw new EloAdmissionRefused('cfb_rebuild_activation_acknowledgement_failed', [], []);
            }

            foreach (['cfb_elo_ratings' => $newHistoryIds, 'cfb_elo_season_initializations' => array_values($initializationIds)] as $table => $expectedIds) {
                $expectedIds = array_map('intval', $expectedIds);
                sort($expectedIds);
                $currentIds = $connection->table($table)->where('active_slot', 1)->orderBy('id')
                    ->lockForUpdate()->limit(10001)->pluck('id')->map(fn ($value) => (int) $value)->all();
                if ($currentIds !== $expectedIds) {
                    throw new EloAdmissionRefused('cfb_rebuild_active_row_cohort_changed', [], []);
                }
            }
            $this->assertRetiredRows($connection, 'cfb_elo_ratings', $oldHistory, self::HISTORY_COLUMNS);
            $this->assertRetiredRows($connection, 'cfb_elo_season_initializations', $oldInitializations, self::INITIALIZATION_COLUMNS);
            $this->assertCandidateTransition($connection, $candidate, 'active', $transitionedAt);
            if ($previousCandidate !== null) {
                $this->assertCandidateTransition($connection, $previousCandidate, 'superseded', $transitionedAt);
            }
            $activeNow = $connection->table('cfb_elo_rebuilds')->where('status', 'active')->orderBy('id')->lockForUpdate()->limit(2)->pluck('id');
            if ($activeNow->map(fn ($value) => (int) $value)->all() !== [$id]) {
                throw new EloAdmissionRefused('cfb_rebuild_active_candidate_cohort_changed', [], []);
            }
            $batch->verify();

            return ['id' => $id, 'status' => 'active', 'games' => count($payload['rows']) / 2,
                'teams' => count($payload['ratings']), 'historical_rows_preserved' => true];
        }, currentMutation: true);
    }

    /** No provider, artifact, model process or remote I/O is performed in this owned cohort. */
    private function ownedSourceWorld(\Closure $callback, bool $currentMutation = false): mixed
    {
        $connection = DB::connection();
        $pdo = $connection->getPdo();
        if ($connection->transactionLevel() !== 0 || $pdo->inTransaction()) {
            throw new EloAdmissionRefused('cfb_rebuild_requires_standalone_entry', [], []);
        }

        $configuration = CfbEloRuntimeConfiguration::capture();
        $operation = function () use ($callback, $connection, $pdo, $configuration) {
            $configuration->assertUnchanged();
            $owner = new CfbEloPersistenceBatch($connection);

            return $owner->run(function () use ($callback, $connection, $pdo, $configuration, $owner) {
                $world = app(CfbEloSourceFence::class)->lock($connection);
                $world['connection'] = $connection;
                $world['persistence'] = $owner;
                $result = $callback($world);
                $configuration->assertUnchanged();
                if (DB::connection() !== $connection || $connection->getPdo() !== $pdo
                    || $connection->transactionLevel() !== 1 || ! $pdo->inTransaction()) {
                    throw new EloAdmissionRefused('cfb_rebuild_owned_cohort_changed', [], []);
                }

                return $result;
            });
        };
        if ($this->calculator->executionProfile()->modelVersion === CalculateElo::MODEL_VERSION) {
            return app(CfbCurrentReleaseAuthority::class)->runLegacy($operation);
        }
        if ($currentMutation || $this->calculator->hasCurrentReleaseExpectation()) {
            return $this->calculator->withinCurrentRelease($operation);
        }

        return Cache::lock('cfb-elo-integrity-write', 600)->block(15, fn () => $connection->transaction($operation));
    }

    private function validatePayload(array $payload): void
    {
        if (! isset($payload['rows'], $payload['initializations'], $payload['ratings'])
            || ! is_array($payload['rows']) || ! is_array($payload['initializations']) || ! is_array($payload['ratings'])
            || count($payload['rows']) > 10000 || count($payload['initializations']) > 10000 || count($payload['ratings']) > 10000) {
            throw new EloAdmissionRefused('cfb_rebuild_output_exceeds_admitted_cohort_capacity', [], ['active_history' => 10000, 'initializations' => 10000, 'teams' => 10000]);
        }
        $state = [];
        $initializations = [];
        foreach ($payload['initializations'] as $initialization) {
            $expected = round($initialization['prior_rating'] * (1 - $initialization['regression_factor'])
                + (float) config('cfb.elo.default_rating', 1500) * $initialization['regression_factor']);
            if ((float) $initialization['initial_rating'] !== (float) $expected) {
                throw new RuntimeException('Candidate season initialization failed integrity validation.');
            }
            $initializations[$initialization['season'].':'.$initialization['team_id']] = $initialization;
        }
        $pairs = [];
        $transfers = [];
        $endpoints = [];
        $latestSeason = [];
        foreach ($payload['rows'] as $row) {
            $key = $row['season'].':'.$row['team_id'];
            if (! isset($state[$key])) {
                $expectedPrior = ($latestSeason[$row['team_id']] ?? null) === $row['season'] - 1
                    ? $endpoints[$row['team_id']] : (float) config('cfb.elo.default_rating', 1500);
                if ((float) ($initializations[$key]['prior_rating'] ?? -1) !== (float) $expectedPrior) {
                    throw new RuntimeException('Candidate offseason boundary disagrees with prior season.');
                }
            }
            $expectedBefore = $state[$key] ?? ($initializations[$key]['initial_rating'] ?? null);
            if ($expectedBefore === null || (float) $expectedBefore !== (float) $row['elo_before']
                || (float) $row['elo_rating'] - (float) $row['elo_before'] !== (float) $row['elo_change']
                || ! is_finite((float) $row['elo_rating'])) {
                throw new RuntimeException('Candidate rating continuity failed integrity validation.');
            }
            $state[$key] = $row['elo_rating'];
            $endpoints[$row['team_id']] = $row['elo_rating'];
            $latestSeason[$row['team_id']] = $row['season'];
            $pairs[$row['game_id']][] = $row['team_id'];
            $transfers[$row['game_id']] = ($transfers[$row['game_id']] ?? 0) + (float) $row['elo_change'];
        }
        if ($endpoints != $payload['ratings']) {
            throw new RuntimeException('Candidate endpoints disagree with history.');
        }
        foreach ($pairs as $gameId => $pair) {
            if ($transfers[$gameId] !== 0.0) {
                throw new RuntimeException('Candidate game transfers are not zero-sum.');
            }
            if (count($pair) !== 2 || count(array_unique($pair)) !== 2) {
                throw new RuntimeException('Candidate contains incomplete or duplicate game pairs.');
            }
        }
    }

    /** Fixed scalar columns only: preserve retired facts, allowing only the planned active_slot transition. */
    private function assertRetiredRows(Connection $connection, string $table, $before, array $columns): void
    {
        if ($before->isEmpty()) {
            return;
        }
        $after = $connection->table($table)->whereIn('id', $before->pluck('id')->all())
            ->orderBy('id')->lockForUpdate()->limit($before->count() + 1)->get($columns);
        $expected = $before->map(fn ($row) => array_replace((array) $row, ['active_slot' => null]))->all();
        if ($after->map(fn ($row) => (array) $row)->all() !== $expected) {
            throw new EloAdmissionRefused('cfb_rebuild_retired_cohort_changed', [], []);
        }
    }

    /** Admit the combined JSON byte size inside SQL before either stored body crosses PDO. */
    private function storedCandidate(Connection $connection, int $id): ?object
    {
        $length = fn (string $field) => match ($connection->getDriverName()) {
            'mysql' => 'OCTET_LENGTH('.$connection->getQueryGrammar()->wrap($field).')',
            'sqlite' => 'length(CAST('.$connection->getQueryGrammar()->wrap($field).' AS BLOB))',
            default => throw new EloAdmissionRefused('cfb_rebuild_candidate_driver_unsupported', [], []),
        };
        $total = '('.$length('payload').' + '.$length('comparison').')';
        $query = $connection->table('cfb_elo_rebuilds')->where('id', $id)->lockForUpdate()
            ->select(['id', 'model_version', 'status', 'input_digest', 'created_at', 'updated_at'])
            ->selectRaw($total.' AS candidate_bytes');
        foreach (['payload', 'comparison'] as $field) {
            $column = $connection->getQueryGrammar()->wrap($field);
            $query->selectRaw('CASE WHEN '.$total.' <= '.self::MAX_CANDIDATE_BYTES.' THEN '.$column.' ELSE NULL END AS '.$column);
        }
        $row = $query->first();
        if ($row !== null && ($row->candidate_bytes === null || (int) $row->candidate_bytes > self::MAX_CANDIDATE_BYTES
            || ! is_string($row->payload) || ! is_string($row->comparison))) {
            throw new EloAdmissionRefused('cfb_rebuild_candidate_byte_budget', [], ['combined_json_bytes' => self::MAX_CANDIDATE_BYTES]);
        }

        return $row;
    }

    private function assertCandidateTransition(Connection $connection, object $before, string $status, string $updatedAt): void
    {
        $after = $this->storedCandidate($connection, (int) $before->id);
        if ($after === null || $after->status !== $status || $after->updated_at !== $updatedAt) {
            throw new EloAdmissionRefused('cfb_rebuild_candidate_transition_changed', [], []);
        }
        foreach (['id', 'model_version', 'input_digest', 'payload', 'comparison', 'created_at'] as $field) {
            if ($after->{$field} !== $before->{$field}) {
                throw new EloAdmissionRefused('cfb_rebuild_candidate_facts_changed', [], []);
            }
        }
    }

    private function assertBoundedRows(int $count, int $maximum): void
    {
        if ($count > $maximum) {
            throw new EloAdmissionRefused('cfb_rebuild_source_budget', [], ['maximum_rows' => $maximum]);
        }
    }

    private function inputs(array $world): array
    {
        $allGames = $this->calculator->sourceQuery()->orderBy('id')->lockForUpdate()->limit(10001)->get();
        if ($allGames->pluck('id')->map(fn ($id) => (int) $id)->all() !== $world['game_ids']) {
            throw new EloAdmissionRefused('cfb_rebuild_source_inventory_changed', [], []);
        }
        $this->calculator->bindSourceTeams($allGames, $world['teams']);
        $games = $allGames->filter(fn ($game) => $game->status === 'STATUS_FINAL')
            ->sortBy(fn ($game) => sprintf('%04d|%s|%s|%020d', $game->season,
                $game->game_date?->format('Y-m-d'), $game->game_time, $game->id))->values();
        $this->assertBoundedRows($games->count(), 10000);
        $teams = $world['teams'];
        $eligibility = [];
        $affiliationEvidence = [];
        foreach ($games->groupBy('season') as $season => $seasonGames) {
            $participants = $seasonGames->pluck('home_team_id')->merge($seasonGames->pluck('away_team_id'))->unique()->sort();
            foreach ($participants as $teamId) {
                $team = $teams->get($teamId);
                if (! $team) {
                    throw new RuntimeException("Missing CFB team {$teamId} in season {$season}.");
                }
                $attributes = $this->affiliations->attributesForSeason($team, (int) $season);
                if (empty($attributes['subdivision']) || in_array($attributes['source'], ['unknown', 'team_snapshot'], true)) {
                    throw new RuntimeException("Unverified CFB affiliation for team {$teamId} season {$season}; synchronize season affiliations before replay.");
                }
                $eligibility[$season][$teamId] = $attributes['subdivision'] === 'FBS';
                $affiliationEvidence[$season][$teamId] = $attributes;
            }
        }
        $lastPlayedAt = [];
        foreach ($games as $game) {
            if (! ($eligibility[$game->season][$game->home_team_id] ?? false)
                || ! ($eligibility[$game->season][$game->away_team_id] ?? false)) {
                continue;
            }
            $this->calculator->validateResult($game);
            $playedAt = $this->calculator->observedKickoff($game);
            foreach ([$game->home_team_id, $game->away_team_id] as $teamId) {
                if (isset($lastPlayedAt[$teamId]) && $lastPlayedAt[$teamId]->greaterThanOrEqualTo($playedAt)) {
                    throw new RuntimeException('CFB rebuild requires known strictly ordered participant clocks; no game-ID timing is inferred.');
                }
                $lastPlayedAt[$teamId] = $playedAt;
            }
        }
        $fingerprints = $games->map(fn ($game) => $this->calculator->fingerprint($game))->all();
        $digest = hash('sha256', json_encode([$fingerprints, $affiliationEvidence, $this->calculator->eloConfiguration()], JSON_THROW_ON_ERROR));

        return [$games, $teams, $eligibility, $digest];
    }
}
