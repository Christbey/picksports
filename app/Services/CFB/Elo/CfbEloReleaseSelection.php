<?php

namespace App\Services\CFB\Elo;

use App\Exceptions\EloAdmissionRefused;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use PDOException;

/** Shared advisory/locking predicates. These observations never grant lifecycle approval. */
final class CfbEloReleaseSelection
{
    public static function current(Builder $query, CarbonImmutable $now): void
    {
        $query->where('sport', 'cfb')->where('phase', 'pregame')
            ->whereIn('status', ['approved', 'retired'])
            ->whereNull('invalidated_at')->whereNull('invalidated_at_utc');
        CfbEloReleaseClock::possiblyCurrent($query, $now, (string) config('app.timezone', 'UTC'));
        $query->orderBy('id')->limit(3);
    }

    public static function started(Builder $query, CarbonImmutable $now): void
    {
        $driver = $query->getConnection()->getDriverName();
        if (! in_array($driver, ['mysql', 'sqlite'], true)) {
            throw new EloAdmissionRefused('cfb_release_selection_driver_unsupported', [], []);
        }
        $grammar = $query->getGrammar();
        $configuration = $grammar->wrap('configuration');
        $metadata = $grammar->wrap('metadata');
        $length = static fn (string $column): string => $driver === 'sqlite'
            ? 'length(CAST('.$column.' AS BLOB))' : 'LENGTH('.$column.')';
        $jsonType = static fn (string $column, string $path): string => $driver === 'sqlite'
            ? "json_type({$column}, '{$path}')" : "JSON_TYPE(JSON_EXTRACT({$column}, '{$path}'))";
        $model = $driver === 'sqlite' ? "json_extract({$configuration}, '$.inputs.elo_integrity.model_version')"
            : "JSON_UNQUOTE(JSON_EXTRACT({$configuration}, '$.inputs.elo_integrity.model_version'))";
        $configMarker = 'CASE WHEN '.$length($configuration).' > '.CfbEloReleaseReadStore::BYTE_LIMITS['configuration']
            ." THEN 1 ELSE ({$model} = ? OR ".$jsonType($configuration, '$.inputs.elo_integrity.start_evidence_policy').' IS NOT NULL) END';
        $metadataMarker = 'CASE WHEN '.$length($metadata).' > '.CfbEloReleaseReadStore::BYTE_LIMITS['metadata']
            .' THEN 1 ELSE ('.$jsonType($metadata, '$.cfb_elo_execution').' IS NOT NULL) END';
        $query->where('sport', 'cfb')->where('phase', 'pregame')->where('status', '!=', 'draft')
            ->where(function ($timing) use ($now): void {
                // New approvals always have UTC facts. Missing facts on a non-draft
                // prospective record are corrupt/unknown, never proof of a future start.
                $timing->whereNull('effective_at_utc')->orWhere('effective_at_utc', '<=', $now->utc()->format('Y-m-d H:i:s.u'));
            })
            ->where(function ($markers) use ($configMarker, $metadataMarker): void {
                $markers->where('semantic_version', '1.11.2')
                    ->orWhere('semantic_version', 'like', '1.11.2+recovery.%')
                    ->orWhereRaw($configMarker.' = 1', ['cfb-elo-2.0.3'])
                    ->orWhereRaw($metadataMarker.' = 1');
            })
            ->orderBy('id')->limit(1);
    }

    /** @param list<array<string,mixed>> $rows */
    public static function assertPayloadBudget(array $rows): void
    {
        foreach ($rows as $row) {
            foreach (CfbEloReleaseReadStore::BYTE_LIMITS as $field => $cap) {
                if (($row['guard_bytes_'.$field] ?? 0) > $cap) {
                    throw new EloAdmissionRefused('cfb_current_release_payload_budget', [], []);
                }
            }
        }
    }

    /** The raw store queries one fixed, unprefixed platform table. No other failure means legacy mode. */
    public static function missingPlatformTable(PDOException $error, string $driver): bool
    {
        $info = $error->errorInfo;
        if (! is_array($info) || ! is_string($info[2] ?? null)) {
            return false;
        }
        if ($driver === 'sqlite') {
            return ($info[0] ?? null) === 'HY000' && (int) ($info[1] ?? 0) === 1
                && $info[2] === 'no such table: calculation_releases';
        }

        return $driver === 'mysql' && ($info[0] ?? null) === '42S02' && (int) ($info[1] ?? 0) === 1146
            && preg_match("/\\ATable '[^']+\\.calculation_releases' doesn't exist\\z/D", $info[2]) === 1;
    }
}
