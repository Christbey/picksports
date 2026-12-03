<?php

namespace App\Services\Predictions;

use App\Contracts\Predictions\CanonicalReleaseDefinition;
use App\Contracts\Predictions\TypedCanonicalReleaseDefinition;
use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CalculationRelease;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;

class CanonicalRulesReleaseRegistrar
{
    public function __construct(
        private readonly CanonicalPayloadHasher $hasher,
        private readonly CalculationReleaseManager $manager,
        private readonly ModelRunRecorder $modelRunRecorder,
    ) {}

    /**
     * @param  class-string  $calculatorClass
     * @param  class-string  $snapshotBuilderClass
     */
    public function register(
        CanonicalReleaseDefinition $releaseDefinition,
        string $calculatorClass,
        string $snapshotBuilderClass,
        ?string $semanticVersion = null,
        bool $approve = true,
        string $actor = 'artisan',
        string $reason = 'Canonical rules release registration.',
        ?CarbonImmutable $effectiveAt = null,
        array $metadata = [],
        ?string $publicId = null,
    ): CalculationRelease {
        if ($releaseDefinition instanceof TypedCanonicalReleaseDefinition && $releaseDefinition->releaseType() !== 'rules') {
            throw new PredictionLifecycleException('Rules registration cannot relabel an explicit ML or hybrid release definition.');
        }
        $implementationMetadata = ['calculator_class' => $calculatorClass, 'snapshot_builder_class' => $snapshotBuilderClass];
        foreach ($metadata as $key => $value) {
            if (! is_string($key) || trim($key) === ''
                || (array_key_exists($key, $implementationMetadata) && $implementationMetadata[$key] !== $value)) {
                throw new PredictionLifecycleException('Calculation release registration metadata cannot replace its implementation identity.');
            }
        }
        if ($publicId !== null && preg_match('/\A[0-7][0-9a-hjkmnp-tv-z]{25}\z/iD', $publicId) !== 1) {
            throw new PredictionLifecycleException('Calculation release registration requires a valid explicit public identity.');
        }
        $sport = $releaseDefinition->sport();
        $semanticVersion = trim($semanticVersion ?: $releaseDefinition->semanticVersion());
        $configuration = $releaseDefinition->configuration();
        $attributes = [
            'sport' => $sport,
            'phase' => 'pregame',
            'calculator_name' => $releaseDefinition->calculatorName(),
            'semantic_version' => $semanticVersion,
        ];
        $definition = [
            'release_type' => 'rules',
            'code_revision' => $this->codeRevision($releaseDefinition, $calculatorClass, $snapshotBuilderClass),
            'configuration_hash' => $this->hasher->hash($configuration),
            'input_schema_version' => $releaseDefinition->inputSchemaVersion(),
            'configuration' => $configuration,
            'metadata' => [...$metadata, ...$implementationMetadata],
        ];
        if ($publicId !== null) {
            $definition['public_id'] = $publicId;
        }

        $model = new CalculationRelease;
        $connection = $model->getConnection();
        $pdo = $connection->getPdo();
        $entryDepth = $connection->transactionLevel();
        $database = app('db');
        $defaultName = $database->getDefaultConnection();
        $configuration = $connection->getConfig();
        $prefix = $connection->getTablePrefix();
        if ($pdo->inTransaction() !== ($entryDepth > 0)
            || ($entryDepth > 0 && ! $connection->getQueryGrammar()->supportsSavepoints())) {
            throw new PredictionLifecycleException('Calculation release registration transaction ownership is invalid.');
        }
        $store = $this->storeIdentity($connection, $pdo);
        $assertOwner = function (int $depth) use ($connection, $pdo, $database, $defaultName, $configuration, $prefix, $store): void {
            if ($database->getDefaultConnection() !== $defaultName
                || $database->connection($connection->getName()) !== $connection
                || $connection->getRawPdo() !== $pdo || $connection->getConfig() !== $configuration
                || $connection->getTablePrefix() !== $prefix || $connection->transactionLevel() !== $depth
                || ! $pdo->inTransaction() || $this->storeIdentity($connection, $pdo) !== $store) {
                throw new PredictionLifecycleException('Calculation release registration transaction changed during persistence.');
            }
        };
        // An older savepoint also protects the caller's SQL when a callback substitutes the PDO.
        $backstop = $entryDepth > 0 ? 'release_registration_'.bin2hex(random_bytes(12)) : null;
        if ($backstop !== null) {
            $pdo->exec('SAVEPOINT '.$backstop);
        }
        try {
            $connection->beginTransaction();
            $assertOwner($entryDepth + 1);
            $existing = $this->registrationRow($connection, $pdo, $attributes);
            $model->setConnection($connection->getName());
            $release = $model->newQuery()->firstOrCreate($attributes, [...$definition, 'status' => 'draft']);
            $assertOwner($entryDepth + 1);
            if ($release->getConnection() !== $connection || $release->getTable() !== $model->getTable()
                || $release->getKeyName() !== 'id'
                || ($existing !== null && (string) $release->getKey() !== (string) $existing['id'])) {
                throw new PredictionLifecycleException('Calculation release registration store identity changed.');
            }
            $stored = $this->registrationRow($connection, $pdo, $attributes);
            if ($stored === null || (string) $stored['id'] !== (string) $release->getKey()) {
                throw new PredictionLifecycleException('Calculation release registration store identity changed.');
            }
            $release = $this->manager->acknowledgeRegistration($release, $attributes, $definition, $existing === null);
            if ($existing !== null && $release->getAttributes() !== $existing) {
                throw new PredictionLifecycleException('Existing calculation release changed during registration.');
            }
            $assertOwner($entryDepth + 1);
            if ($approve && $release->status === 'draft') {
                $release = $this->manager->approve($release, $actor, $reason, $effectiveAt);
            }
            $assertOwner($entryDepth + 1);
            $connection->commit();
            if ($backstop !== null) {
                $pdo->exec('RELEASE SAVEPOINT '.$backstop);
            }

            return $release;
        } catch (\Throwable $error) {
            // Unwind all registration-owned frames, never the caller's original transaction.
            if ($connection->getRawPdo() === $pdo && $pdo->inTransaction()
                && $connection->transactionLevel() > $entryDepth) {
                try {
                    $connection->rollBack($entryDepth);
                } catch (\Throwable) {
                    // The original refusal remains authoritative even when cleanup also fails.
                }
            }
            if ($pdo->inTransaction()) {
                try {
                    if ($backstop !== null) {
                        $pdo->exec('ROLLBACK TO SAVEPOINT '.$backstop);
                        $pdo->exec('RELEASE SAVEPOINT '.$backstop);
                    } elseif ($entryDepth === 0) {
                        $pdo->rollBack();
                    }
                } catch (\Throwable) {
                    // An explicit callback commit cannot be undone; never acknowledge that registration.
                }
            }
            throw $error;
        }
    }

