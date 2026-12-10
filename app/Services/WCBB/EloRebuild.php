<?php

namespace App\Services\WCBB;

use App\Actions\WCBB\CalculateElo;
use App\DataTransferObjects\ESPN\GameData;
use App\Exceptions\EloAdmissionRefused;
use App\Models\WCBB\EloRating;
use App\Models\WCBB\Game;
use App\Models\WCBB\Team;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Sports\Elo\EloEligibilityPolicy;
use App\Services\Sports\Elo\EloFixedScale;
use App\Services\Sports\Elo\EloLegacyPersistence;
use App\Services\Sports\Elo\EloLegacySourceAdmission;
use App\Services\Sports\Elo\EloSourceClock;
use App\Services\Sports\Elo\EloSqlClockPolicy;
use App\Services\Sports\Elo\EloWriteTargetIdentity;
use App\Support\ESPN\ObservedStatValue;
use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\TransactionCommitting;
use PDO;

/** Reviewed replacement of one unmanaged WCBB season, never managed admission or forecast regeneration. */
class EloRebuild
{
    public function __construct(
        private readonly CanonicalPayloadHasher $hasher,
        private readonly EloLegacyPersistence $persistence,
        private readonly EloFixedScale $decimals,
    ) {}

    public function inspect(int $season): array
    {
        return $this->run($season, null, null);
    }

    public function apply(int $season, string $fingerprint, string $reviewReference): array
    {
        $this->need(preg_match('/\A[a-f0-9]{64}\z/D', $fingerprint) === 1
            && trim($reviewReference) !== '' && strlen($reviewReference) <= 191, 'review_required');

        return $this->run($season, $fingerprint, $reviewReference);
    }

    private function run(int $season, ?string $fingerprint, ?string $reviewReference): array
    {
        $this->need($season >= 1901 && $season <= (int) now()->year + 1, 'season');
        $connection = (new Team)->getConnection();
        $pdo = $connection->getPdo();
        $this->need($connection->transactionLevel() === 0 && ! $pdo->inTransaction(), 'standalone_entry');
        $clocks = app(EloSqlClockPolicy::class);
        $clock = $clocks->capture($connection);
        $expectedPost = null;
        $work = function () use ($connection, $pdo, $season, $fingerprint, $reviewReference, $clocks, $clock, &$expectedPost): array {
            $clocks->assertUnchanged($clock, $connection);
            $frame = $this->frame($connection, $pdo, $season);
            $candidate = $this->candidate($frame, $season);
            $report = $candidate['report'];
            if ($fingerprint === null) {
                return $report;
            }
            $this->need(hash_equals($report['fingerprint'], $fingerprint), 'fingerprint_changed');
            // Recompute the complete preview from the final locked preimages before the first write.
            $this->need($this->candidate($this->frame($connection, $pdo, $season), $season)['report'] === $report, 'source_changed');
            $deleted = $connection->table('wcbb_elo_ratings')->where('season', $season)->delete();
            $this->need($deleted === $frame['history']->where('season', $season)->count(), 'delete_acknowledgement');
            $prototype = (new EloRating)->setConnection($connection->getName());
            foreach ($candidate['rows'] as $row) {
                $this->persistence->history($prototype, $connection,
                    ['team_id' => $row['team_id'], 'game_id' => $row['game_id']],
                    array_diff_key($row, array_flip(['team_id', 'game_id'])), insertOnly: true);
            }
            foreach ($report['team_ratings'] as $id => $rating) {
                $this->persistence->updateRating(clone $frame['teams'][$id], $rating, $connection);
            }
            $after = $this->frame($connection, $pdo, $season);
            $this->verifyReplacement($frame, $after, $candidate, $season);
            $clocks->assertUnchanged($clock, $connection);
            $this->need($connection->getRawPdo() === $pdo && $connection->transactionLevel() === 1 && $pdo->inTransaction(), 'owner_changed');

            $expectedPost = $this->projection($after);

            return [...$report, 'applied' => true, 'mutation' => true, 'review_reference' => $reviewReference,
                'deleted_history_rows' => $deleted, 'inserted_history_rows' => count($candidate['rows']),
                'postimage_sha256' => $this->hasher->hash($expectedPost)];
        };
        $run = fn (): array => app(EloLegacySourceAdmission::class)->runOwned($connection, $pdo, $work);
        $result = $fingerprint === null ? $run() : $this->sealedCommit($connection, function () use ($connection, $pdo, $season, $clocks, $clock, &$expectedPost): void {
            $this->need($expectedPost !== null && $this->hasher->hash($this->rawProjection($connection, $pdo, $season, $expectedPost, 1)) === $this->hasher->hash($expectedPost), 'committing_postimage_changed');
            $clocks->assertUnchanged($clock, $connection);
        }, $run);
        $this->need($connection->getRawPdo() === $pdo && $connection->transactionLevel() === 0 && ! $pdo->inTransaction(), 'commit_owner_changed');
        if ($fingerprint !== null) {
            // A mismatch after commit is an uncertain result requiring independent readback, never an automatic retry.
            $post = $this->rawProjection($connection, $pdo, $season, $expectedPost, 0);
            $this->need($this->hasher->hash($post) === $result['postimage_sha256'], 'postcommit_readback_changed');
        }

        return $result;
    }

