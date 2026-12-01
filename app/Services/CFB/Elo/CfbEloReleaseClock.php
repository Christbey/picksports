<?php

namespace App\Services\CFB\Elo;

use App\Exceptions\EloAdmissionRefused;
use App\Services\Predictions\CalculationReleaseLifecycleClockGuard;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Database\Query\Builder;
use Throwable;

/** Builds a conservative cohort predicate without executing SQL or dispatching model/query events. */
final class CfbEloReleaseClock
{
    public static function possiblyCurrent(Builder $query, CarbonImmutable $now, string $timezone): void
    {
        $utc = $now->utc()->format('Y-m-d H:i:s.u');
        try {
            $zone = new DateTimeZone($timezone);
        } catch (Throwable) {
            throw new EloAdmissionRefused('cfb_release_clock_timezone_invalid', [], []);
        }
        $local = $now->setTimezone($zone)->format('Y-m-d H:i:s');
        $ranges = [];
        $previous = null;
        foreach ($zone->getTransitions($now->getTimestamp() - 172800, $now->getTimestamp() + 172800) ?: [] as $transition) {
            $offset = $transition['offset'];
            if ($previous !== null && $offset < $previous) {
                $difference = $previous - $offset;
                $at = $now->getTimestamp();
                if ($at >= $transition['ts'] - $difference && $at < $transition['ts'] + $difference) {
                    $ranges[] = [
                        'start' => gmdate('Y-m-d H:i:s', $transition['ts'] + $offset),
                        'end' => gmdate('Y-m-d H:i:s', $transition['ts'] + $previous),
                        'lower' => gmdate('Y-m-d H:i:s', $at + $offset),
                        'upper' => gmdate('Y-m-d H:i:s', $at + $previous),
                    ];
                }
            }
            $previous = $offset;
        }
        $uncertain = static function (Builder $q, string $field) use ($ranges): void {
            foreach ($ranges as $range) {
                $q->orWhere(fn ($candidate) => $candidate->where($field, '>=', $range['start'])
                    ->where($field, '<', $range['end'])->where($field, '>', $range['lower'])
                    ->where($field, '<=', $range['upper']));
            }
        };
        $query->where(function ($start) use ($utc, $local, $uncertain): void {
            $start->where(fn ($known) => $known->whereNotNull('effective_at_utc')->where('effective_at_utc', '<=', $utc))
                ->orWhere(fn ($legacy) => $legacy->whereNull('effective_at_utc')->whereNotNull('effective_at')
                    ->where(function ($possible) use ($local, $uncertain): void {
                        $possible->where('effective_at', '<=', $local);
                        $uncertain($possible, 'effective_at');
                    }));
        })->where(function ($end) use ($utc, $local, $uncertain): void {
            $end->where(fn ($known) => $known->whereNotNull('retired_at_utc')->where('retired_at_utc', '>', $utc))
                ->orWhere(fn ($legacy) => $legacy->whereNull('retired_at_utc')->where(function ($possible) use ($local, $uncertain): void {
                    $possible->whereNull('retired_at')->orWhere('retired_at', '>', $local);
                    $uncertain($possible, 'retired_at');
                }));
        });
    }

    /** Prospective authority requires an actual strict UTC DATETIME(6) fact, never a guessed legacy clock. */
    public static function knownPast(mixed $value, CarbonImmutable $now): bool
    {
        return CalculationReleaseLifecycleClockGuard::knownPastUtc($value, $now);
    }
}
