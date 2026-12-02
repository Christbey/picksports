<?php

namespace App\Console\Commands\CFB;

use App\Services\CFB\Elo\CfbFinalStartMutationPreview;
use App\Services\CFB\Elo\CfbFinalStartRecoveryApply;
use App\Services\CFB\Elo\CfbFinalStartRecoveryAuthorizations;
use App\Services\CFB\Elo\CfbFinalStartRecoveryDocumentFile;
use App\Services\Predictions\CanonicalPayloadHasher;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Throwable;

/** Explicit trusted operator entry; never scheduled, fetched, rebuilt or published here. */
final class FinalStartRecoveryCommand extends Command
{
    protected $signature = 'cfb:final-start-recovery {operation : preview, authorize, apply or revoke}
        {--document= : Private plan for preview or exact preview for authorize}
        {--document-hash= : Independently reviewed plan or preview hash}
        {--release-expectation= : Private JSON containing the explicit current release expectation}
        {--authorization-id= : Persisted authorization record ID}
        {--authorization-hash= : Independently retained authorization record hash}
        {--actor= : Trusted operator identity recorded with the request}
        {--reason= : Explicit reason recorded with the request}';

    protected $description = 'Review, independently authorize, apply or revoke bounded CFB final-clock recovery';

    public function handle(CfbFinalStartRecoveryDocumentFile $files, CfbFinalStartMutationPreview $previews,
        CfbFinalStartRecoveryAuthorizations $authorizations, CfbFinalStartRecoveryApply $apply,
        CanonicalPayloadHasher $hasher): int
    {
        try {
            $operation = $this->argument('operation');
            $required = match ($operation) {
                'preview' => ['document', 'document-hash'],
                'authorize' => ['document', 'document-hash', 'release-expectation', 'actor', 'reason'],
                'apply', 'revoke' => ['authorization-id', 'authorization-hash', 'actor', 'reason'],
                default => throw new InvalidArgumentException('Recovery operation must be preview, authorize, apply or revoke.'),
            };
            foreach (['document', 'document-hash', 'release-expectation', 'authorization-id', 'authorization-hash', 'actor', 'reason'] as $name) {
                $value = $this->option($name);
                if (in_array($name, $required, true)) {
                    if (! is_string($value) || trim($value) === '') {
                        throw new InvalidArgumentException('Required recovery option missing: --'.$name);
                    }
                } elseif ($value !== null) {
                    throw new InvalidArgumentException('Recovery option is not used by this operation: --'.$name);
                }
            }
            if ($operation === 'preview') {
                $result = $previews->build($files->read($this->option('document')), $this->option('document-hash'));
            } elseif ($operation === 'authorize') {
                $result = $authorizations->authorize($files->read($this->option('document')), $this->option('document-hash'),
                    $files->read($this->option('release-expectation')), $this->option('actor'), $this->option('reason'));
            } else {
                $rawId = $this->option('authorization-id');
                $id = filter_var($rawId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($id === false || (string) $id !== $rawId) {
                    throw new InvalidArgumentException('Recovery authorization ID must be a canonical positive integer.');
                }
                $result = $apply->{$operation}($id, $this->option('authorization-hash'), $this->option('actor'), $this->option('reason'));
            }
            $this->line($hasher->encode($result));

            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
    }
}
