<?php

namespace App\Services\CFB\Elo;

use App\Exceptions\EloAdmissionRefused;
use Closure;
use Illuminate\Database\Connection;
use PDO;

/** Physical bounded source cohort. Every read is current and every lock order is explicit. */
final class CfbFinalStartRecoverySources
{
    public function locked(Connection $connection, PDO $pdo, array $preview, Closure $owner): array
    {
        $plan = $preview['linked_review']['original_plan'];
        $eventIds = array_values(array_filter(array_column(array_column($preview['linked_review']['event_sources'], 'event_source'), 'id')));
        sort($eventIds, SORT_NUMERIC);
        $events = $this->rows($connection, $pdo, 'sport_events', CfbFinalStartLinkedReview::EVENT_FIELDS, $eventIds, 'exclusive', $owner);
        $gameFields = [...CfbFinalStartRecoveryPlanner::GAME_FIELDS, 'created_at' => 32, 'updated_at' => 32];
        $games = $this->rows($connection, $pdo, 'cfb_games', $gameFields, $plan['requested_ids'], 'exclusive', $owner);
        $teamIds = [];
        foreach ($plan['items'] as $item) {
            $teamIds[] = $item['source']['home_team_id'];
            $teamIds[] = $item['source']['away_team_id'];
        }
        $teamIds = array_values(array_unique($teamIds));
        sort($teamIds, SORT_NUMERIC);
        $teams = $this->rows($connection, $pdo, 'cfb_teams', ['id' => 32, 'espn_id' => 32], $teamIds, 'shared', $owner);
        if ($eventIds !== []) {
            $query = $connection->table('cfb_games')->select(['id', 'sport_event_id'])->whereIn('sport_event_id', $eventIds)->orderBy('id')->limit(11)->sharedLock();
            $statement = $pdo->prepare($query->toSql());
            $statement->execute($connection->prepareBindings($query->getBindings()));
            $members = $statement->fetchAll(PDO::FETCH_ASSOC);
            $owner();
            $expectedMembers = [];
            foreach ($plan['items'] as $item) {
                if ($item['source']['sport_event_id'] !== null) {
                    $expectedMembers[(int) $item['source']['id']] = (int) $item['source']['sport_event_id'];
                }
            }
            $actual = [];
            foreach ($members as $member) {
                $actual[(int) $member['id']] = (int) $member['sport_event_id'];
            }
            if ($actual !== $expectedMembers) {
                $this->refuse();
            }
        }
        $times = [];
        foreach ($games as $id => &$game) {
            $times[$id] = ['created_at' => $game['created_at'], 'updated_at' => $game['updated_at']];
            unset($game['created_at'], $game['updated_at']);
            $game['home_provider_team_id'] = $teams[$game['home_team_id']]['espn_id'] ?? null;
            $game['away_provider_team_id'] = $teams[$game['away_team_id']]['espn_id'] ?? null;
        }
        unset($game);

        return ['games' => $games, 'events' => $events, 'game_timestamps' => $times];
    }

    private function rows(Connection $connection, PDO $pdo, string $table, array $fields, array $ids, string $lock, Closure $owner): array
    {
        $owner();
        if ($ids === []) {
            return [];
        }
        if (count($ids) > 20 || count($ids) !== count(array_unique($ids))) {
            $this->refuse();
        }
        $bytes = $connection->getDriverName() === 'mysql' ? 'OCTET_LENGTH' : 'length';
        $query = $connection->table($table)->select([])->whereIn('id', $ids)->orderBy('id')->limit(21);
        $oversized = [];
        foreach ($fields as $field => $cap) {
            $column = $connection->getQueryGrammar()->wrap($field);
            $query->selectRaw("CASE WHEN {$column} IS NULL OR {$bytes}({$column}) <= {$cap} THEN {$column} ELSE NULL END AS {$column}");
            $oversized[] = "({$column} IS NOT NULL AND {$bytes}({$column}) > {$cap})";
        }
        $query->selectRaw('CASE WHEN '.implode(' OR ', $oversized).' THEN 1 ELSE 0 END AS recovery_oversized');
        $lock === 'exclusive' ? $query->lockForUpdate() : $query->sharedLock();
        $statement = $pdo->prepare($query->toSql());
        $statement->execute($connection->prepareBindings($query->getBindings()));
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $owner();
        if (count($rows) !== count($ids)) {
            $this->refuse();
        }
        $result = [];
        foreach ($rows as $row) {
            if ((int) $row['recovery_oversized'] !== 0) {
                $this->refuse();
            }
            unset($row['recovery_oversized']);
            $result[(int) $row['id']] = $row;
        }

        return $result;
    }

    public function update(Connection $connection, PDO $pdo, string $table, int $id, array $patch, Closure $owner): void
    {
        $owner();
        $allowed = $table === 'cfb_games' ? ['game_date', 'game_time', 'kickoff_observation'] : ($table === 'sport_events' ? ['starts_at'] : []);
        if ($allowed === [] || array_diff(array_keys($patch), $allowed) !== []) {
            $this->refuse();
        }
        if ($patch === []) {
            return;
        }
        foreach ($patch as $value) {
            if (! is_string($value) || strlen($value) > 1024) {
                $this->refuse();
            }
        }
        $columns = array_map(fn ($field) => $connection->getQueryGrammar()->wrap($field).' = ?', array_keys($patch));
        $statement = $pdo->prepare('UPDATE '.$connection->getQueryGrammar()->wrapTable($table).' SET '.implode(', ', $columns).' WHERE id = ?');
        if ($statement->execute([...array_values($patch), $id]) !== true || $statement->rowCount() !== 1) {
            $this->refuse();
        }
        $owner();
    }

    private function refuse(): never
    {
        throw new EloAdmissionRefused('cfb_final_start_locked_source_changed', [], []);
    }
}
