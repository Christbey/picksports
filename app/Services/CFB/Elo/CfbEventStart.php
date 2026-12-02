<?php

namespace App\Services\CFB\Elo;

use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Support\CFB\CfbGameStart;
use Carbon\CarbonImmutable;

/** Canonical Event projection only; late-final evidence does not enter the live v1 reader. */
final class CfbEventStart
{
    public function __construct(private readonly CfbFinalStartObservation $observations) {}

    public function for(Game $game): ?CarbonImmutable
    {
        $raw = $game->getAttributes()['kickoff_observation'] ?? null;
        $receipt = is_string($raw) && strlen($raw) <= CfbFinalStartObservation::MAX_SERIALIZED_BYTES
            ? json_decode($raw, true, 8) : null;
        if (! is_array($receipt) || ($receipt['version'] ?? null) !== 2) {
            return CfbGameStart::for($game);
        }

        $connection = $game->getConnection();
        $pdo = $connection->getPdo();
        $depth = $connection->transactionLevel();
        if ($depth < 1 || ! $pdo->inTransaction() || (new Team)->getConnection() !== $connection) {
            $this->refuse();
        }
        $query = $connection->table((new Team)->getTable())->whereIn('id', [$game->home_team_id, $game->away_team_id])
            ->select(['id', 'espn_id'])->orderBy('id')->sharedLock()->limit(3);
        $statement = $pdo->prepare($query->toSql());
        $statement->execute($connection->prepareBindings($query->getBindings()));
        $teams = $statement->fetchAll(\PDO::FETCH_ASSOC);
        if ($connection->getRawPdo() !== $pdo || $connection->transactionLevel() !== $depth || ! $pdo->inTransaction()
            || count($teams) !== 2) {
            $this->refuse();
        }
        $teams = array_column($teams, 'espn_id', 'id');
        $source = [...$game->getAttributes(), 'home_provider_team_id' => $teams[$game->home_team_id] ?? null,
            'away_provider_team_id' => $teams[$game->away_team_id] ?? null];
        $this->observations->validateReceipt($source, $receipt);
        foreach ($this->observations->sourceFacts($source) as $key => $value) {
            if ($receipt['facts'][$key] !== $value) {
                $this->refuse();
            }
        }
        if (! $this->observations->carriersMatch($source, $receipt)) {
            $this->refuse();
        }

        return CarbonImmutable::parse($receipt['facts']['kickoff_utc'])->utc();
    }

    private function refuse(): never
    {
        throw new EloAdmissionRefused('cfb_event_recovered_clock_requires_reconciliation', [], []);
    }
}
