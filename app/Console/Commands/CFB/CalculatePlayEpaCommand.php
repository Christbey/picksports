<?php

namespace App\Console\Commands\CFB;

use App\Models\CFB\Game;
use App\Models\CFB\Play;
use App\Services\CFB\CfbPlayEpaWriter;
use App\Services\CFB\Data\CfbDataReadiness;
use App\Services\CFB\Data\CfbScoringLedger;
use App\Services\CFB\Data\CfbSourceAssessmentRecorder;
use App\Services\CFB\TrueEpaCalculator;
use Illuminate\Console\Command;

class CalculatePlayEpaCommand extends Command
{
    protected $signature = 'cfb:calculate-play-epa
        {--season= : Limit to season (e.g. 2025)}
        {--game_id= : Limit to a single cfb_games.id}
        {--limit=0 : Limit number of games (0 = all)}
        {--rebuild : Recalculate for all matching plays, including previously scored rows}
        {--dry-run : Preview updates without writing}';

    protected $description = 'Calculate true play-by-play EPA for CFB plays';

    public function handle(TrueEpaCalculator $calculator): int
    {
        $season = $this->option('season');
        $gameId = $this->option('game_id');
        $limit = max(0, (int) $this->option('limit'));
        $rebuild = (bool) $this->option('rebuild');
        $dryRun = (bool) $this->option('dry-run');

        $query = Game::query()
            ->when($gameId === null || $gameId === '', fn ($query) => $query->where('status', 'STATUS_FINAL'))
            ->whereHas('plays', fn ($query) => $query->when(
                ! $rebuild,
                fn ($query) => $query->whereNull('epa_calculated_at')
            ))
            ->orderByDesc('game_date');

        if ($season !== null && $season !== '') {
            $query->where('season', (int) $season);
        }

        if ($gameId !== null && $gameId !== '') {
            $query->where('id', (int) $gameId);
        }

        if ($limit > 0) {
            $query->limit($limit);
        }

        $games = $query->get(['id', 'home_team_id', 'away_team_id', 'season', 'status', 'home_score', 'away_score', 'espn_event_id']);
        if ($games->isEmpty()) {
            $this->warn('No matching games found.');

            return self::SUCCESS;
        }

        $this->info("Calculating true EPA for {$games->count()} game(s)...".($dryRun ? ' [dry-run]' : ''));
        $bar = $this->output->createProgressBar($games->count());
        $bar->start();

        $playsUpdated = 0;
        $eligibleUpdated = 0;
        $heldGames = 0;

        foreach ($games as $game) {
            $revision = app(CfbDataReadiness::class)->acceptedCheck($game, 'plays');
            if (! $revision) {
                $heldGames++;
                $bar->advance();

                continue;
            }
            $receiptId = app(CfbSourceAssessmentRecorder::class)->acceptanceReceipt($revision)?->id;
            if ($receiptId === null) {
                $heldGames++;
                $bar->advance();

                continue;
            }
            $box = app(CfbDataReadiness::class)->acceptedCheck($game, 'boxscore');
            $boxReceiptId = $box === null ? null : app(CfbSourceAssessmentRecorder::class)->acceptanceReceipt($box)?->id;
            $plays = Play::query()
                ->where('game_id', $game->id)
                ->where('source_revision', $revision->source_hash)
                ->orderBy('sequence_number')
                ->orderBy('id')
                ->get([
                    'id',
                    'espn_play_id',
                    'game_id',
                    'period',
                    'clock',
                    'source_state',
                    'source_revision',
                    'is_scoring_play',
                    'is_turnover',
                    'is_penalty',
                    'play_type',
                    'play_text',
                    'down',
                    'distance',
                    'yards_to_endzone',
                    'yards_gained',
                    'home_score',
                    'away_score',
                    'possession_team_id',
                    'is_epa_eligible',
                    'epa_calculated_at',
                    'true_epa',
                ]);

            if ($plays->isEmpty()) {
                $bar->advance();

                continue;
            }

            try {
                $plays = app(CfbScoringLedger::class)->normalize($game, $plays);
            } catch (\Throwable $error) {
                $this->error("Game {$game->id}: {$error->getMessage()}");

                return self::FAILURE;
            }

            $results = $calculator->calculateForGame(
                $plays,
                (int) $game->home_team_id,
                (int) $game->away_team_id,
                isset($game->season) ? (int) $game->season : null
            );

            $writes = [];
            foreach ($plays as $play) {
                $result = $results[(int) $play->id] ?? null;
                if ($result === null) {
                    continue;
                }

                $payload = [
                    'is_epa_eligible' => $result['eligible'],
                    'expected_points_before' => $result['ep_before'],
                    'expected_points_after' => $result['ep_after'],
                    'true_epa' => $result['epa'],
                    'epa_calculated_at' => $result['eligible'] && $result['epa'] === null ? null : now(),
                ];

                if (! $rebuild && $play->epa_calculated_at !== null) {
                    continue;
                }

                $playsUpdated++;
                if ($result['eligible']) {
                    $eligibleUpdated++;
                }

                if (! $dryRun) {
                    $writes[] = ['id' => (int) $play->id, ...$payload];
                }
            }

            if (! $dryRun && $writes !== []) {
                try {
                    app(CfbPlayEpaWriter::class)->write($game->id, $revision->source_hash, $writes, $receiptId, $boxReceiptId);
                } catch (\DomainException $error) {
                    $this->newLine();
                    $this->error($error->getMessage());

                    return 2;
                }
            }
            $latestRevision = app(CfbDataReadiness::class)->acceptedCheck($game->fresh(), 'plays')?->source_hash;
            if ($latestRevision !== $revision->source_hash) {
                $this->newLine();
                $this->error("Game {$game->id}: accepted plays changed during EPA calculation; retry normalization.");

                return 2;
            }
            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);

        if ($dryRun) {
            $this->info("Dry run complete. Plays to update: {$playsUpdated}; eligible: {$eligibleUpdated}");
        } else {
            $this->info("EPA calculation complete. Plays updated: {$playsUpdated}; eligible: {$eligibleUpdated}");
        }

        if ($heldGames) {
            $this->warn("{$heldGames} game(s) held because no accepted play revision exists.");
        }

        return $heldGames ? 2 : self::SUCCESS;
    }
}