    /** Event-free bounded definition projection followed by the locked full preimage. */
    private function registrationRow(Connection $connection, \PDO $pdo, array $identity): ?array
    {
        $configurationLength = $connection->getDriverName() === 'sqlite'
            ? 'LENGTH(CAST(configuration AS BLOB))' : 'LENGTH(configuration)';
        $metadataLength = $connection->getDriverName() === 'sqlite'
            ? 'LENGTH(CAST(metadata AS BLOB))' : 'LENGTH(metadata)';
        $query = $connection->table('calculation_releases')->where($identity)->lockForUpdate()->limit(2)
            ->select('id')->selectRaw($configurationLength.' AS configuration_bytes, '.$metadataLength.' AS metadata_bytes');
        $statement = $pdo->prepare($query->toSql());
        $statement->execute($connection->prepareBindings($query->getBindings()));
        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
        if (count($rows) > 1 || ($rows !== []
            && ((int) $rows[0]['configuration_bytes'] > 1048576 || (int) $rows[0]['metadata_bytes'] > 65536))) {
            throw new PredictionLifecycleException('Calculation release registration identity or stored definition size is invalid.');
        }
        if ($rows === []) {
            return null;
        }
        $query = $connection->table('calculation_releases')->where('id', $rows[0]['id'])->lockForUpdate()->limit(2);
        $statement = $pdo->prepare($query->toSql());
        $statement->execute($connection->prepareBindings($query->getBindings()));
        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
        if (count($rows) !== 1) {
            throw new PredictionLifecycleException('Calculation release registration store identity changed.');
        }

        return $rows[0];
    }

    private function storeIdentity(Connection $connection, \PDO $pdo): array
    {
        return match ($connection->getDriverName()) {
            'mysql' => $pdo->query('SELECT DATABASE() AS database_name')->fetchAll(\PDO::FETCH_ASSOC),
            'sqlite' => $pdo->query('PRAGMA database_list')->fetchAll(\PDO::FETCH_ASSOC),
            default => throw new PredictionLifecycleException('Unsupported calculation release registration store.'),
        };
    }

    /** @param class-string $calculatorClass @param class-string $snapshotBuilderClass */
    private function codeRevision(
        CanonicalReleaseDefinition $definition,
        string $calculatorClass,
        string $snapshotBuilderClass,
    ): string {
        $revision = $this->modelRunRecorder->codeVersion();

        if (filled($revision)) {
            return $revision;
        }

        $classes = [
            self::class,
            $definition::class,
            $calculatorClass,
            $snapshotBuilderClass,
        ];

        foreach ([$definition::class, $calculatorClass, $snapshotBuilderClass] as $class) {
            $parent = get_parent_class($class);

            while (is_string($parent)) {
                $classes[] = $parent;
                $parent = get_parent_class($parent);
            }
        }

        $classes = array_values(array_unique($classes));

        return hash('sha256', implode('', array_map(function (string $class): string {
            $file = (new \ReflectionClass($class))->getFileName();

            return is_string($file) && is_file($file) ? (string) file_get_contents($file) : '';
        }, $classes)));
    }
}
