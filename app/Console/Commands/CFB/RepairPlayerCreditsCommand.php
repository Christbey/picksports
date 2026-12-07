<?php

namespace App\Console\Commands\CFB;

use App\Models\CFB\Game;
use App\Services\CFB\Data\CfbPlayerCreditOperator;
use App\Services\CFB\Data\CfbPlayerCreditOperatorBoundary;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/** No scheduler, HTTP ingress, provider refresh, grading or downstream replay. */
class RepairPlayerCreditsCommand extends Command
{
    protected $signature = 'cfb:repair-player-credits {game} {--stage=player} {--proposal=} {--primary=} {--correspondence=}
        {--review-reference=} {--target-plan=} {--fingerprint=} {--apply}';

    protected $description = 'Inspect exact reviewed CFB player/team repair stages; mutate only with explicit target-bound operator apply';

    public function handle(CfbPlayerCreditOperator $operator, CfbPlayerCreditOperatorBoundary $boundary): int
    {
        $stage = (string) $this->option('stage');
        $id = (string) $this->argument('game');
        $applying = (bool) $this->option('apply');
        try {
            $this->need(in_array($id, ['856', '7045'], true) && in_array($stage, ['player', 'team'], true), 'Exact reviewed case/stage required.');
            $game = Game::findOrFail((int) $id);
            $reference = $this->option('review-reference');
            $this->need(is_string($reference) && $reference === $boundary->reviewReference($game), 'Exact review reference required.');
            $boundary->context($game, $stage, $reference);
            $target = null;
            if ($applying) {
                $target = $this->jsonFile($this->option('target-plan'), 32768);
                // Refuse target/code/reference drift before reading any candidate source bytes.
                $boundary->assert($game, $stage, $target);
                $this->need(is_string($this->option('fingerprint')) && hash_equals($target['fingerprint'], $this->option('fingerprint')), 'Explicit fingerprint required.');
            } else {
                $this->need(! $this->option('target-plan') && ! $this->option('fingerprint'), 'Inspect generates a fresh target plan; apply options are not read inputs.');
            }
            $proposal = $primary = $correspondence = null;
            if ($stage === 'player') {
                $proposal = $this->jsonFile($this->option('proposal'), 262144);
                $operator->proposal($game, $proposal);
                if ($this->option('primary')) {
                    $pin = config('cfb_player_credit_corrections.cases.'.$game->espn_event_id.'.primary');
                    $primary = ['bytes' => $this->localFile($this->option('primary'), $pin['bytes']), 'url' => $pin['url']];
                }
                if ($this->option('correspondence')) {
                    $correspondence = ['bytes' => $this->localFile($this->option('correspondence'), 2097152),
                        'url' => 'https://sports.core.api.espn.com/v2/sports/football/leagues/college-football/events/'.$game->espn_event_id.'/competitions/'.$game->espn_event_id.'/plays?limit=300'];
                }
            } else {
                $this->need(! $this->option('proposal') && ! $this->option('primary') && ! $this->option('correspondence'), 'Team stage uses independently verified retained sources after player admission.');
            }
            $result = $applying ? $operator->apply($game, $target, $this->option('fingerprint'), $proposal, $primary, $correspondence)
                : $operator->inspect($game, $stage, $reference, $proposal, $primary, $correspondence);
            $json = json_encode($result, JSON_THROW_ON_ERROR);
            $this->need(strlen($json) <= 32768, 'Bounded operator output exceeded.');
            $this->line($json);

            return self::SUCCESS;
        } catch (Throwable $error) {
            // Never serialize SQL, cohort bodies, archive paths, account names or credentials.
            $this->line(json_encode(['outcome' => 'refused', 'game_id' => in_array($id, ['856', '7045'], true) ? (int) $id : null, 'stage' => in_array($stage, ['player', 'team'], true) ? $stage : 'unknown',
                'reason' => 'operator_validation_or_admission_refused', 'apply_requested' => $applying,
                'next' => $applying ? 'inspect_readback_before_any_retry' : 'correct_inputs_and_inspect',
                'error_class_sha256' => hash('sha256', get_class($error))], JSON_THROW_ON_ERROR));

            return self::FAILURE;
        }
    }

    private function jsonFile(mixed $path, int $bound): array
    {
        $json = json_decode($this->localFile($path, $bound), true, 128, JSON_THROW_ON_ERROR);
        $this->need(is_array($json) && ! array_is_list($json), 'JSON object input required.');

        return $json;
    }

    private function localFile(mixed $path, int $bound): string
    {
        $this->need(is_string($path) && $path !== '' && ! str_contains($path, '://') && ! is_link($path) && is_file($path), 'Bounded local retained file required.');
        $handle = @fopen($path, 'rb');
        $this->need(is_resource($handle), 'Local source could not be opened.');
        try {
            $before = fstat($handle);
            $this->need(is_array($before) && ($before['mode'] & 0170000) === 0100000
                && $before['size'] > 0 && $before['size'] <= $bound, 'Local source exceeds bound or is not regular.');
            $body = stream_get_contents($handle, $bound + 1);
            $after = fstat($handle);
            $this->need(is_string($body) && strlen($body) <= $bound && is_array($after)
                && strlen($body) === $before['size'] && $before['size'] === $after['size']
                && $before['dev'] === $after['dev'] && $before['ino'] === $after['ino']
                && $before['mtime'] === $after['mtime'] && $before['ctime'] === $after['ctime'], 'Local source changed while reading.');

            return $body;
        } finally {
            fclose($handle);
        }
    }

    private function need(bool $ok, string $reason): void
    {
        if (! $ok) {
            throw new RuntimeException($reason);
        }
    }
}
