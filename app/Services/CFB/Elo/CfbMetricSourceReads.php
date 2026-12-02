<?php

namespace App\Services\CFB\Elo;

use App\Exceptions\EloAdmissionRefused;
use App\Services\Predictions\CanonicalPayloadHasher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/** Revalidate the actual ancillary reads after model save callbacks, before commit. */
final class CfbMetricSourceReads
{
    private const MAX_ROWS = 100000;

    private array $reads = [];

    public function read(Builder $query): Collection
    {
        $query = clone $query;
        if ($query->getQuery()->limit === null || $query->getQuery()->limit > self::MAX_ROWS + 1) {
            $query->limit(self::MAX_ROWS + 1);
        }
        $raw = clone $query->toBase();
        $rows = $query->get();
        if ($rows->count() > self::MAX_ROWS) {
            throw new EloAdmissionRefused('cfb_metric_ancillary_source_budget', [], []);
        }
        $attributes = $rows->map(fn ($row) => $row->getRawOriginal())->all();
        $this->reads[] = [$raw, $this->digest($attributes)];

        return $rows;
    }

    public function readRaw(\Illuminate\Database\Query\Builder $query): \Illuminate\Support\Collection
    {
        $query = clone $query;
        $query->lockForUpdate();
        if ($query->limit === null || $query->limit > self::MAX_ROWS + 1) {
            $query->limit(self::MAX_ROWS + 1);
        }
        $rows = $query->get();
        if ($rows->count() > self::MAX_ROWS) {
            throw new EloAdmissionRefused('cfb_metric_ancillary_source_budget', [], []);
        }
        $this->reads[] = [clone $query, $this->digest($rows->map(fn ($row) => (array) $row)->all())];

        return $rows;
    }

    public function verify(): void
    {
        foreach ($this->reads as [$query, $expected]) {
            // Raw builder reads do not dispatch model events or reuse an RR snapshot:
            // the original query retains its current-read lock and exact predicate.
            $rows = (clone $query)->get();
            if ($rows->count() > self::MAX_ROWS
                || ! hash_equals($expected, $this->digest($rows->map(fn ($row) => (array) $row)->all()))) {
                throw new EloAdmissionRefused('cfb_metric_ancillary_sources_changed_during_write', [], []);
            }
        }
    }

    private function digest(array $rows): string
    {
        $context = hash_init('sha256');
        $hasher = app(CanonicalPayloadHasher::class);
        foreach ($rows as $row) {
            hash_update($context, $hasher->encode($row)."\0");
        }

        return hash_final($context);
    }
}