    private function frame(Connection $connection, PDO $pdo, int $season): array
    {
        $this->need($connection->getRawPdo() === $pdo && $connection->transactionLevel() === 1 && $pdo->inTransaction(), 'owner_changed');
        $gate = $connection->table('sport_elo_writer_gates')->where('sport', 'wcbb')->lockForUpdate()->first();
        $this->need($gate !== null && $gate->mode === 'disabled' && (int) $gate->generation === 0, 'managed_state');
        $gates = $connection->table('sport_elo_writer_gates')->orderBy('sport')->get();
        foreach (['sport_elo_season_initializations', 'sport_elo_entity_heads', 'sport_elo_applications', 'sport_elo_legacy_rollovers'] as $table) {
            $this->need(! $connection->table($table)->where('sport', 'wcbb')->exists(), 'managed_state');
        }
        $games = Game::on($connection->getName())->whereIn('season', [$season - 1, $season])->orderBy('id')
            ->lockForUpdate()->limit(20001)->get(['id', 'espn_event_id', 'season', 'season_type', 'week', 'game_date', 'game_time',
                'status', 'home_team_id', 'away_team_id', 'home_score', 'away_score', 'neutral_site']);
        $this->need($games->count() <= 20000, 'game_bound');
        $teams = Team::on($connection->getName())->orderBy('id')->lockForUpdate()->limit(1001)->get()->keyBy('id');
        $this->need($teams->count() <= 1000, 'team_bound');
        $history = EloRating::on($connection->getName())->orderBy('id')->lockForUpdate()->limit(50001)->get();
        $this->need($history->count() <= 50000, 'history_bound');

        return compact('games', 'teams', 'history', 'gates');
    }

