<?php

namespace App\Services\CFB\Predictions;

use App\Actions\CFB\CalculateElo;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\Game;
use App\Models\SportEvent;
use App\Services\CFB\Elo\CfbEloExecutionProfile;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PDO;

/** One server-owned, fully source-locked CFB input cohort; no provider or process work. */
final class CfbEloInputCapture
{
    private ?object $owner = null;

    private ?CfbEloExecutionProfile $profile = null;

    private array $teamIdentities = [];

    private ?Connection $connection = null;

    private ?PDO $pdo = null;

    private ?Game $game = null;

    private ?string $configurationHash = null;

    private array $identity = [];

    private array $teams = [];

    private array $sourceGames = [];

    private array $ratings = [];

    private array $proof = [];

    public function capture(Game $caller, Closure $callback, ?object $owner = null, ?SportEvent $expectedEvent = null): mixed
    {
        return $this->captureWithProfile($caller, $callback, CfbEloExecutionProfile::source147(), $owner, $expectedEvent);
    }

    /** Explicit read-cohort compatibility only; this method confers no release or write approval. */
    public function captureForProfile(Game $caller, Closure $callback, CfbEloExecutionProfile $profile, ?object $owner = null, ?SportEvent $expectedEvent = null): mixed
    {
        return $this->captureWithProfile($caller, $callback, $profile, $owner, $expectedEvent);
    }

