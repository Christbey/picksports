<?php

namespace App\Actions\CFB;

use App\Actions\Sports\AbstractEloCalculator;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\EloRating;
use App\Models\CFB\EloSeasonInitialization;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Services\CFB\Elo\CfbCurrentReleaseAuthority;
use App\Services\CFB\Elo\CfbCurrentReleaseExpectation;
use App\Services\CFB\Elo\CfbEloContextResolver;
use App\Services\CFB\Elo\CfbEloExecutionProfile;
use App\Services\CFB\Elo\CfbEloPersistenceBatch;
use App\Services\CFB\Elo\CfbEloReceipt;
use App\Services\CFB\Elo\CfbEloSourceFence;
use App\Services\CFB\Elo\CfbEloStartEvidence;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Support\CFB\CfbGameStart;
use App\Support\CfbSeasonAffiliationResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class CalculateElo extends AbstractEloCalculator
{
    protected const SPORT_KEY = 'cfb';

    protected const ELO_RATING_MODEL = EloRating::class;

    private readonly ?CfbCurrentReleaseExpectation $currentReleaseExpectation;

    public function __construct(
        private readonly CfbSeasonAffiliationResolver $seasonAffiliationResolver = new CfbSeasonAffiliationResolver,
        private readonly ?CfbEloExecutionProfile $selectedExecutionProfile = null,
        ?array $currentReleaseExpectations = null,
    ) {
        $this->currentReleaseExpectation = $currentReleaseExpectations === null ? null
            : CfbCurrentReleaseExpectation::fromArray($currentReleaseExpectations);
    }

    /** Each explicit profile owns a fresh immutable calculator; the container default stays unchanged. */
    public function withExecutionProfile(CfbEloExecutionProfile $profile, ?array $currentReleaseExpectations = null): self
    {
        return new self($this->seasonAffiliationResolver, $profile, $currentReleaseExpectations);
    }

    public function hasCurrentReleaseExpectation(): bool
    {
        return $this->currentReleaseExpectation !== null;
    }

    public function hasExplicitExecutionProfile(): bool
    {
        return $this->selectedExecutionProfile !== null;
    }

    public function executionProfile(): CfbEloExecutionProfile
    {
        return $this->selectedExecutionProfile ?? CfbEloExecutionProfile::source147();
    }

    /** Source/target expectations are immutable values, never approval. Each entry rechecks the live release. */
    public function withinCurrentRelease(\Closure $operation): mixed
    {
        if ($this->executionProfile()->modelVersion === self::MODEL_VERSION || $this->currentReleaseExpectation === null) {
            throw new EloAdmissionRefused('cfb_prospective_writer_requires_current_release_authority', [], []);
        }
        $authority = app(CfbCurrentReleaseAuthority::class);
        $token = $authority->prepare($this->currentReleaseExpectation->toArray(), $this->executionProfile());

        return $authority->runPrepared($token, $operation);
    }

    public function eloConfiguration(): array
    {
        return $this->executionProfile()->ledgerConfiguration(config('cfb.elo'));
    }

    public function receipts(): CfbEloReceipt
    {
        $receipt = app(CfbEloReceipt::class);

        return $this->executionProfile()->modelVersion === self::MODEL_VERSION ? $receipt
            : $receipt->withExecutionProfile($this->executionProfile());
    }

    /** Bind only the Team rows already obtained by the owning source fence. Never load a relation. */
    public function bindSourceTeams(iterable $games, Collection $teams): void
    {
        if ($this->executionProfile()->modelVersion === self::MODEL_VERSION) {
            return;
        }
        foreach ($games as $game) {
            $game->setRelation('homeTeam', $teams->get((int) $game->home_team_id));
            $game->setRelation('awayTeam', $teams->get((int) $game->away_team_id));
        }
    }

    private function startEvidence(Model $game): array
    {
        if (! $game instanceof Game) {
            throw new EloAdmissionRefused('cfb_start_evidence_wrong_game_model', [], []);
        }
        $source = $game->getAttributes();
        foreach (['home', 'away'] as $side) {
            $relation = $side.'Team';
            $team = $game->relationLoaded($relation) ? $game->getRelation($relation) : null;
            if ($team !== null) {
                if (! $team instanceof Team || (int) $team->getKey() !== (int) $game->getAttribute($side.'_team_id')
                    || $team->getConnection() !== $game->getConnection()) {
                    throw new EloAdmissionRefused('cfb_start_evidence_participant_identity_changed', [], []);
                }
                $source[$side.'_provider_team_id'] = $team->getRawOriginal('espn_id');
            }
        }
        $profile = $this->executionProfile();

        return app(CfbEloStartEvidence::class)->from($source, $profile->modelVersion, $profile->fingerprintPolicy);
    }

    protected function calculateKFactor(Model $game): float
    {
        $kFactor = config('cfb.elo.base_k_factor');

        $kFactor = $this->applyRecencyWeekMultiplier(
            $game,
            (float) $kFactor,
            config('cfb.season.types.regular')
        );

        $kFactor = $this->applyPlayoffMultiplier($game, (float) $kFactor);

        // Apply margin of victory multiplier
        $marginMultiplier = $this->calculateMarginMultiplier($game);
        $kFactor *= $marginMultiplier;

        return $kFactor;
    }

    protected function isPlayoffGame(Model $game): bool
    {
        return $this->gameMatchesSeasonType($game, config('cfb.season.types.postseason'));
    }

    protected function calculateMarginMultiplier(Model $game): float
    {
        $margin = abs($game->home_score - $game->away_score);
        $coefficient = config('cfb.elo.mov_coefficient');
        $maxMultiplier = config('cfb.elo.max_mov_multiplier');

        return $this->resolveLogMarginMultiplier($margin, (float) $coefficient, (float) $maxMultiplier);
    }

    public const MODEL_VERSION = 'cfb-elo-2.0.2';

    public const FINGERPRINT_POLICY = 'cfb-elo-verified-source-v2';

    /** Source result fields required by the integrity hash and calculation, without provider payloads. */
    public const RESULT_COLUMNS = ['id', 'season', 'week', 'season_type', 'game_date', 'game_time',
        'home_team_id', 'away_team_id', 'home_score', 'away_score', 'neutral_site', 'status', 'espn_event_id', 'sport_event_id'];

    public function fingerprint(Model $game): string
    {
        $instant = $this->observedKickoff($game);
        $profile = $this->executionProfile();
        if ($profile->modelVersion !== self::MODEL_VERSION) {
            return app(CanonicalPayloadHasher::class)->hash([
                'policy' => $profile->fingerprintPolicy, 'model_version' => $profile->modelVersion,
                'record_time_policy' => $profile->recordTimePolicy,
                'game' => ['id' => $game->id, 'season' => $game->season, 'week' => $game->week, 'season_type' => $game->season_type,
                    'home_team_id' => $game->home_team_id, 'away_team_id' => $game->away_team_id,
                    'home_score' => $game->home_score, 'away_score' => $game->away_score,
                    'neutral_site' => (bool) $game->neutral_site, 'status' => $game->status],
                'start_evidence' => $this->startEvidence($game), 'elo_configuration' => $this->eloConfiguration(),
            ]);
        }

        return app(CanonicalPayloadHasher::class)->hash([
            'policy' => self::FINGERPRINT_POLICY, 'model_version' => self::MODEL_VERSION,
            'record_time_policy' => CfbEloReceipt::POLICY,
            'game' => ['id' => $game->id, 'season' => $game->season, 'week' => $game->week, 'season_type' => $game->season_type,
                'home_team_id' => $game->home_team_id, 'away_team_id' => $game->away_team_id,
                'home_score' => $game->home_score, 'away_score' => $game->away_score,
                'neutral_site' => (bool) $game->neutral_site, 'status' => $game->status],
            // Accepted endpoint/ISO-format differences do not alter the admitted factual identity.
            'kickoff' => ['admission' => 'CfbGameStart::for-v1', 'observation_version' => 1, 'source_family' => 'espn',
                'provider_event_id' => (string) $game->espn_event_id, 'utc' => $instant->format('Y-m-d\TH:i:s\Z')],
            'elo_configuration' => config('cfb.elo'),
        ]);
    }

    public function validateResult(Model $game): void
    {
        if ($game->status !== 'STATUS_FINAL'
            || ! is_numeric($game->home_score) || ! is_numeric($game->away_score)
            || $game->home_score < 0 || $game->away_score < 0
            || (float) $game->home_score !== (float) (int) $game->home_score
            || (float) $game->away_score !== (float) (int) $game->away_score
            || (int) $game->home_score === (int) $game->away_score
            || ! $game->game_date || ! $game->home_team_id || ! $game->away_team_id
            || $game->home_team_id === $game->away_team_id) {
            throw new RuntimeException("Invalid final CFB result for game {$game->id}; ratings were not changed.");
        }
    }

    public function calculateFromRatings(Model $game, float $homeElo, float $awayElo): array
    {
        $this->validateResult($game);
        $advantage = $game->neutral_site ? 0 : (float) config('cfb.elo.home_field_advantage', 55);
        $expected = $this->calculateExpectedScore($homeElo + $advantage, $awayElo);
        // Round the transfer once, not each ending rating. Rounding both positive
        // endpoints independently creates one extra Elo point at half-point ties.
        $transfer = (int) round($this->calculateKFactor($game) * (($game->home_score > $game->away_score ? 1 : 0) - $expected));
        $homeAfter = (int) $homeElo + $transfer;
        $awayAfter = (int) $awayElo - $transfer;

        return [
            'home_change' => $homeAfter - $homeElo,
            'away_change' => $awayAfter - $awayElo,
            'home_new_elo' => $homeAfter,
            'away_new_elo' => $awayAfter,
            'skipped' => false,
        ];
    }

    public function execute(Model $game, bool $skipIfExists = true): array
    {
        if (! $this->hasExplicitExecutionProfile()) {
            $context = app(CfbEloContextResolver::class)->resolve();
            if ($context !== null) {
                return $this->withExecutionProfile($context->profile, $context->expectation->toArray())->execute($game, $skipIfExists);
            }
        }
        if ($this->executionProfile()->modelVersion !== self::MODEL_VERSION && $this->currentReleaseExpectation === null) {
            throw new EloAdmissionRefused('cfb_prospective_writer_requires_current_release_authority', [], []);
        }
        if (! $game instanceof Game || ! $game->exists || $game->getKey() === null
            || $game->getTable() !== (new Game)->getTable() || $game->getKeyName() !== 'id') {
            throw new EloAdmissionRefused('cfb_elo_unsupported_game_target', [], []);
        }
        $connection = DB::connection();
        if ($game->getConnection() !== $connection) {
            throw new EloAdmissionRefused('cfb_elo_unsupported_game_target', [], []);
        }
        $pdo = $connection->getPdo();
        if ($game->getConnection()->getPdo() !== $pdo) {
            throw new EloAdmissionRefused('cfb_elo_unsupported_game_target', [], []);
        }

        if ($connection->transactionLevel() !== 0 || $pdo->inTransaction()) {
            throw new EloAdmissionRefused('cfb_foreign_transaction_requires_standalone_entry', [], []);
        }

        $operation = function () use ($game, $connection, $pdo) {
            if (DB::connection() !== $connection || $connection->getPdo() !== $pdo) {
                throw new EloAdmissionRefused('cfb_elo_connection_changed', [], []);
            }
            $batch = new CfbEloPersistenceBatch($connection);

            return $batch->run(function () use ($game, $connection, $pdo, $batch): array {
                $preview = Game::query()->findOrFail($game->id, ['id', 'status']);
                if ($preview->status !== 'STATUS_FINAL') {
                    $current = $this->sourceQuery()->lockForUpdate()->findOrFail($game->id);
                    if ($current->status === 'STATUS_FINAL') {
                        throw new EloAdmissionRefused('cfb_source_set_changed_requires_retry', [], []);
                    }

                    return ['home_change' => 0, 'away_change' => 0, 'skipped' => true];
                }
                [$game, $lineageGames, $plannedHistoryIds, $worldTeams] = $this->lockLineageSources((int) $game->id);
                if ($game->getConnection() !== $connection || $game->getConnection()->getPdo() !== $pdo) {
                    throw new EloAdmissionRefused('cfb_elo_connection_changed', [], []);
                }
                if ($game->status !== 'STATUS_FINAL') {
                    return ['home_change' => 0, 'away_change' => 0, 'skipped' => true];
                }
                $teams = $worldTeams->only([(int) $game->home_team_id, (int) $game->away_team_id])->keyBy('id');
                $home = $teams->get($game->home_team_id);
                $away = $teams->get($game->away_team_id);
                if (! $home || ! $away) {
                    throw new RuntimeException("Missing team for CFB game {$game->id}.");
                }
                if ($home->getConnection() !== $connection || $away->getConnection() !== $connection) {
                    throw new EloAdmissionRefused('cfb_elo_connection_changed', [], []);
                }
                $affiliations = [];
                foreach ([$home, $away] as $team) {
                    $attributes = $this->seasonAffiliationResolver->attributesForSeason($team, (int) $game->season);
                    if (empty($attributes['subdivision']) || $attributes['source'] === 'unknown') {
                        throw new RuntimeException("Unverified CFB affiliation for team {$team->id} season {$game->season}; synchronize before calculating.");
                    }
                    $affiliations[] = $attributes['subdivision'];
                }
                if ($affiliations !== ['FBS', 'FBS']) {
                    return ['home_change' => 0, 'away_change' => 0, 'skipped' => true];
                }
                $this->validateResult($game);
                $this->requireLineageSources($lineageGames, $plannedHistoryIds, $worldTeams, (int) $game->id);
                $fingerprint = $this->fingerprint($game);
                $existing = EloRating::query()->where('game_id', $game->id)->orderBy('id')->limit(3)->get();
                if ($existing->isNotEmpty()) {
                    if ($existing->count() !== 2
                        || $existing->pluck('team_id')->sort()->values()->all() !== $teams->keys()->sort()->values()->all()
                        || $existing->contains(fn ($row) => $row->result_fingerprint !== $fingerprint
                            || $row->model_version !== $this->executionProfile()->modelVersion || $row->elo_before === null
                            || $row->season_initialization_id === null)) {
                        throw new RuntimeException("CFB Elo history is incomplete, legacy, or corrected for game {$game->id}; run cfb:rebuild-elo and validate its candidate before activation.");
                    }

                    return ['home_change' => 0, 'away_change' => 0, 'skipped' => true];
                }
                foreach ($teams as $team) {
                    $latest = EloRating::query()->where('team_id', $team->id)
                        ->join('cfb_games', 'cfb_games.id', '=', 'cfb_elo_ratings.game_id')
                        ->orderByDesc('cfb_games.game_date')->orderByDesc('cfb_games.game_time')
                        ->orderByDesc('cfb_games.id')->select('cfb_elo_ratings.*')->first();
                    if ($latest) {
                        $previousGame = $lineageGames->get($latest->game_id);
                        if ($previousGame === null || $latest->result_fingerprint !== $this->fingerprint($previousGame)) {
                            throw new EloAdmissionRefused('cfb_latest_source_correction_requires_rebuild', [], []);
                        }
                        if ($this->observedKickoff($previousGame)->greaterThanOrEqualTo($this->observedKickoff($game))) {
                            throw new RuntimeException("Out-of-order CFB game {$game->id}; run cfb:rebuild-elo for a chronological candidate.");
                        }
                        if ($latest->model_version !== $this->executionProfile()->modelVersion) {
                            throw new RuntimeException('Legacy CFB Elo baseline requires a validated cfb:rebuild-elo candidate.');
                        }
                        if ((float) $team->elo_rating !== (float) $latest->elo_rating) {
                            throw new RuntimeException('CFB team rating disagrees with its latest history; rebuild required.');
                        }
                    }
                }
                $homeInit = $this->initializeSeason($home, (int) $game->season, $batch);
                $awayInit = $this->initializeSeason($away, (int) $game->season, $batch);
                $result = $this->calculateFromRatings($game, (float) $home->elo_rating, (float) $away->elo_rating);
                foreach ([['home', $home, $homeInit], ['away', $away, $awayInit]] as [$side, $team, $initialization]) {
                    $batch->create(EloRating::class, $this->receipts()->history(['team_id' => $team->id, 'game_id' => $game->id,
                        'season' => $game->season, 'week' => $game->week,
                        'season_type' => $game->season_type, 'date' => $game->game_date,
                        'elo_before' => $team->elo_rating, 'elo_rating' => $result[$side.'_new_elo'],
                        'elo_change' => $result[$side.'_change'], 'model_version' => $this->executionProfile()->modelVersion,
                        'result_fingerprint' => $fingerprint, 'season_initialization_id' => $initialization, 'active_slot' => 1,
                    ]));
                    $batch->save($team, ['elo_rating' => $result[$side.'_new_elo']]);
                }

                if (DB::connection() !== $connection || $connection->getPdo() !== $pdo) {
                    throw new EloAdmissionRefused('cfb_elo_connection_changed', [], []);
                }

                return $result;
            });
        };
        if ($this->executionProfile()->modelVersion !== self::MODEL_VERSION) {
            return $this->withinCurrentRelease($operation);
        }

        return app(CfbCurrentReleaseAuthority::class)->runLegacy($operation, 3);
    }

    /** Full source predicate and actual affiliation rows precede every active-history read. */
    public function lockLineageSources(int $gameId): array
    {
        $world = app(CfbEloSourceFence::class)->lock(DB::connection());
        $games = $this->sourceQuery()->orderBy('id')->lockForUpdate()->limit(CfbEloSourceFence::MAX_GAMES + 1)->get()->keyBy('id');
        if ($games->keys()->map(fn ($id) => (int) $id)->all() !== $world['game_ids'] || ! $games->has($gameId)) {
            throw new EloAdmissionRefused('cfb_lineage_source_missing_requires_rebuild', [], []);
        }
        $this->bindSourceTeams($games, $world['teams']);
        $ids = EloRating::query()->orderBy('id')->lockForUpdate()->limit(10001)->get(['id', 'game_id']);
        if ($ids->count() > 10000 || $ids->contains(fn ($row) => $row->game_id === null)) {
            throw new EloAdmissionRefused('cfb_lineage_source_budget_or_identity_requires_review', [], ['history_rows' => 10000]);
        }

        return [$games->get($gameId), $games, $ids->pluck('id')->map(fn ($id) => (int) $id)->all(), $world['teams']];
    }

    public function requireLineageSources($games, array $plannedIds, $teams, ?int $writeTargetId = null, ?int $inputTargetId = null): void
    {
        // Current locking read, after sorted Team locks: never trust a stale repeatable-read discovery snapshot.
        $rows = EloRating::query()->orderBy('id')->lockForUpdate()->limit(10001)
            ->get(['id', 'game_id', 'team_id', 'model_version', 'result_fingerprint', 'elo_before', 'season_initialization_id', 'season', 'week', 'season_type', 'date', 'elo_rating', 'elo_change', 'rebuilt_at', 'recorded_at_utc', 'receipt_hash']);
        if ($rows->count() > 10000 || $rows->pluck('id')->map(fn ($id) => (int) $id)->all() !== $plannedIds) {
            throw new EloAdmissionRefused('cfb_lineage_changed_outside_locked_sources', [], ['history_rows' => 10000]);
        }
        $initializationIds = $rows->pluck('season_initialization_id')->filter()->unique()->sort()->values();
        $initializations = EloSeasonInitialization::query()->whereIn('id', $initializationIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        if ($initializations->count() !== $initializationIds->count()) {
            throw new EloAdmissionRefused('cfb_initialization_receipt_missing_or_changed', [], []);
        }
        foreach ($initializations as $initialization) {
            $this->receipts()->requireInitialization($initialization->getAttributes());
        }
        $seenTimes = [];
        $latest = [];
        foreach ($rows->groupBy('game_id') as $gameId => $pair) {
            $source = $games->get($gameId);
            $expected = $source === null ? [] : [(int) $source->home_team_id, (int) $source->away_team_id];
            sort($expected);
            if ($source === null || $pair->count() !== 2 || count(array_unique($expected)) !== 2
                || $pair->pluck('team_id')->map(fn ($id) => (int) $id)->sort()->values()->all() !== $expected
                || $pair->contains(fn ($row) => $row->model_version !== $this->executionProfile()->modelVersion || $row->elo_before === null
                    || $row->season_initialization_id === null || ! is_string($row->result_fingerprint)
                    || ! hash_equals($row->result_fingerprint, $this->fingerprint($source)))) {
                throw new EloAdmissionRefused('cfb_incomplete_or_corrected_ancestor_source_requires_reviewed_rebuild', [], [], ['game_id' => (int) $gameId]);
            }
            foreach ($pair as $row) {
                $this->receipts()->requireHistory($row->getAttributes());
                $initialization = $initializations->get($row->season_initialization_id);
                if ($initialization === null || (int) $initialization->team_id !== (int) $row->team_id
                    || (int) $initialization->season !== (int) $row->season || (int) $initialization->active_slot !== 1
                    || $initialization->recorded_at_utc->greaterThan($row->recorded_at_utc)) {
                    throw new EloAdmissionRefused('cfb_initialization_receipt_missing_or_changed', [], []);
                }
            }
            $instant = $this->observedKickoff($source)->format('Y-m-d H:i:s.u');
            foreach ($expected as $teamId) {
                $team = $teams->get($teamId);
                if ($team === null || ! $team->relationLoaded('seasonAffiliations')
                    || ! $this->seasonAffiliationResolver->isFbs($team, (int) $source->season)) {
                    throw new EloAdmissionRefused('cfb_ancestor_affiliation_changed_requires_reviewed_rebuild', [], [], ['game_id' => (int) $gameId]);
                }
                $latest[$teamId] = max($latest[$teamId] ?? '', $instant);
                if (isset($seenTimes[$teamId][$instant])) {
                    throw new EloAdmissionRefused('cfb_equal_clock_ancestor_requires_reviewed_rebuild', [], []);
                }
                $seenTimes[$teamId][$instant] = true;
            }
        }
        // Direct writes and owned forecasts must not jump over an unapplied participant result.
        // This is a source-order admission boundary, not a fabricated prior rating or replay.
        $admissionTargetId = $writeTargetId ?? $inputTargetId;
        $target = $admissionTargetId === null ? null : $games->get($admissionTargetId);
        if ($admissionTargetId !== null && $target === null) {
            throw new EloAdmissionRefused('cfb_input_target_outside_locked_sources', [], []);
        }
        if ($target !== null) {
            $targetInstant = $this->observedKickoff($target)->format('Y-m-d H:i:s.u');
            foreach ([(int) $target->home_team_id, (int) $target->away_team_id] as $teamId) {
                $latest[$teamId] = max($latest[$teamId] ?? '', $targetInstant);
            }
        }
        // A newly received earlier final result changes the rating ancestry even without a history row.
        $recorded = $rows->pluck('game_id')->map(fn ($id) => (int) $id)->flip();
        foreach ($games as $source) {
            if ($source->status !== 'STATUS_FINAL' || $recorded->has((int) $source->id) || (int) $source->id === $admissionTargetId) {
                continue;
            }
            $home = $teams->get($source->home_team_id);
            $away = $teams->get($source->away_team_id);
            if (! $home || ! $away || (! isset($latest[$home->id]) && ! isset($latest[$away->id]))) {
                continue;
            }
            if ($this->seasonAffiliationResolver->isFbs($home, (int) $source->season)
                && $this->seasonAffiliationResolver->isFbs($away, (int) $source->season)) {
                $instant = $this->observedKickoff($source)->format('Y-m-d H:i:s.u');
                if ($instant <= ($latest[$home->id] ?? '') || $instant <= ($latest[$away->id] ?? '')) {
                    throw new EloAdmissionRefused('cfb_unrecorded_ancestor_requires_reviewed_rebuild', [], [], ['game_id' => (int) $source->id]);
                }
            }
        }
    }

    /** Only bounded observation bytes enter PHP; legacy calendar carriers are never kickoff authority. */
    public function sourceQuery(): Builder
    {
        $connection = (new Game)->getConnection();
        $column = $connection->getQueryGrammar()->wrap('kickoff_observation');
        $bytes = match ($connection->getDriverName()) {
            'mysql' => 'OCTET_LENGTH('.$column.')',
            'sqlite' => 'length(CAST('.$column.' AS BLOB))',
            default => throw new EloAdmissionRefused('cfb_source_driver_unsupported', [], []),
        };

        return Game::query()->select(self::RESULT_COLUMNS)
            ->selectRaw('CASE WHEN '.$bytes.' <= 1024 THEN '.$column.' ELSE NULL END AS kickoff_observation')
            ->selectRaw('CASE WHEN '.$column.' IS NOT NULL AND '.$bytes.' > 1024 THEN 1 ELSE 0 END AS read_clock_metadata_unavailable');
    }

    public function observedKickoff(Model $game): CarbonImmutable
    {
        if ($this->executionProfile()->modelVersion !== self::MODEL_VERSION) {
            return CarbonImmutable::parse($this->startEvidence($game)['utc'], 'UTC')->utc();
        }
        $instant = $game instanceof Game ? CfbGameStart::for($game) : null;
        if ($instant === null) {
            throw new EloAdmissionRefused('cfb_lineage_clock_requires_review', [], [], ['game_id' => $game->getKey(),
                'clock_state' => $game instanceof Game ? CfbGameStart::status($game) : 'wrong_model']);
        }

        return $instant;
    }

    public function orderKey(Model $game): string
    {
        return $this->observedKickoff($game)->format('Y-m-d H:i:s.u').' '.str_pad((string) $game->id, 20, '0', STR_PAD_LEFT);
    }

    private function initializeSeason(Team $team, int $season, CfbEloPersistenceBatch $batch): int
    {
        $query = EloSeasonInitialization::query()->where('team_id', $team->id)
            ->where('season', $season)->where('active_slot', 1);
        if ($existing = $query->lockForUpdate()->first()) {
            $this->receipts()->requireInitialization($existing->getAttributes());
            $batch->save($existing, $existing->getAttributes());

            return (int) $existing->id;
        }
        if (EloRating::query()->where('team_id', $team->id)->where('season', $season)->exists()) {
            throw new RuntimeException('CFB season has history without initialization; rebuild required.');
        }
        $prior = EloRating::query()->where('team_id', $team->id)->where('cfb_elo_ratings.season', $season - 1)
            ->join('cfb_games', 'cfb_games.id', '=', 'cfb_elo_ratings.game_id')
            ->orderByDesc('cfb_games.game_date')->orderByDesc('cfb_games.game_time')->orderByDesc('cfb_games.id')
            ->select('cfb_elo_ratings.*')->first();
        $default = (float) config('cfb.elo.default_rating', 1500);
        $factor = (float) config('cfb.elo.offseason_regression_factor', .3);
        $baseline = (float) ($prior?->elo_rating ?? $default);
        $initial = round($baseline * (1 - $factor) + $default * $factor);
        $initialization = $batch->create(EloSeasonInitialization::class, $this->receipts()->initialization([
            'team_id' => $team->id, 'season' => $season, 'model_version' => $this->executionProfile()->modelVersion,
            'prior_rating' => $baseline, 'initial_rating' => $initial,
            'regression_factor' => $factor, 'source_rating_id' => $prior?->id,
            'active_slot' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]));
        // Stage the admitted initial rating for arithmetic; persist the Team's final rating once.
        // The initialization receipt remains in the same checked cohort.
        $team->forceFill(['elo_rating' => $initial]);

        return (int) $initialization->id;
    }
}
