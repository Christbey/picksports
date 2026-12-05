<?php

namespace App\Services\CFB\Predictions;

use App\Models\User;
use App\Notifications\CfbForecastCoverageAlert;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

final class CfbForecastCoverageAlerts
{
    public function notify(array $report): string
    {
        $key = 'cfb:forecast-coverage:alert:'.$report['season'];
        $lock = Cache::lock($key.':lock', 60);
        if (! $lock->get()) {
            return 'concurrent_check';
        }
        try {
            if ($report['ready']) {
                Cache::forget($key);

                return 'healthy';
            }
            $facts = collect($report['issues'])->sortBy('game_id')->map(fn ($game) => [
                'game_id' => $game['game_id'], 'kickoff' => $game['kickoff'], 'risk_flags' => $game['risk_flags'], 'prediction_id' => $game['prediction_id'],
            ])->values()->all();
            $hash = hash('sha256', json_encode($facts, JSON_THROW_ON_ERROR));
            if (Cache::get($key) === $hash) {
                return 'deduplicated';
            }
            $admins = User::where('is_admin', true)->whereNotNull('email')->get();
            if ($admins->isEmpty()) {
                return 'no_admin_recipients';
            }
            Notification::send($admins, new CfbForecastCoverageAlert($report));
            Cache::put($key, $hash, now()->addHours(6));

            return 'queued';
        } finally {
            $lock->release();
        }
    }
}
