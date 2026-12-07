<?php

namespace App\Console\Commands\CBB;

use App\Models\CBB\Game;
use App\Services\CBB\Data\CbbOfficialTeamTotals;
use Illuminate\Console\Command;
use Throwable;

class RecoverOfficialTeamTotalsCommand extends Command
{
    protected $signature = 'cbb:recover-official-team-totals {game} {--primary-file= : Existing exact reviewed PDF; never fetched} {--apply} {--fingerprint=} {--review-reference=}';

    protected $description = 'Inspect or explicitly apply reviewed primary CBB core team totals without changing detail status';

    public function handle(CbbOfficialTeamTotals $totals): int
    {
        try {
            $path = $this->option('primary-file');
            if (! is_string($path) || ! is_file($path) || filesize($path) > 4194304) {
                throw new \RuntimeException('A bounded existing primary PDF file is required.');
            }
            $primary = file_get_contents($path);
            if (! is_string($primary)) {
                throw new \RuntimeException('Primary PDF file is unreadable.');
            }
            $game = Game::findOrFail($this->argument('game'));
            $result = $this->option('apply')
                ? $totals->apply($game, $primary, (string) $this->option('fingerprint'), (string) $this->option('review-reference'))
                : $totals->inspect($game, $primary);
            $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error('CBB primary team totals refused; inspect the reviewed source pins and current context.');

            return self::FAILURE;
        }
    }
}
