<?php

namespace App\Services\CFB\Elo;

use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Services\ESPN\CFB\EspnService;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\ProviderData\Refresh\RefreshBudget;
use App\Support\CFB\CfbGameStart;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;
use Throwable;

/** Read-only plan construction. No apply method, live clock admission, rebuild or approval. */
final class CfbFinalStartRecoveryPlanner
{
    private const LIMIT = 10;

    public const GAME_FIELDS = ['id' => 32, 'espn_event_id' => 32, 'season' => 32, 'week' => 32,
        'season_type' => 32, 'status' => 32, 'home_team_id' => 32, 'away_team_id' => 32,
        'home_score' => 32, 'away_score' => 32, 'game_date' => 32, 'game_time' => 32,
        'neutral_site' => 32, 'sport_event_id' => 32, 'kickoff_observation' => 1024];

    public function __construct(private readonly EspnService $provider,
        private readonly CfbFinalStartObservation $observation,
        private readonly CanonicalPayloadHasher $hasher) {}

    public function inspect(array $ids): array
    {
        $ids = $this->ids($ids);
        $connection = DB::connection();
        $pdo = $connection->getPdo();
        $this->context($connection, $pdo);
        if (! Schema::hasColumn('cfb_games', 'kickoff_observation')) {
            throw new EloAdmissionRefused('cfb_final_start_requires_reviewed_schema_upgrade', [], []);
        }
        $this->context($connection, $pdo);
        $game = new Game;
        $team = new Team;
        if ($game->getConnection() !== $connection || $team->getConnection() !== $connection
            || $game->getTable() !== 'cfb_games' || $team->getTable() !== 'cfb_teams') {
            throw new EloAdmissionRefused('cfb_final_start_requires_default_model_connection', [], []);
        }
        $bytes = $connection->getDriverName() === 'mysql' ? 'OCTET_LENGTH' : 'length';
        $grammar = $connection->getQueryGrammar();
        $query = $game->newQuery()->useWritePdo()->select([])->whereIn('id', $ids)->orderBy('id');
        $oversized = [];
        foreach (self::GAME_FIELDS as $field => $limit) {
            $column = $grammar->wrap($field);
            $query->selectRaw("CASE WHEN {$column} IS NULL OR {$bytes}({$column}) <= {$limit} THEN {$column} ELSE NULL END AS {$column}");
            $oversized[] = "({$column} IS NOT NULL AND {$bytes}({$column}) > {$limit})";
        }
        $query->selectRaw('CASE WHEN '.implode(' OR ', $oversized).' THEN 1 ELSE 0 END AS recovery_source_oversized');
        $games = $query->get();
        $this->context($connection, $pdo);
        if ($games->count() !== count($ids)) {
            throw new EloAdmissionRefused('cfb_final_start_requested_game_missing', [], ['explicit_ids' => self::LIMIT]);
        }
        $teamIds = $games->flatMap(fn ($row) => [$row->home_team_id, $row->away_team_id])->filter()->unique()->values()->all();
        if (count($teamIds) > 2 * self::LIMIT) {
            throw new EloAdmissionRefused('cfb_final_start_participant_bound', [], []);
        }
        $teams = $team->newQuery()->useWritePdo()->select('id')->selectRaw("CASE WHEN {$bytes}(espn_id) <= 32 THEN espn_id ELSE NULL END AS espn_id")
            ->whereIn('id', $teamIds)->orderBy('id')->get()->keyBy('id');
        $this->context($connection, $pdo);
        $items = [];
        foreach ($games as $row) {
            if ((int) $row->getAttribute('recovery_source_oversized') !== 0) {
                throw new EloAdmissionRefused('cfb_final_start_source_projection_exceeds_budget', [], []);
            }
            $attributes = array_intersect_key($row->getAttributes(), self::GAME_FIELDS);
            $attributes['home_provider_team_id'] = $teams->get($row->home_team_id)?->getRawOriginal('espn_id');
            $attributes['away_provider_team_id'] = $teams->get($row->away_team_id)?->getRawOriginal('espn_id');
            $items[] = ['source' => $attributes, 'source_preimage_hash' => $this->hasher->hash($attributes),
                'clock_status' => CfbGameStart::status($row), 'is_final' => $row->status === 'STATUS_FINAL'];
        }

        $this->context($connection, $pdo);

        return ['status' => 'read_only_proposal_not_admitted', 'requested_ids' => $ids, 'items' => $items];
    }

