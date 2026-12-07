<?php

namespace App\Console\Commands\CBB;

use App\Models\CBB\Game;
use App\Services\CBB\Data\CbbOfficialPeriodCorrection;
use Illuminate\Console\Command;
use Throwable;

class CorrectOfficialPeriodsCommand extends Command
{
    protected $signature = 'cbb:correct-official-periods {game} {--espn-observation-file= : Existing exact retained public HTML, never fetched} {--apply} {--fingerprint=} {--review-reference=}';

    protected $description = 'Inspect or explicitly admit the reviewed CBB7959 period-only correction';

    public function handle(CbbOfficialPeriodCorrection $correction): int
    {
        try {
            $path = $this->option('espn-observation-file');
            if (! is_string($path) || ! is_file($path) || filesize($path) > 4194304) {
                throw new \RuntimeException('Bounded existing observed HTML required.');
            }
            $raw = file_get_contents($path);
            if (! is_string($raw)) {
                throw new \RuntimeException('Retained public observation unreadable.');
            }
            $game = Game::findOrFail($this->argument('game'));
            $result = $this->option('apply')
                ? $correction->apply($game, $raw, (string) $this->option('fingerprint'), (string) $this->option('review-reference'))
                : $correction->inspect($game, $raw);
            $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('CBB period correction refused; reconcile exact source, target, predecessor and current projection.');

            return self::FAILURE;
        }
    }
}