    private function candidate(array $frame, int $season): array
    {
        $games = $frame['games']->keyBy('id');
        $ids = $games->where('season', $season)->flatMap(fn (Game $g): array => [$g->home_team_id, $g->away_team_id])
            ->filter(fn ($id): bool => $id !== null)->map(fn ($id): int => (int) $id)->unique()->sort()->values()->all();
        $this->need($ids !== [] && count($ids) <= 1000 && ! array_diff($ids, $frame['teams']->keys()->all()), 'participant_registry');
        $history = $frame['history'];
        $priorRows = $history->where('season', $season - 1);
        $pairGroups = $priorRows->groupBy('game_id');
        $priorByTeam = $priorRows->groupBy('team_id');
        $baselines = $ratings = $anchors = [];
        foreach ($ids as $id) {
            $prior = $priorByTeam[$id] ?? collect();
            $rating = 1500;
            $anchor = null;
            if ($prior->isNotEmpty()) {
                $lastDay = $prior->max(fn (EloRating $h): string => (string) $h->getRawOriginal('game_date'));
                foreach ($prior->filter(fn (EloRating $h): bool => (string) $h->getRawOriginal('game_date') === $lastDay) as $row) {
                    $game = $games[$row->game_id] ?? null;
                    $this->need($game !== null && (int) $game->season === $season - 1, 'prior_source_season');
                    $time = EloSourceClock::observed($game)->format('Y-m-d H:i:s.u');
                    $this->need($anchor === null || $time !== $anchor['time'], 'prior_clock_tie');
                    if ($anchor === null || $time > $anchor['time']) {
                        $anchor = ['time' => $time, 'history_id' => (int) $row->id, 'game_id' => (int) $game->id];
                    }
                }
                $game = $games[$anchor['game_id']];
                $this->observed($game);
                $pair = $pairGroups[$anchor['game_id']] ?? collect();
                $this->need($pair->count() === 2 && $pair->pluck('team_id')->map(fn ($v): int => (int) $v)->sort()->values()->all()
                    === collect([(int) $game->home_team_id, (int) $game->away_team_id])->sort()->values()->all(), 'prior_pair');
                foreach ($pair as $member) {
                    $this->decimals->rating($member->getRawOriginal('elo_rating'));
                    $this->need((int) $member->season === $season - 1
                        && substr((string) $member->getRawOriginal('game_date'), 0, 10) === substr((string) $game->getRawOriginal('game_date'), 0, 10), 'prior_history_date');
                }
                $closing = (float) $this->decimals->rating($prior->firstWhere('id', $anchor['history_id'])->getRawOriginal('elo_rating'));
                $rating = (int) round($closing + 0.3 * (1500 - $closing));
                $anchors[$id] = $anchor;
            }
            $baselines[] = ['team_id' => $id, 'prior_history_id' => $anchor['history_id'] ?? null, 'initial_rating' => $rating];
            $ratings[$id] = $rating;
        }
        $eligibility = app(EloEligibilityPolicy::class);
        $ordered = [];
        foreach ($games as $game) {
            if (! in_array($game->status, GameData::finalStatuses(), true)) {
                continue;
            }
            if ((int) $game->season === $season - 1) {
                foreach ([(int) $game->home_team_id, (int) $game->away_team_id] as $id) {
                    if (! isset($anchors[$id]) || substr((string) $game->getRawOriginal('game_date'), 0, 10) < substr($anchors[$id]['time'], 0, 10)) {
                        continue;
                    }
                    $time = EloSourceClock::observed($game)->format('Y-m-d H:i:s.u');
                    if ($time <= $anchors[$id]['time']) {
                        continue; // Prior closers are deliberately opaque; old eligibility labels are not rewritten.
                    }
                    $this->need($eligibility->classify('wcbb', $game->getRawOriginal('season_type')) === 'excluded', 'uncovered_prior_final');
                }
            } elseif ($eligibility->classify('wcbb', $game->getRawOriginal('season_type')) !== 'excluded') {
                $this->need($eligibility->classify('wcbb', $game->getRawOriginal('season_type')) === 'competitive', 'current_eligibility');
                $ordered[] = ['game' => $game, 'time' => $this->observed($game, requireNeutral: true)];
            }
        }
        usort($ordered, fn (array $a, array $b): int => $a['time'] <=> $b['time']);
        $calculator = new CalculateElo;
        $last = $rows = [];
        foreach ($ordered as ['game' => $game, 'time' => $time]) {
            $home = (int) $game->home_team_id;
            $away = (int) $game->away_team_id;
            $this->need(isset($ratings[$home], $ratings[$away]) && (! isset($last[$home]) || $last[$home] < $time)
                && (! isset($last[$away]) || $last[$away] < $time), 'participant_clock_overlap');
            $changes = $calculator->previewChanges($game, $ratings[$home], $ratings[$away]);
            foreach ([[$home, 'home'], [$away, 'away']] as [$id, $side]) {
                $ratings[$id] = $changes[$side.'_new_elo'];
                $last[$id] = $time;
                $rows[] = ['team_id' => $id, 'game_id' => (int) $game->id, 'season' => $season,
                    'game_date' => substr((string) $game->getRawOriginal('game_date'), 0, 10),
                    'elo_rating' => $ratings[$id], 'elo_change' => $changes[$side.'_change']];
            }
        }
        $playedTeams = array_unique(array_merge(...array_map(fn ($v): array => [(int) $v['game']->home_team_id, (int) $v['game']->away_team_id], $ordered)));
        $configuration = $this->hasher->hash(['version' => 'wcbb-reviewed-prior-rebuild-v1', 'elo' => config('wcbb.elo'),
            'types' => config('wcbb.season.types'), 'default' => 1500, 'regression' => '0.3000000', 'code' => config('app.code_version')]);
        $target = app(EloWriteTargetIdentity::class)->describeOwned((new Team)->getConnection(), (new Team)->getConnection()->getPdo());
        $report = ['schema' => 'wcbb-elo-rebuild-v1', 'season' => $season, 'target_fingerprint' => $target['fingerprint'],
            'configuration_hash' => $configuration, 'team_count' => count($ids), 'prior_closers' => count($anchors),
            'default_teams' => count($ids) - count($anchors), 'prior_closers_without_target_final' => array_values(array_diff(array_keys($anchors), $playedTeams)), 'game_count' => count($ordered), 'history_rows' => count($rows),
            'baselines' => $baselines, 'team_ratings' => $ratings, 'games' => array_map(fn ($v): int => (int) $v['game']->id, $ordered),
            'source_preimage_sha256' => $this->hasher->hash($this->projection($frame)), 'mutation' => false];
        $report['fingerprint'] = $this->hasher->hash($report);

        return ['report' => $report, 'rows' => $rows];
    }

