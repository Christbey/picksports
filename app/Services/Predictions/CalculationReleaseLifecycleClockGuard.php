<?php

namespace App\Services\Predictions;

use Carbon\CarbonImmutable;
use LogicException;
use Throwable;

/** Instance lifecycle changes cannot reopen an already closed historical release. */
final class CalculationReleaseLifecycleClockGuard
{
    /** @param array<string, mixed> $original
     * @param  array<string, mixed>  $changes
     */
    public static function assertMutation(string $status, array $original, array $changes): void
    {
        if (! in_array($status, ['approved', 'retired'], true)) {
            return;
        }
        if ($status === 'retired') {
            foreach (['retired_at', 'retired_at_utc'] as $field) {
                if (array_key_exists($field, $changes) && ($original[$field] ?? null) !== $changes[$field]) {
                    throw new LogicException('A recorded calculation release retirement clock is immutable.');
                }
            }
        }
        $next = $changes['status'] ?? $status;
        foreach (['invalidated_at', 'invalidated_at_utc'] as $field) {
            if (array_key_exists($field, $changes) && ($original[$field] ?? null) !== $changes[$field] && $next !== 'invalidated') {
                throw new LogicException('Calculation release invalidation clocks require an invalidation transition.');
            }
        }
        if ($next !== 'invalidated') {
            return;
        }
        $intended = array_replace($original, $changes);
        if (($intended['invalidated_at'] ?? null) === null
            || ! self::knownPastUtc($intended['invalidated_at_utc'] ?? null, CarbonImmutable::now('UTC'))
            || ! is_string($intended['invalidation_reason'] ?? null) || trim($intended['invalidation_reason']) === '') {
            throw new LogicException('Calculation release invalidation requires an observed UTC clock and reason.');
        }
    }

    public static function knownPastUtc(mixed $value, CarbonImmutable $now): bool
    {
        if (! is_string($value) || strlen($value) !== 26
            || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{6}\z/D', $value) !== 1) {
            return false;
        }
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d H:i:s.u', $value, 'UTC');

            return $date !== null && $date->format('Y-m-d H:i:s.u') === $value && $date->lte($now);
        } catch (Throwable) {
            return false;
        }
    }
}
