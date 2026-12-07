<?php

namespace App\Console\Commands\CFB;

use App\Models\CFB\Game;
use App\Services\CFB\Data\CfbFinalTeamRepair;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/** Exact pre-player prerequisite; no scheduler, fetch, model, cache or grading side effects. */
class RepairFinalTeamStatsCommand extends Command
{
    protected $signature = 'cfb:repair-final-team-stats {game} {--review-reference=} {--target-plan=} {--fingerprint=} {--apply}';

    protected $description = 'Inspect exact reviewed7045 team-field repair; apply only an explicit target-bound operator plan';

    public function handle(CfbFinalTeamRepair $repair): int
    {
        $id = (string) $this->argument('game');
        $applying = (bool) $this->option('apply');
        try {
            $this->need($id === '7045', 'Exact reviewed team case required.');
            $reference = $this->option('review-reference');
            $this->need(is_string($reference) && $reference === config('cfb_team_repairs.401874049.review_reference'), 'Exact team review reference required.');
            $game = Game::findOrFail(7045);
            if ($applying) {
                $plan = $this->jsonFile($this->option('target-plan'), 32768);
                $fingerprint = $this->option('fingerprint');
                $this->need(is_string($fingerprint) && preg_match('/\A[a-f0-9]{64}\z/', $fingerprint) === 1, 'Explicit fingerprint required.');
                $result = $repair->applyForOperator($game, $plan, $fingerprint);
            } else {
                $this->need(! $this->option('target-plan') && ! $this->option('fingerprint'), 'Inspect generates its plan; apply options are not inspect inputs.');
                $result = $repair->inspect($game, $reference);
            }
            $json = json_encode($result, JSON_THROW_ON_ERROR);
            $this->need(strlen($json) <= 32768, 'Bounded team output exceeded.');
            $this->line($json);

            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->line(json_encode(['outcome' => 'refused', 'game_id' => $id === '7045' ? 7045 : null, 'stage' => 'team_prerequisite',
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
