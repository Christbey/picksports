<?php

namespace App\Services\WNBA;

use App\Actions\WNBA\CalculateElo;
use App\Exceptions\EloAdmissionRefused;
use App\Models\WNBA\Game;
use App\Models\WNBA\Team;
use App\Services\Sports\Elo\EloAdmissionMode;
use App\Services\Sports\Elo\EloSourceClock;
use App\Support\ESPN\ObservedStatValue;
use RuntimeException;

/** Scoped reconstruction from the declared starting season, not a whole-career baseline. */
class HistoricalEloReplay
{
    public const MAXIMUM_GAMES = 20_000;

    public function replay(int $fromSeason, int $toSeason): int
    {
        $connection = (new Game)->getConnection();
        if ($connection->transactionLevel() !== 0 || $connection->getPdo()->inTransaction()) {
            throw new EloAdmissionRefused('wnba_replay_requires_standalone_entry', [], []);
        }
        $pdo = $connection->getPdo();
        $name = $connection->getName();
        $games = $this->games($name, $fromSeason, $toSeason)->orderBy('game_date')->orderBy('game_time')->orderBy('id')
            ->limit(self::MAXIMUM_GAMES + 1)->get();
        if ($games->isEmpty() || $games->count() > self::MAXIMUM_GAMES) {
            throw new RuntimeException('Historical Elo requires a nonempty source within the game budget.');
        }
        $this->requireKnownOrder($games);
        $teams = $games->flatMap(fn (Game $game): array => [$game->home_team_id, $game->away_team_id])->unique()->values();
        $known = Team::on($name)->whereIn('id', $teams)->pluck('id')->all();
        $known = array_fill_keys($known, true);
        $ratings = [];
        $rows = [];
        $calculator = new CalculateElo;
        $default = (int) config('wnba.elo.default', 1500);
        foreach ($games as $game) {
            if (! isset($known[$game->home_team_id], $known[$game->away_team_id]) || $game->home_team_id === $game->away_team_id
                || $game->game_date === null || $game->home_score === null || $game->away_score === null) {
                throw new RuntimeException('Historical Elo requires observed final scores and distinct known teams.');
            }
            ObservedStatValue::integer($game->home_score);
            ObservedStatValue::integer($game->away_score);
            $changes = $calculator->previewChanges($game, $ratings[$game->home_team_id] ?? $default, $ratings[$game->away_team_id] ?? $default);
            foreach (['home', 'away'] as $side) {
                $teamId = $game->{$side.'_team_id'};
                $ratings[$teamId] = $changes[$side.'_new_elo'];
                $rows[] = ['team_id' => $teamId, 'game_id' => $game->id, 'season' => $game->season,
                    'week' => $game->week, 'date' => $game->game_date->toDateString(), 'elo_rating' => $changes[$side.'_new_elo'],
                    'elo_change' => $changes[$side.'_change'], 'created_at' => now()->toDateTimeString(), 'updated_at' => now()->toDateTimeString()];
            }
        }
        $fingerprint = $this->fingerprint($games);
        $connection->transaction(function () use ($connection, $pdo, $name, $fromSeason, $toSeason, $fingerprint, $rows): void {
            app(WnbaEloPublicationGate::class)->lock($connection);
            if (app(EloAdmissionMode::class)->managed('wnba', $connection)) {
                throw new EloAdmissionRefused('wnba_replay_cannot_replace_managed_history', [], []);
            }
            $current = $this->games($name, $fromSeason, $toSeason)->orderBy('id')->lockForUpdate()->limit(self::MAXIMUM_GAMES + 1)->get();
            if ($current->count() > self::MAXIMUM_GAMES || $this->fingerprint($current) !== $fingerprint) {
                throw new RuntimeException('Historical Elo source changed before publication.');
            }
            $this->requireKnownOrder($current->sortBy(fn ($game) => EloSourceClock::observed($game)->format('Y-m-d H:i:s.u')));
            if ($connection->getPdo() !== $pdo || (new Game)->getConnection() !== $connection || (new Team)->getConnection() !== $connection) {
                throw new RuntimeException('WNBA replay connection changed before publication.');
            }
            $prior = $connection->table('wnba_elo_ratings')->whereBetween('season', [$fromSeason, $toSeason])
                ->orderBy('id')->lockForUpdate()->limit(self::MAXIMUM_GAMES * 2 + 1)->get(['id']);
            if ($prior->count() > self::MAXIMUM_GAMES * 2) {
                throw new RuntimeException('Historical Elo prior history exceeds the row budget.');
            }
            if ($connection->table('wnba_elo_ratings')->whereBetween('season', [$fromSeason, $toSeason])->delete() !== $prior->count()) {
                throw new RuntimeException('WNBA replay deletion acknowledgement changed.');
            }
            foreach (array_chunk($rows, 500) as $chunk) {
                if ($connection->table('wnba_elo_ratings')->insert($chunk) !== true) {
                    throw new RuntimeException('WNBA replay insertion was not acknowledged.');
                }
            }
            if ($connection->getPdo() !== $pdo || (new Game)->getConnection() !== $connection
                || $connection->table('wnba_elo_ratings')->whereBetween('season', [$fromSeason, $toSeason])->count() !== count($rows)) {
                throw new RuntimeException('WNBA replay final row count or connection changed.');
            }
        }, 3);

        return $games->count();
    }

    private function requireKnownOrder($games): void
    {
        $lastPlayedAt = [];
        foreach ($games as $game) {
            $playedAt = EloSourceClock::observed($game);
            foreach ([$game->home_team_id, $game->away_team_id] as $teamId) {
                if (isset($lastPlayedAt[$teamId]) && $lastPlayedAt[$teamId]->greaterThanOrEqualTo($playedAt)) {
                    throw new RuntimeException('WNBA replay requires known strictly ordered participant clocks; game IDs are not timing evidence.');
                }
                $lastPlayedAt[$teamId] = $playedAt;
            }
        }
    }

    private function games(string $connection, int $fromSeason, int $toSeason)
    {
        return Game::on($connection)->whereBetween('season', [$fromSeason, $toSeason])->where('status', 'STATUS_FINAL');
    }

    private function fingerprint($games): string
    {
        return hash('sha256', json_encode($games->sortBy('id')->map(fn (Game $game): array => [
            'id' => $game->id, 'season' => $game->season, 'season_type' => $game->season_type, 'week' => $game->week,
            'game_date' => $game->game_date?->toIso8601String(), 'game_time' => $game->game_time, 'status' => $game->status,
            'home_team_id' => $game->home_team_id, 'away_team_id' => $game->away_team_id,
            'home_score' => $game->home_score, 'away_score' => $game->away_score, 'neutral_site' => $game->neutral_site,
        ])->values()->all(), JSON_THROW_ON_ERROR));
    }
}