    private function observed(?Game $game, bool $requireNeutral = false): string
    {
        $this->need($game !== null && in_array($game->status, GameData::finalStatuses(), true)
            && $game->home_team_id && $game->away_team_id && $game->home_team_id !== $game->away_team_id, 'observed_participants');
        ObservedStatValue::integer($game->getRawOriginal('home_score'));
        ObservedStatValue::integer($game->getRawOriginal('away_score'));
        if ($requireNeutral) {
            $this->need(in_array($game->getRawOriginal('neutral_site'), [0, 1, '0', '1', true, false], true), 'current_neutral_unobserved');
        }

        return EloSourceClock::observed($game)->format('Y-m-d H:i:s.u');
    }

    private function projection(array $frame): array
    {
        return array_map(fn ($rows): array => $rows->map(fn ($row): array => $row instanceof Model ? $row->getRawOriginal() : (array) $row)->values()->all(), $frame);
    }

    private function verifyReplacement(array $before, array $after, array $candidate, int $season): void
    {
        foreach (['games', 'gates'] as $key) {
            $this->need($this->hasher->hash($this->projection([$key => $before[$key]])) === $this->hasher->hash($this->projection([$key => $after[$key]])), 'unowned_source_changed');
        }
        $old = $before['history']->where('season', '!=', $season);
        $retained = $after['history']->where('season', '!=', $season);
        $this->need($this->hasher->hash($this->projection(['history' => $old])) === $this->hasher->hash($this->projection(['history' => $retained])), 'other_history_changed');
        $this->need($before['teams']->keys()->all() === $after['teams']->keys()->all(), 'team_registry_changed');
        foreach ($after['teams'] as $id => $team) {
            $expected = $before['teams'][$id]->getRawOriginal();
            $actual = $team->getRawOriginal();
            if (isset($candidate['report']['team_ratings'][$id])) {
                $this->need((int) $actual['elo_rating'] === $candidate['report']['team_ratings'][$id], 'team_postimage');
                unset($expected['elo_rating'], $actual['elo_rating'], $expected['updated_at'], $actual['updated_at']);
            }
            $this->need($expected === $actual, 'unowned_team_changed');
        }
        $actual = $after['history']->where('season', $season)->map(fn (EloRating $r): array => [
            'team_id' => (int) $r->team_id, 'game_id' => (int) $r->game_id, 'season' => (int) $r->season,
            'game_date' => substr((string) $r->getRawOriginal('game_date'), 0, 10),
            'elo_rating' => (int) $r->elo_rating, 'elo_change' => (float) $r->elo_change,
        ])->values()->all();
        $this->need($this->hasher->hash($actual) === $this->hasher->hash($candidate['rows']), 'history_postimage');
    }

