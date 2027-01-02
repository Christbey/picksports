<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use UnexpectedValueException;

final class HomePerformanceSnapshot
{
    public const KEY = 'home:performance:snapshot:v2';

    public function latest(): ?array
    {
        $snapshot = Cache::get(self::KEY);

        return $this->valid($snapshot) ? $snapshot : null;
    }

    public function refresh(PerformanceStatistics $statistics): void
    {
        $lock = Cache::lock(self::KEY.':refresh', 300);
        $lock->get(function () use ($statistics, $lock): void {
            $started = now();
            // A delayed duplicate can arrive after the first worker released its lock.
            if (($this->latest()['as_of'] ?? 0) > $started->timestamp - 240) {
                return;
            }

            $snapshot = [
                'as_of' => $started->timestamp,
                'overall' => $statistics->getOverallStats(),
                'recent' => $statistics->getRecentPerformance(),
                'roi' => $statistics->calculateROI(),
            ];

            // Publish the entire result with one write. Never expire the last good
            // snapshot at midnight or remove it before a successful replacement.
            if (! $this->valid($snapshot) || ! $lock->isOwnedByCurrentProcess()) {
                throw new UnexpectedValueException('Invalid homepage snapshot or expired refresh lock.');
            }
            if (! Cache::forever(self::KEY, $snapshot)) {
                throw new UnexpectedValueException('Homepage snapshot could not be stored.');
            }
        });
    }

    private function valid(mixed $snapshot): bool
    {
        if (! is_array($snapshot) || ! is_int($snapshot['as_of'] ?? null)
            || ! is_array($snapshot['recent']['by_sport'] ?? null)) {
            return false;
        }

        foreach ([$snapshot, $snapshot['recent']] as $period) {
            $stats = $period['overall'] ?? null;
            $roi = $period['roi'] ?? null;
            if (! is_int($stats['total_predictions'] ?? null)
                || ! is_numeric($stats['winner_accuracy'] ?? null)
                || ! is_string($stats['win_record'] ?? null)
                || ! is_int($roi['total_bets'] ?? null)
                || ($roi['verified'] ?? false) !== true
                || ($roi['methodology'] ?? null) !== 'settled_pregame_bet_decisions'
                || ! array_key_exists('roi_percentage', $roi)) {
                return false;
            }
        }

        return true;
    }
}