    private function captureWithProfile(Game $caller, Closure $callback, CfbEloExecutionProfile $profile, ?object $owner, ?SportEvent $expectedEvent): mixed
    {
        if ($this->owner !== null) {
            $this->assertOwner($owner);
            if ($profile->name !== $this->profile->name) {
                throw new EloAdmissionRefused('cfb_nested_capture_profile_changed', [], []);
            }
            if ((int) $caller->getKey() !== (int) $this->game->getKey()) {
                throw new EloAdmissionRefused('cfb_nested_capture_target_changed', [], []);
            }
            $result = $callback($this->game, $this->owner);
            $this->assertOwner($owner);

            return $result;
        }
        $connection = $caller->getConnection();
        if ($owner !== null || ! $caller->exists || $caller->getKey() === null
            || $caller->getTable() !== (new Game)->getTable() || $caller->getKeyName() !== 'id'
            || $connection !== DB::connection() || $connection->transactionLevel() !== 0 || $connection->getPdo()->inTransaction()) {
            throw new EloAdmissionRefused('cfb_input_requires_fresh_owned_capture', [], []);
        }
        $pdo = $connection->getPdo();

        return Cache::lock('cfb-elo-integrity-write', 600)->block(15, fn () => $connection->transaction(function () use ($caller, $callback, $connection, $pdo, $expectedEvent, $profile): mixed {
            if (DB::connection() !== $connection || $connection->getPdo() !== $pdo) {
                throw new EloAdmissionRefused('cfb_input_connection_changed', [], []);
            }
            // Event precedes every Game lock; CFB Elo writers never request Event locks.
            $eventId = $caller->getRawOriginal('sport_event_id');
            $event = $eventId === null ? null : SportEvent::query()->whereKey($eventId)->lockForUpdate()->first();
            if ($eventId !== null && ($event === null || $event->sport !== 'cfb')) {
                throw new EloAdmissionRefused('cfb_input_event_identity_changed', [], []);
            }
            if ($expectedEvent !== null) {
                if ($event === null || $expectedEvent->getConnection() !== $connection) {
                    throw new EloAdmissionRefused('cfb_input_expected_event_changed', [], []);
                }
                foreach (['id', 'sport', 'season', 'season_type', 'status', 'neutral_site'] as $field) {
                    if ((string) $event->getAttribute($field) !== (string) $expectedEvent->getAttribute($field)) {
                        throw new EloAdmissionRefused('cfb_input_expected_event_changed', [], []);
                    }
                }
                $instant = fn ($value) => $value === null ? null : CarbonImmutable::instance($value)->utc()->format('Y-m-d H:i:s.u');
                if ($instant($event->starts_at) !== $instant($expectedEvent->starts_at)) {
                    throw new EloAdmissionRefused('cfb_input_expected_event_clock_changed', [], []);
                }
            }
            $calculator = app(CalculateElo::class);
            if ($profile->modelVersion !== CalculateElo::MODEL_VERSION) {
                $calculator = $calculator->withExecutionProfile($profile);
            }
            [$game, $sources, $planned, $worldTeams] = $calculator->lockLineageSources((int) $caller->getKey());
            // This is the same already-locked target, not an expansion of the source lock set.
            $game = $this->inputGame($calculator, (int) $game->getKey());
            $calculator->bindSourceTeams([$game], $worldTeams);
            $sources->put($game->getKey(), $game);
            if ((string) $game->getRawOriginal('sport_event_id') !== (string) $eventId) {
                throw new EloAdmissionRefused('cfb_input_event_changed_outside_plan', [], []);
            }
            $ids = [(int) $game->home_team_id, (int) $game->away_team_id];
            sort($ids);
            $teams = $worldTeams->only($ids)->keyBy('id');
            if (count(array_unique($ids)) !== 2 || $teams->count() !== 2) {
                throw new EloAdmissionRefused('cfb_input_participants_changed', [], []);
            }
            $calculator->requireLineageSources($sources, $planned, $worldTeams, inputTargetId: (int) $game->id);
            $game->setRelation('homeTeam', $teams->get($game->home_team_id));
            $game->setRelation('awayTeam', $teams->get($game->away_team_id));
            try {
                $this->owner = new \stdClass;
                $this->profile = $profile;
                $this->connection = $connection;
                $this->pdo = $pdo;
                $this->game = $game;
                $this->identity = array_intersect_key($game->getAttributes(), array_flip(['id', 'season', 'season_type', 'week', 'sport_event_id', 'espn_event_id', 'kickoff_observation', 'neutral_site', 'home_team_id', 'away_team_id', 'home_score', 'away_score', 'game_date', 'game_time', 'status',
                    'venue_name', 'venue_city', 'venue_state', 'conference_game', 'postseason_round',
                    'odds_api_event_id', 'odds_updated_at', 'odds_data']));
                $this->teams = $teams->all();
                $this->teamIdentities = $profile->modelVersion === CalculateElo::MODEL_VERSION ? []
                    : $teams->map(fn ($team) => array_intersect_key($team->getAttributes(), array_flip(['id', 'espn_id'])))->all();
                $this->sourceGames = $sources->all();
                $this->ratings = $teams->map(fn ($team) => $team->getRawOriginal('elo_rating'))->all();
                $this->configurationHash = $this->configuration();
                $this->proof = ['policy' => 'cfb-owned-ancestor-input-cohort-v1', 'game_id' => (int) $game->getKey(),
                    'configuration_hash' => $this->configurationHash, 'history_rows' => count($planned), 'source_games' => $sources->count(),
                    'source_set_hash' => hash('sha256', json_encode($sources->map(fn ($source) => $source->getAttributes())->all(), JSON_THROW_ON_ERROR))];
                if ($profile->modelVersion !== CalculateElo::MODEL_VERSION) {
                    $this->proof['policy'] = 'cfb-owned-ancestor-input-cohort-v2';
                    $this->proof['execution_profile'] = $profile->integrityConfiguration();
                    $this->proof['participant_provider_identity_hash'] = hash('sha256', json_encode($this->teamIdentities, JSON_THROW_ON_ERROR));
                }
                $this->assertOwner($this->owner);
                $result = $callback($game, $this->owner);
                $this->assertOwner($this->owner);

                return $result;
            } finally {
                $this->owner = null;
                $this->profile = null;
                $this->teamIdentities = [];
                $this->connection = null;
                $this->pdo = null;
                $this->game = null;
                $this->configurationHash = null;
                $this->identity = [];
                $this->teams = [];
                $this->sourceGames = [];
                $this->ratings = [];
                $this->proof = [];
            }
        }));
    }