    /** Raw PDO reads do not dispatch hydration or QueryExecuted callbacks after the final event delegate. */
    private function rawProjection(Connection $connection, PDO $pdo, int $season, array $expected, int $depth): array
    {
        $this->need($connection->getRawPdo() === $pdo && $connection->transactionLevel() === $depth
            && $pdo->inTransaction() === ($depth > 0), 'raw_owner_changed');
        $rows = [];
        foreach (['games' => 'wcbb_games', 'teams' => 'wcbb_teams', 'history' => 'wcbb_elo_ratings', 'gates' => 'sport_elo_writer_gates'] as $key => $table) {
            $columns = array_keys($expected[$key][0] ?? ['id' => null]);
            foreach ($columns as $column) {
                $this->need(preg_match('/\A[a-z_][a-z0-9_]*\z/D', $column) === 1, 'raw_columns');
            }
            $sql = 'SELECT `'.implode('`,`', $columns).'` FROM '.$table;
            $args = $key === 'games' ? [$season - 1, $season] : [];
            $sql .= ($key === 'games' ? ' WHERE season IN (?,?)' : '').' ORDER BY '.($key === 'gates' ? 'sport' : 'id').' LIMIT 50001';
            $query = $pdo->prepare($sql);
            $this->need($query->execute($args), 'raw_read');
            $rows[$key] = $query->fetchAll(PDO::FETCH_ASSOC);
            $query->closeCursor();
            $this->need(count($rows[$key]) <= 50000, 'raw_bound');
        }
        $this->need($connection->getRawPdo() === $pdo && $connection->transactionLevel() === $depth
            && $pdo->inTransaction() === ($depth > 0), 'raw_owner_changed');

        return $rows;
    }

    /** Same connection-local delegate-then-seal boundary used by CBB's odds writer. */
    private function sealedCommit(Connection $connection, Closure $seal, Closure $work): array
    {
        $original = $connection->getEventDispatcher();
        $dispatcher = new class($original, $connection, $seal) implements Dispatcher
        {
            public function __construct(private readonly ?Dispatcher $delegate, private readonly Connection $owner, private readonly Closure $seal) {}

            public function dispatch($event, $payload = [], $halt = false)
            {
                $result = $this->delegate?->dispatch($event, $payload, $halt);
                if ($event instanceof TransactionCommitting && $event->connection === $this->owner) {
                    if ($this->owner->getEventDispatcher() !== $this) {
                        throw new EloAdmissionRefused('wcbb_rebuild_committing_dispatcher_changed', [], []);
                    }
                    ($this->seal)();
                }

                return $result;
            }

            public function listen($events, $listener = null)
            {
                return $this->delegate?->listen($events, $listener);
            }

            public function hasListeners($eventName)
            {
                return $this->delegate?->hasListeners($eventName);
            }

            public function subscribe($subscriber)
            {
                return $this->delegate?->subscribe($subscriber);
            }

            public function until($event, $payload = [])
            {
                return $this->dispatch($event, $payload, true);
            }

            public function push($event, $payload = [])
            {
                return $this->delegate?->push($event, $payload);
            }

            public function flush($event)
            {
                return $this->delegate?->flush($event);
            }

            public function forget($event)
            {
                return $this->delegate?->forget($event);
            }

            public function forgetPushed()
            {
                return $this->delegate?->forgetPushed();
            }
        };
        $connection->setEventDispatcher($dispatcher);
        try {
            return $work();
        } finally {
            if ($connection->getEventDispatcher() === $dispatcher) {
                $original === null ? $connection->unsetEventDispatcher() : $connection->setEventDispatcher($original);
            }
        }
    }

    private function need(bool $condition, string $reason): void
    {
        if (! $condition) {
            throw new EloAdmissionRefused('wcbb_rebuild_'.$reason, [], []);
        }
    }
}
