<?php

namespace App\Services\CFB\Elo;

use App\DataTransferObjects\ESPN\GameData;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Models\SportEvent;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Sports\SportEventIdentitySynchronizer;
use Closure;
use Illuminate\Support\Facades\DB;

/** Provider I/O occurs between preflight and a fresh Release -> Event -> Game write fence. */
final class CfbGameProducerCoordinator
{
    public function __construct(
        private readonly CfbEloContextResolver $contexts,
        private readonly CfbCurrentReleaseAuthority $authority,
        private readonly CfbProducerClockReconciliation $clocks,
        private readonly CfbFinalStartObservation $observations,
        private readonly CanonicalPayloadHasher $hasher,
        private readonly SportEventIdentitySynchronizer $identity,
    ) {}

    public function preflight(): void
    {
        $this->contexts->resolve();
    }

    /** Only the actual original provider response may support a changed receipt. */
    public function mutateAndSync(Game $game, array $payload, string $producer, Closure $mutate, ?bool $reportedNeutralSite = null): SportEvent
    {
        $context = $this->contexts->resolve();
        $operation = function () use ($game, $payload, $producer, $mutate, $reportedNeutralSite): SportEvent {
            $connection = DB::connection();
            $pdo = $connection->getPdo();
            if ($game->getConnection() !== $connection) {
                throw new EloAdmissionRefused('cfb_clock_producer_store_mismatch', [], []);
            }
            $expectedClock = null;
            $event = $this->identity->mutateAndSync('cfb', $game, function (Game $locked) use ($payload, $producer, $mutate, &$expectedClock): void {
                $original = $locked->getAttributes();
                $before = $original;
                $raw = $before['kickoff_observation'] ?? null;
                $receipt = is_string($raw) && strlen($raw) <= CfbFinalStartObservation::MAX_SERIALIZED_BYTES
                    ? json_decode($raw, true, 8) : null;
                $teams = [];
                if (is_array($receipt) && ($receipt['version'] ?? null) === 2) {
                    $teams = $this->currentTeams($locked);
                    $before = $this->withTeams($before, $teams);
                    $this->observations->validateReceipt($before, $receipt);
                    if (! $this->observations->carriersMatch($before, $receipt)) {
                        throw new EloAdmissionRefused('cfb_clock_producer_existing_carriers_require_reconciliation', [], []);
                    }
                }
                $mutate($locked);
                $locked->refresh();
                $next = $this->withTeams($locked->getAttributes(), $teams);
                // The schedule caller deliberately ignores final-game payloads. Preserve that
                // no-op only after proving its callback left every stored Game fact unchanged.
                $finalScheduleSkip = $producer === 'schedule'
                    && in_array($original['status'] ?? null, GameData::finalStatuses(), true);
                if ($finalScheduleSkip && $locked->getAttributes() !== $original) {
                    throw new EloAdmissionRefused('cfb_clock_final_schedule_skip_wrote_game', [], []);
                }
                $incoming = ['game_date' => substr((string) $locked->getRawOriginal('game_date'), 0, 10),
                    'game_time' => $locked->getRawOriginal('game_time'), 'kickoff_observation' => $locked->kickoff_observation];
                $expectedClock = $finalScheduleSkip ? $incoming
                    : $this->clocks->reconcile($before, $next, $incoming, $producer, $payload);
                if (! $finalScheduleSkip) {
                    $locked->forceFill($expectedClock)->saveQuietly();
                }
            }, $reportedNeutralSite);
            // Final event synchronization cannot silently replace the receipt just acknowledged.
            $query = $connection->table('cfb_games')->where('id', $game->id)
                ->select(['game_date', 'game_time', 'kickoff_observation'])->limit(2);
            $statement = $pdo->prepare($query->toSql());
            $statement->execute($connection->prepareBindings($query->getBindings()));
            $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
            if (count($rows) !== 1 || ! is_array($expectedClock)
                || substr((string) $rows[0]['game_date'], 0, 10) !== $expectedClock['game_date']
                || $rows[0]['game_time'] !== $expectedClock['game_time']
                || $this->hasher->encode(($rows[0]['kickoff_observation'] === null ? null : json_decode($rows[0]['kickoff_observation'], true, 8, JSON_THROW_ON_ERROR)))
                    !== $this->hasher->encode($expectedClock['kickoff_observation'])) {
                throw new EloAdmissionRefused('cfb_clock_producer_final_receipt_changed', [], []);
            }

            return $event;
        };

        return $context === null ? $this->authority->runLegacy($operation)
            : $this->authority->runPrepared($this->authority->prepare($context->expectation->toArray(), $context->profile), $operation);
    }

    /** New provider rows retain ordinary v1 evidence; this path never creates a late-final receipt. */
    public function createAndSync(array $attributes, ?bool $reportedNeutralSite = null): Game
    {
        if (data_get($attributes, 'kickoff_observation.version') === 2) {
            throw new EloAdmissionRefused('cfb_clock_producer_cannot_create_recovery_receipt', [], []);
        }
        $context = $this->contexts->resolve();
        $operation = fn (): Game => $this->identity->createAndSync('cfb', Game::class, $attributes, $reportedNeutralSite);

        return $context === null ? $this->authority->runLegacy($operation)
            : $this->authority->runPrepared($this->authority->prepare($context->expectation->toArray(), $context->profile), $operation);
    }

    /** Team identities come from the current owning source fence, never cached relations. */
    private function currentTeams(Game $game): array
    {
        $connection = $game->getConnection();
        $pdo = $connection->getPdo();
        $depth = $connection->transactionLevel();
        $model = new Team;
        if ($model->getConnection() !== $connection || $depth < 1 || ! $pdo->inTransaction()) {
            throw new EloAdmissionRefused('cfb_clock_producer_store_mismatch', [], []);
        }
        $query = $connection->table($model->getTable())->whereIn('id', [$game->home_team_id, $game->away_team_id])
            ->select(['id', 'espn_id'])->orderBy('id')->sharedLock()->limit(3);
        $statement = $pdo->prepare($query->toSql());
        $statement->execute($connection->prepareBindings($query->getBindings()));
        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
        if ($connection->getRawPdo() !== $pdo || $connection->transactionLevel() !== $depth || ! $pdo->inTransaction() || count($rows) !== 2) {
            throw new EloAdmissionRefused('cfb_clock_producer_current_teams_unavailable', [], []);
        }

        return array_column($rows, 'espn_id', 'id');
    }

    private function withTeams(array $source, array $teams): array
    {
        return [...$source, 'home_provider_team_id' => $teams[$source['home_team_id'] ?? ''] ?? null,
            'away_provider_team_id' => $teams[$source['away_team_id'] ?? ''] ?? null];
    }
}
