<?php

namespace App\Services\CFB\Elo;

use App\Exceptions\EloAdmissionRefused;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Sports\Elo\EloSqlClockPolicy;
use App\Services\Sports\Elo\EloWriteTargetIdentity;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PDO;

/** Adds physical Event evidence to a review document; never approval or write authority. */
final class CfbFinalStartLinkedReview
{
    public const EVENT_FIELDS = ['id' => 32, 'public_id' => 32, 'sport' => 64, 'season' => 32,
        'season_type' => 80, 'week' => 32, 'starts_at' => 32, 'name' => 1024,
        'short_name' => 1024, 'status' => 200, 'neutral_site' => 32, 'created_at' => 32, 'updated_at' => 32];

    public function __construct(private readonly CfbFinalStartRecoveryPlanner $planner,
        private readonly CfbFinalStartPlanAdmission $admission,
        private readonly CanonicalPayloadHasher $hasher,
        private readonly EloWriteTargetIdentity $targets,
        private readonly EloSqlClockPolicy $clocks) {}

    public function capture(array $plan, string $expectedHash): array
    {
        $plan = $this->admission->validate($plan, $expectedHash);
        $connection = DB::connection();
        $pdo = $connection->getPdo();
        $this->owner($connection, $pdo);
        $clock = $this->clocks->capturePrimary($connection);
        $this->owner($connection, $pdo);
        $target = $this->targets->describeOwned($connection, $pdo);
        $legacy = $plan['database_target'];
        $physical = ['driver' => $connection->getDriverName(), 'database' => $connection->getDatabaseName()];
        if ($physical['driver'] === 'mysql') {
            $row = $pdo->query('SELECT DATABASE() AS database_name, @@server_uuid AS server_uuid')->fetch(PDO::FETCH_ASSOC);
            $physical['database'] = $row['database_name'];
            $physical['server_uuid'] = $row['server_uuid'];
        }
        $this->owner($connection, $pdo);
        if ($legacy['driver'] !== $physical['driver'] || $legacy['database'] !== $physical['database']
            || ($legacy['driver'] === 'mysql' && strtolower($legacy['server_uuid']) !== strtolower($physical['server_uuid']))) {
            $this->refuse('cfb_final_start_linked_review_target_changed');
        }
        $current = $this->planner->inspect($plan['requested_ids']);
        $this->owner($connection, $pdo);
        foreach ($current['items'] as $offset => $item) {
            if (! hash_equals($plan['items'][$offset]['source_preimage_hash'], $item['source_preimage_hash'])) {
                $this->refuse('cfb_final_start_linked_review_game_changed');
            }
        }
        $events = [];
        foreach ($plan['items'] as $item) {
            $id = $item['source']['sport_event_id'];
            $source = null;
            if ($id !== null) {
                $bytes = $connection->getDriverName() === 'mysql' ? 'OCTET_LENGTH' : 'length';
                $query = $connection->table('sport_events')->select([])->where('id', $id)->limit(2);
                $oversized = [];
                foreach (self::EVENT_FIELDS as $field => $limit) {
                    $column = $connection->getQueryGrammar()->wrap($field);
                    $query->selectRaw("CASE WHEN {$column} IS NULL OR {$bytes}({$column}) <= {$limit} THEN {$column} ELSE NULL END AS {$column}");
                    $oversized[] = "({$column} IS NOT NULL AND {$bytes}({$column}) > {$limit})";
                }
                $query->selectRaw('CASE WHEN '.implode(' OR ', $oversized).' THEN 1 ELSE 0 END AS review_oversized');
                // Physical PDO rows bypass hydration and Laravel query callbacks.
                $statement = $pdo->prepare($query->toSql());
                $statement->execute($connection->prepareBindings($query->getBindings()));
                $found = $statement->fetchAll(PDO::FETCH_ASSOC);
                $this->owner($connection, $pdo);
                if (count($found) !== 1 || (int) $found[0]['review_oversized'] !== 0
                    || $found[0]['sport'] !== 'cfb' || (string) $found[0]['id'] !== (string) $id) {
                    $this->refuse('cfb_final_start_linked_review_event_unavailable');
                }
                $source = array_intersect_key($found[0], self::EVENT_FIELDS);
            }
            $events[] = ['game_id' => $item['source']['id'], 'event_source' => $source,
                'event_source_hash' => $this->hasher->hash($source)];
        }
        $this->owner($connection, $pdo);
        if ($this->targets->describeOwned($connection, $pdo) !== $target) {
            $this->refuse('cfb_final_start_linked_review_target_changed');
        }
        $this->owner($connection, $pdo);
        $this->clocks->assertUnchanged($clock, $connection);
        $this->admission->validate($plan, $expectedHash);
        $review = ['schema' => 'cfb-final-start-linked-review-v1', 'original_plan' => $plan,
            'write_target' => $target, 'sql_clock_policy' => $clock->portablePolicy(), 'event_sources' => $events,
            'review_expires_at_utc' => $plan['review_expires_at_utc'],
            'historical_pregame_availability' => false, 'apply_available' => false];
        $review['review_hash'] = $this->hasher->hash($review);
        if (strlen($this->hasher->encode($review)) > 131072) {
            $this->refuse('cfb_final_start_linked_review_budget');
        }

        return $review;
    }

    private function owner(Connection $connection, PDO $pdo): void
    {
        if (DB::connection() !== $connection || $connection->getRawPdo() !== $pdo
            || $connection->getTablePrefix() !== '' || $connection->transactionLevel() !== 0 || $pdo->inTransaction()
            || ! in_array($connection->getDriverName(), ['mysql', 'sqlite'], true)) {
            $this->refuse('cfb_final_start_linked_review_requires_fresh_owner');
        }
    }

    private function refuse(string $reason): never
    {
        throw new EloAdmissionRefused($reason, [], []);
    }
}
