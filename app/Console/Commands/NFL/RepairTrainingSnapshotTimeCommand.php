<?php

namespace App\Console\Commands\NFL;

use App\Services\NFL\NflTrainingTimestampRepair;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class RepairTrainingSnapshotTimeCommand extends Command
{
    protected $signature = 'nfl:repair-training-snapshot-time
        {--season= : Required exact season}
        {--snapshot-id=* : Explicit parent snapshot IDs, at most 20}
        {--apply : Append repairs after matching the reviewed plan hash}
        {--expected-plan-sha256= : Required exact dry-run plan hash when applying}';

    protected $description = 'Inspect or append bounded training-only repairs for the verified NFL kickoff timestamp defect';

    public function handle(NflTrainingTimestampRepair $repair): int
    {
        try {
            $rawSeason = (string) $this->option('season');
            $rawIds = (array) $this->option('snapshot-id');
            if (preg_match('/^20\d{2}$/D', $rawSeason) !== 1 || $rawIds === [] || count($rawIds) > 20
                || count(array_unique($rawIds)) !== count($rawIds)) {
                throw new RuntimeException('Specify one season and 1–20 distinct explicit snapshot IDs.');
            }
            $ids = [];
            foreach ($rawIds as $id) {
                if (! is_string($id) || preg_match('/^[1-9]\d{0,18}$/D', $id) !== 1 || filter_var($id, FILTER_VALIDATE_INT) === false) {
                    throw new RuntimeException('Snapshot IDs must be positive representable integers.');
                }
                $ids[] = (int) $id;
            }
            sort($ids, SORT_NUMERIC);
            $plan = array_map(fn (int $id): array => $repair->inspect($id, (int) $rawSeason), $ids);
            $hash = hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
            $apply = (bool) $this->option('apply');
            $expected = $this->option('expected-plan-sha256');
            if (($apply && (! is_string($expected) || ! hash_equals($hash, $expected))) || (! $apply && $expected !== null)) {
                throw new RuntimeException('Apply requires the exact reviewed dry-run plan hash; inspect mode accepts no expected hash.');
            }
            $this->line(json_encode(['policy' => NflTrainingTimestampRepair::POLICY, 'mode' => $apply ? 'apply' : 'inspect',
                'plan_sha256' => $hash, 'plan' => $plan], JSON_THROW_ON_ERROR));
            if ($apply) {
                foreach ($plan as $entry) {
                    $this->line(json_encode($repair->apply($entry), JSON_THROW_ON_ERROR));
                }
            }

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception::class === RuntimeException::class ? $exception->getMessage()
                : 'Timestamp repair refused; inspect the source and durable receipts before retrying.');

            return self::FAILURE;
        }
    }
}
