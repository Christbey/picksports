<?php

namespace App\Console\Commands\NFL;

use App\Services\NFL\NflGameQuarterbackIdentitySync;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

class SyncGameQuarterbacksCommand extends Command
{
    protected $signature = 'nfl:sync-game-quarterbacks {--season= : Required season} {--file= : Local nflverse schedules CSV; otherwise fetch the public source} {--starter-evidence= : JSON file containing explicitly reviewed official starter assertions for one --game} {--stored-plays : Reconcile postgame roles from stored plays only; no provider request} {--game= : Optional game ID for stored-play reconciliation} {--apply : Persist reviewed identities or stored-play roles; default is read-only}';

    protected $description = 'Audit or fill missing final-game starting quarterbacks from verified nflverse schedule identities';

    public function handle(NflGameQuarterbackIdentitySync $sync): int
    {
        $season = filter_var($this->option('season'), FILTER_VALIDATE_INT);
        if (! $season || $season < 1999 || $season > (int) now()->year) {
            $this->error('Provide an explicit valid --season.');

            return self::FAILURE;
        }
        try {
            if ($this->option('stored-plays')) {
                if ($this->option('file')) {
                    throw new \RuntimeException('--stored-plays does not accept --file.');
                }
                $gameId = $this->option('game');
                if ($gameId !== null && (! ctype_digit((string) $gameId) || (int) $gameId < 1)) {
                    throw new \RuntimeException('Provide a positive --game ID.');
                }
                $reviewed = [];
                if ($file = $this->option('starter-evidence')) {
                    if ($gameId === null || ! is_file($file) || filesize($file) > 8192) {
                        throw new \RuntimeException('Starter evidence requires one --game and a JSON file no larger than 8 KiB.');
                    }
                    $reviewed = json_decode(file_get_contents($file), true, 8, JSON_THROW_ON_ERROR);
                    if (! is_array($reviewed) || $reviewed === []) {
                        throw new \RuntimeException('Starter evidence must contain explicit reviewed home/away assertions.');
                    }
                }
                $report = $sync->syncStoredPlays($season, (bool) $this->option('apply'), $gameId === null ? null : (int) $gameId, $reviewed);
                $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

                return $report['unresolved_games'] > 0 ? self::FAILURE : self::SUCCESS;
            }
            if ($this->option('game') !== null || $this->option('starter-evidence') !== null) {
                throw new \RuntimeException('--game and --starter-evidence require --stored-plays.');
            }
            $csv = $this->option('file')
                ? file_get_contents((string) $this->option('file'))
                : Http::timeout(30)->retry(2, 500)->get(NflGameQuarterbackIdentitySync::SOURCE_URL)->throw()->body();
            if (! is_string($csv) || trim($csv) === '') {
                throw new \RuntimeException('Empty nflverse schedule source.');
            }
            $report = $sync->sync($csv, $season, (bool) $this->option('apply'));
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return $report['unresolved_games'] > 0 ? self::FAILURE : self::SUCCESS;
        } catch (\Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