    public function assertOwner(?object $owner, ?int $teamId = null, ?int $season = null): void
    {
        if ($owner === null || $owner !== $this->owner || $this->profile === null || $this->connection === null || $this->game === null
            || DB::connection() !== $this->connection || $this->connection->getPdo() !== $this->pdo
            || $this->connection->transactionLevel() !== 1 || ! $this->pdo->inTransaction()
            || $this->game->getConnection() !== $this->connection || $this->configurationHash !== $this->configuration()
            || array_intersect_key($this->game->getAttributes(), $this->identity) !== $this->identity
            || ($teamId !== null && ! in_array($teamId, [(int) $this->identity['home_team_id'], (int) $this->identity['away_team_id']], true))
            || ($season !== null && $season !== (int) $this->identity['season'])) {
            throw new EloAdmissionRefused('cfb_input_requires_original_owner_pdo_and_cohort', [], []);
        }
        foreach ($this->teams as $id => $team) {
            if ((int) $team->getKey() !== (int) $id || $team->getConnection() !== $this->connection
                || ($team->getAttributes()['elo_rating'] ?? null) !== $this->ratings[$id]
                || (isset($this->teamIdentities[$id])
                    && array_intersect_key($team->getAttributes(), array_flip(['id', 'espn_id'])) !== $this->teamIdentities[$id])) {
                throw new EloAdmissionRefused('cfb_input_team_cohort_changed', [], []);
            }
        }
    }

    public function executionProfile(object $owner): CfbEloExecutionProfile
    {
        $this->assertOwner($owner);

        return $this->profile;
    }

    public function calculator(object $owner): CalculateElo
    {
        $profile = $this->executionProfile($owner);
        $calculator = app(CalculateElo::class);

        return $profile->modelVersion === CalculateElo::MODEL_VERSION ? $calculator : $calculator->withExecutionProfile($profile);
    }

    public function capturedGame(object $owner): Game
    {
        $this->assertOwner($owner);

        return $this->game;
    }

    /** Read only the current source already locked by this owner, never a later lazy Game query. */
    public function sourceGame(object $owner, int $id): Game
    {
        $this->assertOwner($owner);
        $game = $this->sourceGames[$id] ?? null;
        if (! $game instanceof Game || $game->getConnection() !== $this->connection
            || $game->getConnection()->getPdo() !== $this->pdo || (int) $game->getKey() !== $id) {
            throw new EloAdmissionRefused('cfb_input_history_outside_locked_source_world', [], []);
        }

        return clone $game;
    }

    public function metadata(object $owner): array
    {
        $this->assertOwner($owner);

        return $this->proof;
    }

    /** Retain bounded real forecast inputs without hydrating unrelated provider payloads. */
    private function inputGame(CalculateElo $calculator, int $id): Game
    {
        $query = $calculator->sourceQuery()->addSelect(['venue_name', 'venue_city', 'venue_state',
            'conference_game', 'postseason_round', 'odds_api_event_id', 'odds_updated_at']);
        $column = $query->getQuery()->getGrammar()->wrap('odds_data');
        $bytes = match ($query->getConnection()->getDriverName()) {
            'mysql' => 'OCTET_LENGTH('.$column.')',
            'sqlite' => 'length(CAST('.$column.' AS BLOB))',
            default => throw new EloAdmissionRefused('cfb_input_driver_unsupported', [], []),
        };
        $game = $query->selectRaw('CASE WHEN '.$bytes.' <= 1048576 THEN '.$column.' ELSE NULL END AS odds_data')
            ->selectRaw($bytes.' AS capture_odds_bytes')->whereKey($id)->lockForUpdate()->firstOrFail();
        if ((int) $game->getAttribute('capture_odds_bytes') > 1048576) {
            throw new EloAdmissionRefused('cfb_input_odds_budget', [], ['odds_bytes' => 1048576]);
        }

        return $game;
    }

    private function configuration(): string
    {
        return hash('sha256', json_encode(($this->profile ?? CfbEloExecutionProfile::source147())->ledgerConfiguration(config('cfb.elo')), JSON_THROW_ON_ERROR));
    }
}
