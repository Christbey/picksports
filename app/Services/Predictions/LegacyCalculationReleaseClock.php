<?php

namespace App\Services\Predictions;

use App\Exceptions\Predictions\PredictionLifecycleException;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/** Historical wall timestamps do not prove which repeated-hour instant occurred. */
final class LegacyCalculationReleaseClock
{
    public static function assertWindowCertain(Builder|QueryBuilder $query, CarbonImmutable $instant): void
    {
        $zone = new DateTimeZone((string) config('app.timezone', 'UTC'));
        $at = $instant->getTimestamp();
        $transitions = $zone->getTransitions($at - 172800, $at + 172800);
        if ($transitions === false) {
            return;
        }
        $previous = null;
        foreach ($transitions as $transition) {
            $offset = $transition['offset'];
            if ($previous !== null && $offset < $previous) {
                $boundary = $transition['ts'];
                $difference = $previous - $offset;
                if ($at >= $boundary - $difference && $at < $boundary + $difference) {
                    // For a whole-second legacy wall value w, the two candidates are
                    // w - previous and w - offset. Refuse only if they straddle this query.
                    $lower = gmdate('Y-m-d H:i:s', $at + $offset);
                    $upper = gmdate('Y-m-d H:i:s', $at + $previous);
                    $start = gmdate('Y-m-d H:i:s', $boundary + $offset);
                    $end = gmdate('Y-m-d H:i:s', $boundary + $previous);
                    $uncertain = (clone $query)->where(function ($rows) use ($lower, $upper, $start, $end): void {
                        foreach (['effective_at', 'retired_at'] as $field) {
                            $rows->orWhere(function ($row) use ($field, $lower, $upper, $start, $end): void {
                                $row->whereNull($field.'_utc')->whereNotNull($field)
                                    ->where($field, '>=', $start)->where($field, '<', $end)
                                    ->where($field, '>', $lower)->where($field, '<=', $upper);
                            });
                        }
                    })->exists();
                    if ($uncertain) {
                        throw new PredictionLifecycleException('Legacy calculation release window has an ambiguous historical instant.');
                    }
                }
            }
            $previous = $offset;
        }
    }

    public static function uniqueInstant(string $value): CarbonImmutable
    {
        $wall = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        if ($wall === false || $wall->format('Y-m-d H:i:s') !== $value) {
            throw new PredictionLifecycleException('Legacy calculation release clock is invalid.');
        }
        $zone = new DateTimeZone((string) config('app.timezone', 'UTC'));
        $naive = $wall->getTimestamp();
        $transitions = $zone->getTransitions($naive - 172800, $naive + 172800);
        $offsets = $transitions === false ? [$zone->getOffset($wall)] : array_column($transitions, 'offset');
        $candidates = [];
        foreach (array_unique($offsets) as $offset) {
            $candidate = CarbonImmutable::createFromTimestampUTC($naive - $offset);
            if ($candidate->setTimezone($zone)->format('Y-m-d H:i:s') === $value) {
                $candidates[$candidate->getTimestamp()] = $candidate;
            }
        }
        if (count($candidates) !== 1) {
            throw new PredictionLifecycleException('Legacy calculation release clock does not identify one historical instant.');
        }

        return array_values($candidates)[0];
    }
}