    public function fetchPlan(array $ids, bool $explicitFetch): array
    {
        if (! $explicitFetch) {
            throw new EloAdmissionRefused('cfb_final_start_fetch_requires_explicit_action', [], []);
        }
        $connection = DB::connection();
        $pdo = $connection->getPdo();
        $this->context($connection, $pdo);
        $target = $this->target($connection);
        $inspected = $this->inspect($ids);
        $this->context($connection, $pdo);
        $started = CarbonImmutable::now('UTC');
        // Reuse the existing hard-bounded, uncached transport budget, never broaden its configuration.
        $budget = new RefreshBudget;
        $prior = $this->provider->swapRefreshBudget($budget);
        if ($prior !== null) {
            $this->provider->swapRefreshBudget($prior);
            throw new EloAdmissionRefused('cfb_final_start_acquisition_owner_already_in_use', [], []);
        }
        $items = [];
        $error = null;
        try {
            foreach ($inspected['items'] as $item) {
                $this->context($connection, $pdo);
                $eventId = $item['source']['espn_event_id'] ?? null;
                if (! $item['is_final'] || (! is_string($eventId) && ! is_int($eventId)) || preg_match('/\A[0-9]{1,32}\z/D', (string) $eventId) !== 1) {
                    throw new EloAdmissionRefused('cfb_final_start_requires_existing_final_provider_identity', [], []);
                }
                $this->observation->sourceFacts($item['source']);
                $budget->reference();
                $payload = $this->provider->getGame((string) $eventId);
                $budget->remaining();
                $this->context($connection, $pdo);
                if (! is_array($payload)) {
                    throw new EloAdmissionRefused('cfb_final_start_acquisition_unavailable_or_refused', [], []);
                }
                $existing = null;
                $raw = $item['source']['kickoff_observation'] ?? null;
                if (is_string($raw)) {
                    try {
                        $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
                        $existing = is_array($decoded) ? $decoded : null;
                    } catch (Throwable) {
                        // The exact malformed preimage remains visible in the explicit review plan.
                    }
                }
                $proposed = $this->observation->propose($item['source'], $payload, $existing);
                unset($payload);
                $item['proposed_observation'] = $proposed;
                $sameReceipt = is_array($existing) && $this->hasher->encode($existing) === $this->hasher->encode($proposed);
                $item['operation'] = $sameReceipt && $this->observation->carriersMatch($item['source'], $proposed)
                    ? 'unchanged' : 'review_required';
                $items[] = $item;
            }
        } catch (Throwable $caught) {
            $error = $caught;
        } finally {
            $active = $this->provider->swapRefreshBudget($prior);
        }
        if ($error !== null) {
            throw $error;
        }
        if ($active !== $budget) {
            throw new EloAdmissionRefused('cfb_final_start_acquisition_owner_changed', [], []);
        }
        $this->context($connection, $pdo);
        if ($this->target($connection) !== $target) {
            throw new EloAdmissionRefused('cfb_final_start_database_target_changed', [], []);
        }
        $this->context($connection, $pdo);
        $plan = ['schema' => 'cfb-final-start-recovery-plan-v1', 'status' => 'review_required_no_apply_available',
            'clock_policy' => CfbFinalStartObservation::POLICY, 'database_target' => $target, 'created_at_utc' => $started->format('Y-m-d\TH:i:s.u\Z'),
            'review_expires_at_utc' => $started->addMinutes(10)->format('Y-m-d\TH:i:s.u\Z'),
            'requested_ids' => $inspected['requested_ids'], 'items' => $items,
            'historical_pregame_availability' => false, 'apply_available' => false];
        $plan['plan_hash'] = $this->hasher->hash($plan);

        return $plan;
    }

    private function target(Connection $connection): array
    {
        if ($connection->getDriverName() === 'mysql') {
            $actual = $connection->selectOne('SELECT DATABASE() AS database_name, @@server_uuid AS server_uuid', [], false);
            if (! is_string($actual->database_name ?? null) || ! is_string($actual->server_uuid ?? null)) {
                throw new EloAdmissionRefused('cfb_final_start_database_target_unavailable', [], []);
            }

            return ['driver' => 'mysql', 'database' => $actual->database_name, 'server_uuid' => $actual->server_uuid];
        }

        return ['driver' => 'sqlite', 'database' => $connection->getDatabaseName()];
    }

    private function context(Connection $connection, PDO $pdo): void
    {
        if (DB::connection() !== $connection || $connection->getPdo() !== $pdo
            || $connection->transactionLevel() !== 0 || $pdo->inTransaction()
            || ! in_array($connection->getDriverName(), ['mysql', 'sqlite'], true)) {
            throw new EloAdmissionRefused('cfb_final_start_requires_standalone_read_only_context', [], []);
        }
    }

    private function ids(array $ids): array
    {
        if (count($ids) < 1 || count($ids) > self::LIMIT) {
            throw new EloAdmissionRefused('cfb_final_start_requires_bounded_explicit_ids', [], ['explicit_ids' => self::LIMIT]);
        }
        $result = [];
        foreach ($ids as $id) {
            if ((! is_int($id) && ! is_string($id)) || preg_match('/\A[1-9][0-9]{0,18}\z/D', (string) $id) !== 1
                || (string) (int) $id !== (string) $id || (int) $id < 1 || isset($result[(int) $id])) {
                throw new EloAdmissionRefused('cfb_final_start_invalid_or_duplicate_id', [], []);
            }
            $result[(int) $id] = true;
        }
        $ids = array_keys($result);
        sort($ids, SORT_NUMERIC);

        return $ids;
    }
}
