<?php

namespace App\Services\CFB\Elo;

use App\Exceptions\EloAdmissionRefused;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use JsonException;
use PDO;
use PDOException;

/** Bounded routing discovery. Real writers always obtain a fresh current/legacy owned guard. */
final class CfbEloContextResolver
{
    public function __construct(
        private readonly CfbEloReleaseReadStore $store,
        private readonly CfbEloProfileRouter $router,
        private readonly CfbCurrentReleaseAuthority $authority,
    ) {}

    public function resolve(): ?CfbEloActiveContext
    {
        $connection = DB::connection();
        $pdo = $connection->getPdo();
        $configuration = CfbEloRuntimeConfiguration::capture();
        $this->assertOwner($connection, $pdo, $configuration);
        $now = CarbonImmutable::now('UTC');
        try {
            $started = $this->store->rows($connection, $pdo,
                fn ($query) => CfbEloReleaseSelection::started($query, $now), false, 0);
            $current = $this->store->rows($connection, $pdo,
                fn ($query) => CfbEloReleaseSelection::current($query, $now), false, 0);
        } catch (PDOException $error) {
            $this->assertOwner($connection, $pdo, $configuration);
            if (CfbEloReleaseSelection::missingPlatformTable($error, $connection->getDriverName())) {
                return null;
            }
            throw $error;
        }
        $this->assertOwner($connection, $pdo, $configuration);
        CfbEloReleaseSelection::assertPayloadBudget($started);
        CfbEloReleaseSelection::assertPayloadBudget($current);
        if (count($current) > 1 || ($started !== [] && count($current) !== 1)) {
            throw new EloAdmissionRefused('cfb_current_release_not_unique', [], []);
        }
        if ($current === []) {
            return null;
        }
        $row = $current[0];
        try {
            $frozen = is_string($row['configuration']) ? json_decode($row['configuration'], true, 64, JSON_THROW_ON_ERROR) : null;
            $metadata = is_string($row['metadata']) ? json_decode($row['metadata'], true, 32, JSON_THROW_ON_ERROR) : null;
        } catch (JsonException) {
            throw new EloAdmissionRefused('cfb_execution_profile_frozen_release_mismatch', [], []);
        }
        $projection = [...$row, 'configuration' => $frozen, 'metadata' => $metadata];
        if ($this->router->isPreIntegrityRelease($projection, $row['configuration_hash'])) {
            if ($started !== []) {
                throw new EloAdmissionRefused('cfb_prospective_cutover_cannot_resume_legacy', [], []);
            }

            return null;
        }
        $profile = $this->router->forFrozenRelease($projection, $row['configuration_hash']);
        if ($profile->name === CfbEloExecutionProfile::source147()->name) {
            if ($started !== []) {
                throw new EloAdmissionRefused('cfb_prospective_cutover_cannot_resume_legacy', [], []);
            }

            return null;
        }
        $binding = is_array($metadata) ? ($metadata['cfb_elo_execution'] ?? null) : null;
        $expected = CfbCurrentReleaseExpectation::fromArray([
            'release_public_id' => $row['public_id'], 'configuration_hash' => $row['configuration_hash'],
            'code_revision' => $row['code_revision'],
            'write_target_fingerprint' => is_array($binding) ? ($binding['write_target_fingerprint'] ?? null) : null,
            'ledger_configuration_hash' => is_array($binding) ? ($binding['ledger_configuration_hash'] ?? null) : null,
        ]);
        // Validate current approval/target/profile before this context can precede provider I/O.
        // The empty preflight releases its SQL/cache locks before returning.
        $this->authority->runPrepared($this->authority->prepare($expected->toArray(), $profile), fn () => null);
        $this->assertOwner($connection, $pdo, $configuration);

        return new CfbEloActiveContext($profile, $expected);
    }

    private function assertOwner(Connection $connection, PDO $pdo, CfbEloRuntimeConfiguration $configuration): void
    {
        $configuration->assertUnchanged();
        if (DB::connection() !== $connection || $connection->getRawPdo() !== $pdo
            || $connection->getTablePrefix() !== '' || $connection->transactionLevel() !== 0 || $pdo->inTransaction()) {
            throw new EloAdmissionRefused('cfb_release_context_requires_fresh_original_store', [], []);
        }
    }
}
