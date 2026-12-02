<?php

namespace App\Services\Predictions;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/** Known UTC facts take precedence; nullable legacy values are never backfilled. */
final class CalculationReleaseWindow
{
    public static function constrain(Builder|QueryBuilder $query, CarbonImmutable $instant): void
    {
        LegacyCalculationReleaseClock::assertWindowCertain($query, $instant);
        $utc = $instant->utc()->format('Y-m-d H:i:s.u');
        $local = $instant->setTimezone((string) config('app.timezone', 'UTC'))->format('Y-m-d H:i:s');
        $query->where(function ($start) use ($utc, $local): void {
            $start->where(fn ($known) => $known->whereNotNull('effective_at_utc')->where('effective_at_utc', '<=', $utc))
                ->orWhere(fn ($legacy) => $legacy->whereNull('effective_at_utc')
                    ->whereNotNull('effective_at')->where('effective_at', '<=', $local));
        })->where(function ($end) use ($utc, $local): void {
            $end->where(fn ($known) => $known->whereNotNull('retired_at_utc')->where('retired_at_utc', '>', $utc))
                ->orWhere(fn ($legacy) => $legacy->whereNull('retired_at_utc')
                    ->where(fn ($open) => $open->whereNull('retired_at')->orWhere('retired_at', '>', $local)));
        });
    }

    /** Existing SportEvent wall columns cannot prove the repeated hour. */
    public static function wallComparisonBoundary(CarbonImmutable $instant): string
    {
        $local = $instant->setTimezone((string) config('app.timezone', 'UTC'));
        LegacyCalculationReleaseClock::uniqueInstant($local->format('Y-m-d H:i:s'));

        return $local->format($local->micro === 0 ? 'Y-m-d H:i:s' : 'Y-m-d H:i:s.u');
    }

    /** Preserve the existing display zone while comparing known instants in UTC. */
    public static function earliest(Builder $query): ?CarbonImmutable
    {
        $utcValue = (clone $query)->whereNotNull('effective_at_utc')->min('effective_at_utc');
        $legacyValue = (clone $query)->whereNull('effective_at_utc')->whereNotNull('effective_at')->min('effective_at');
        $timezone = (string) config('app.timezone', 'UTC');
        $utc = $utcValue === null ? null : CarbonImmutable::parse($utcValue, 'UTC');
        $legacy = $legacyValue === null ? null : LegacyCalculationReleaseClock::uniqueInstant($legacyValue);
        $earliest = $utc === null ? $legacy : ($legacy === null || $utc->lte($legacy) ? $utc : $legacy);

        return $earliest?->setTimezone($timezone);
    }
}
