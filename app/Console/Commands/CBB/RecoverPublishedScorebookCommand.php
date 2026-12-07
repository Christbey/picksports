<?php

namespace App\Console\Commands\CBB;

use App\Models\CBB\Game;
use App\Services\CBB\Data\CbbPublishedScorebook;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class RecoverPublishedScorebookCommand extends Command
{
    protected $signature = 'cbb:recover-published-scorebook {game} {--scorebook-file=} {--primary-file=} {--apply} {--fingerprint=} {--review-reference=}';

    protected $description = 'Inspect or explicitly admit the exact reviewed CBB7959 published ledger; never fetches';

    public function handle(CbbPublishedScorebook $scorebook): int
    {
        try {
            $read = function (string $option): string {
                $path = $this->option($option);
                if (! is_string($path) || ! is_file($path) || filesize($path) > 4194304) {
                    throw new RuntimeException('Bounded existing source file required.');
                }
                $body = file_get_contents($path);
                if (! is_string($body)) {
                    throw new RuntimeException('Source file unreadable.');
                }

                return $body;
            };
            $html = $read('scorebook-file');
            $pdf = $read('primary-file');
            $game = Game::findOrFail($this->argument('game'));
            $result = $this->option('apply') ? $scorebook->apply($game, $html, $pdf, (string) $this->option('fingerprint'), (string) $this->option('review-reference')) : $scorebook->inspect($game, $html, $pdf);
            $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Published scorebook refused; verify exact sources, current core/period proof, target and complete row mapping.');

            return self::FAILURE;
        }
    }
}
