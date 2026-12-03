<?php

namespace App\Console\Commands\NFL;

use App\Services\NFL\NflCanonicalTrainingLineage;
use Illuminate\Console\Command;
use Throwable;

final class RegisterCanonicalTrainingLineageCommand extends Command
{
    protected $signature = 'nfl:register-canonical-training-lineage
        {artifact : Existing trained artifact UUID}
        {--apply : Append verified lineage; never approve or activate a model}
        {--expected-plan-sha256= : Exact hash returned by inspection}';

    protected $description = 'Inspect or append verified canonical training lineage without historical availability claims';

    public function handle(NflCanonicalTrainingLineage $lineage): int
    {
        $apply = (bool) $this->option('apply');
        $expected = $this->option('expected-plan-sha256');
        if (($apply && (! is_string($expected) || preg_match('/\A[a-f0-9]{64}\z/D', $expected) !== 1))
            || (! $apply && $expected !== null)) {
            $this->error('Apply requires an exact inspected plan hash; inspection does not accept an apply hash.');

            return self::FAILURE;
        }
        try {
            $result = $apply
                ? $lineage->apply((string) $this->argument('artifact'), $expected)
                : $lineage->inspect((string) $this->argument('artifact'));
            $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        } catch (Throwable $exception) {
            // Transport exceptions may contain signed URLs or private credentials.
            $this->error('Canonical training lineage refused or could not be verified ('.class_basename($exception).'). No activation was requested.');

            return self::FAILURE;
        }
    }
}
