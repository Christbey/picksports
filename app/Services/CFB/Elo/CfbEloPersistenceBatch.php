<?php

namespace App\Services\CFB\Elo;

use App\Exceptions\EloAdmissionRefused;
use App\Services\Sports\Elo\EloPersistenceBatch;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/** Reuses the common checked cohort while retaining CFB's existing save-veto reason. */
final class CfbEloPersistenceBatch
{
    private readonly EloPersistenceBatch $batch;

    public function __construct(Connection $connection)
    {
        $this->batch = new EloPersistenceBatch($connection);
    }

    /** Preserve a domain refusal while the common verifier unwinds any callback-leaked savepoint. */
    public function run(Closure $operation): mixed
    {
        try {
            $result = $operation();
            $this->verify();

            return $result;
        } catch (Throwable $error) {
            try {
                $this->verify();
            } catch (Throwable) {
                // verify already unwinds the failed owned cohort; retain the first actual error.
            }

            throw $error;
        }
    }

    public function create(string $class, array $attributes): Model
    {
        return $this->acknowledge(fn () => $this->batch->create($class, $attributes));
    }

    public function save(Model $row, array $attributes): Model
    {
        return $this->acknowledge(fn () => $this->batch->save($row, $attributes));
    }

    public function verify(): void
    {
        $this->acknowledge(fn () => $this->batch->verify());
    }

    private function acknowledge(Closure $operation): mixed
    {
        try {
            return $operation();
        } catch (EloAdmissionRefused $error) {
            if ($error->reason === 'managed_persistence_canceled') {
                throw new EloAdmissionRefused('legacy_persistence_refused', [], []);
            }

            throw $error;
        }
    }
}
