<?php

namespace App\Services\Validation;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** Scheduled work age, separate from scoreboard data freshness. All schedule clocks are Central. */
final class NbaScoreboardCadence
{
    public static function dailyTime(): string
    {
        return config('healthchecks.nba_scoreboard_cadence.daily', '01:00');
    }

    public static function liveStart(): string
    {
        return config('healthchecks.nba_scoreboard_cadence.live_start', '18:00');
    }

    public static function liveEnd(): string
    {
        return config('healthchecks.nba_scoreboard_cadence.live_end', '03:00');
    }

    public function age(CarbonInterface $now, CarbonInterface $success, bool $inline, ?string $commandDay = null): array
    {
        $now = CarbonImmutable::instance($now)->setTimezone('America/Chicago');
        $success = CarbonImmutable::instance($success)->setTimezone('America/Chicago');
        if ($inline) {
            $due = $now->setTimeFromTimeString(self::dailyTime());
            if ($due->gt($now)) {
                $due = $due->subDay();
            }
            $previous = $due->subDay();
            $age = $commandDay !== null && $commandDay >= $due->toDateString() ? 0
                : ($commandDay !== null && $commandDay >= $previous->toDateString() ? (int) $due->diffInMinutes($now) : 1440 + (int) $due->diffInMinutes($now));

            return ['scheduled_age_minutes' => $age, 'expected_due_at' => $due->toIso8601String(), 'during_scheduled_window' => true];
        }
        $start = $now->setTimeFromTimeString(self::liveStart());
        $end = $now->setTimeFromTimeString(self::liveEnd());
        if ($now->lt($end)) {
            $start = $start->subDay();
        } elseif ($now->gte($start)) {
            $end = $end->addDay();
        }
        $active = $now->gte($start) && $now->lt($end);
        $previousEnd = $active ? $end->subDay() : $end;
        $age = max(0, (int) $success->diffInMinutes($active ? $now : $previousEnd, false));
        // The first live slot has the normal grace only if the preceding window actually completed.
        if ($active && $success->lt($start) && $success->gte($previousEnd->subMinutes(15))) {
            $age = (int) $start->diffInMinutes($now);
        }

        return ['scheduled_age_minutes' => $age, 'expected_due_at' => ($active ? $now : $previousEnd)->toIso8601String(), 'during_scheduled_window' => $active];
    }

    public function liveMatches(string $command, CarbonInterface $completedAt): bool
    {
        return $command === 'espn:sync-nba-games-scoreboard '.CarbonImmutable::instance($completedAt)->setTimezone('America/Chicago')->format('Ymd');
    }

    public function inlineDay(string $command): ?string
    {
        if (preg_match('/\Aespn:sync-nba-games-scoreboard --sync --from-date=(\d{4}-\d{2}-\d{2}) --to-date=(\d{4}-\d{2}-\d{2})\z/D', $command, $m) !== 1) {
            return null;
        }
        try {
            $day = CarbonImmutable::createFromFormat('!Y-m-d', $m[1], 'America/Chicago');

            return $day->toDateString() === $m[1] && $day->addDays(7)->toDateString() === $m[2] ? $m[1] : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
