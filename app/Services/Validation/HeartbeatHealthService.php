<?php

namespace App\Services\Validation;

use App\Models\CommandHeartbeat;
use App\Services\Predictions\PredictionDeliverySource;
use App\Support\MlbSeasonActivity;
use App\Support\SportCatalog;
use Illuminate\Database\Eloquent\Builder;

class HeartbeatHealthService
{
    /** @var list<array<string, mixed>> */
    private array $checks = [];

    /** @param list<string> $sports @return list<array<string, mixed>> */
    public function evaluate(array $sports): array
    {
        $this->checks = [];
        foreach ($sports as $sport) {
            $this->checkSyncHeartbeat($sport);
            $this->checkLiveScoreboardHeartbeat($sport);
            $this->checkPredictionPipelineHeartbeat($sport);
            $this->checkModelPipelineHeartbeat($sport);
            $this->checkOddsHeartbeat($sport);
            $this->checkPlayerPropsHeartbeat($sport);
        }

        return $this->checks;
    }

    protected function checkSyncHeartbeat(string $sport): void
    {
        $inSeason = $this->isActiveSeason($sport);

        if ($sport === 'nba' && $inSeason) {
            $this->checkNbaScoreboardCadence(true);

            return;
        }

        $patterns = [
            "espn:sync-{$sport}-current%",
            "espn:sync-{$sport}-games-scoreboard%",
            "espn:sync-{$sport}-games%",
        ];

        $thresholds = $inSeason
            ? ['warning' => 180, 'failing' => 360]
            : ['warning' => 1440, 'failing' => 4320];

        $this->evaluateCommandFreshness(
            sport: $sport,
            checkType: 'heartbeat_sync',
            commandPatterns: $patterns,
            warningAfterMinutes: $thresholds['warning'],
            failingAfterMinutes: $thresholds['failing'],
            label: 'sync pipeline',
            context: ['in_season' => $inSeason]
        );
    }

    protected function checkLiveScoreboardHeartbeat(string $sport): void
    {
        $inSeason = $this->isActiveSeason($sport);

        if (! $inSeason) {
            $this->recordCheck(
                $sport,
                'heartbeat_live_scoreboard',
                'passing',
                'Off-season. Live scoreboard heartbeat is not strictly required.',
                ['in_season' => false, 'applicable' => false, 'data_freshness_assessed' => false]
            );

            return;
        }

        if ($sport === 'nba') {
            $this->checkNbaScoreboardCadence(false);

            return;
        }

        $gameHours = $this->gameHoursForSport($sport);
        $currentHour = (int) now()->format('H');
        $isDuringGameHours = $gameHours['end'] < $gameHours['start']
            ? ($currentHour >= $gameHours['start'] || $currentHour < $gameHours['end'])
            : ($currentHour >= $gameHours['start'] && $currentHour < $gameHours['end']);

        $warningThreshold = $isDuringGameHours ? 15 : 120;
        $failingThreshold = $isDuringGameHours ? 30 : 240;

        $this->evaluateCommandFreshness(
            sport: $sport,
            checkType: 'heartbeat_live_scoreboard',
            commandPatterns: ["espn:sync-{$sport}-games-scoreboard%"],
            warningAfterMinutes: $warningThreshold,
            failingAfterMinutes: $failingThreshold,
            label: 'live scoreboard sync',
            context: [
                'in_season' => true,
                'is_during_game_hours' => $isDuringGameHours,
                'game_hours' => $gameHours,
                'current_hour' => $currentHour,
            ]
        );
    }

    protected function checkPredictionPipelineHeartbeat(string $sport): void
    {
        if (! in_array($sport, SportCatalog::STALE_PREDICTIONS, true)) {
            $this->recordCheck(
                $sport,
                'heartbeat_prediction_pipeline',
                'passing',
                'Prediction pipeline heartbeat is not applicable for this sport.',
                ['applicable' => false]
            );

            return;
        }

        $inSeason = $this->isActiveSeason($sport);
        $thresholds = $inSeason
            ? ['warning' => 1440, 'failing' => 2880] // 24h / 48h
            : ['warning' => 4320, 'failing' => 10080]; // 3d / 7d

        $this->evaluateCommandFreshness(
            sport: $sport,
            checkType: 'heartbeat_prediction_pipeline',
            commandPatterns: app(PredictionDeliverySource::class)->legacyWriterRetired($sport)
                ? ["{$sport}:generate-canonical-predictions%", "{$sport}:evaluate-canonical-predictions%", "{$sport}:run-pregame-pipeline%"]
                : ["{$sport}:generate-predictions%", "{$sport}:grade-predictions%"],
            warningAfterMinutes: $thresholds['warning'],
            failingAfterMinutes: $thresholds['failing'],
            label: 'prediction pipeline',
            context: ['in_season' => $inSeason, 'applicable' => true]
        );
    }

    protected function checkModelPipelineHeartbeat(string $sport): void
    {
        $inSeason = $this->isActiveSeason($sport);
        $context = ['in_season' => $inSeason];
        if (! $inSeason) {
            $this->evaluateCommandFreshness($sport, 'heartbeat_model_pipeline', [], 1440, 4320, 'model pipeline', $context);

            return;
        }
        if ($sport === 'cfb' && config('prediction_lifecycle.canonical_pipeline.cfb', false)) {
            $this->evaluateCommandFreshness($sport, 'heartbeat_model_pipeline', ['cfb:run-pregame-pipeline%'], 1440, 4320,
                'canonical model pipeline', [...$context, 'completed_worker_required' => true]);

            return;
        }
        $dependencies = ['elo' => ["{$sport}:calculate-elo%"]];
        if (in_array($sport, SportCatalog::TEAM_METRICS, true)) {
            $dependencies['team_metrics'] = ["{$sport}:calculate-team-metrics%"];
        }
        if ($sport === 'nba') {
            // The complete hourly owner acknowledges Elo, both metric rebuilds and forecast refresh.
            $recovery = 'sports:ensure-basketball-predictions nba%--refresh-existing%';
            foreach ($dependencies as &$patterns) {
                $patterns[] = $recovery;
            }
            unset($patterns);
            $dependencies = ['recovery' => [$recovery], ...$dependencies];
        }
        $results = [];
        foreach ($dependencies as $name => $patterns) {
            $results[$name] = $this->commandFreshness($sport, $patterns, $name === 'recovery' ? 75 : 1440, $name === 'recovery' ? 75 : 4320, str_replace('_', ' ', $name), $context);
        }
        $statuses = array_column($results, 'status');
        $status = in_array('failing', $statuses, true) ? 'failing' : (in_array('warning', $statuses, true) ? 'warning' : 'passing');
        $unhealthy = array_keys(array_filter($results, fn (array $result): bool => $result['status'] !== 'passing'));
        $this->recordCheck($sport, 'heartbeat_model_pipeline', $status,
            $status === 'passing' ? 'Model pipeline dependencies are healthy.' : 'Model pipeline has unhealthy dependencies: '.implode(', ', $unhealthy).'.',
            [...$context, 'applicable' => true, 'dependencies' => $results, 'command_patterns' => array_merge(...array_values($dependencies))]);
    }

    protected function checkOddsHeartbeat(string $sport): void
    {
        $inSeason = $this->isActiveSeason($sport);
        $thresholds = $inSeason
            ? ['warning' => 480, 'failing' => 720] // 8h / 12h
            : ['warning' => 1440, 'failing' => 4320]; // 1d / 3d

        $this->evaluateCommandFreshness(
            sport: $sport,
            checkType: 'heartbeat_odds',
            commandPatterns: ["{$sport}:sync-odds%"],
            warningAfterMinutes: $thresholds['warning'],
            failingAfterMinutes: $thresholds['failing'],
            label: 'odds sync',
            context: ['in_season' => $inSeason]
        );
    }

    protected function checkPlayerPropsHeartbeat(string $sport): void
    {
        if (! in_array($sport, SportCatalog::PLAYER_PROPS, true)) {
            $this->recordCheck(
                $sport,
                'heartbeat_player_props',
                'passing',
                'Player props heartbeat is not applicable for this sport.',
                ['applicable' => false]
            );

            return;
        }

        $inSeason = $this->isActiveSeason($sport);
        $thresholds = $inSeason
            ? ['warning' => 1080, 'failing' => 2160] // 18h / 36h
            : ['warning' => 4320, 'failing' => 10080]; // 3d / 7d

        if ($sport === 'cfb' && $inSeason) {
            $this->checkCfbPropWorkload($thresholds);

            return;
        }

        $this->evaluateCommandFreshness(
            sport: $sport,
            checkType: 'heartbeat_player_props',
            commandPatterns: ["{$sport}:sync-player-props%"],
            warningAfterMinutes: $thresholds['warning'],
            failingAfterMinutes: $thresholds['failing'],
            label: 'player props sync',
            context: [
                'in_season' => $inSeason,
                'applicable' => true,
            ]
        );
    }

    private function checkNbaScoreboardCadence(bool $inline): void
    {
        $type = $inline ? 'heartbeat_sync' : 'heartbeat_live_scoreboard';
        $query = fn (string $status) => CommandHeartbeat::query()->where('sport', 'nba')->where('status', $status)
            ->when($status === 'success', fn ($q) => $q->where('source', 'worker'))
            ->where('command', 'like', 'espn:sync-nba-games-scoreboard %')->where('ran_at', '<=', now())
            ->where(function ($q) use ($inline): void {
                if ($inline) {
                    $q->where('command', 'like', '% --sync %')->orWhere('command', 'like', '% --sync');
                } else {
                    $q->where('command', 'not like', '% --sync %')->where('command', 'not like', '% --sync');
                }
            })
            ->latest('ran_at')->latest('id')->first();
        $success = $query('success');
        $failure = $query('failure');
        $warning = $inline ? 180 : 15;
        $failing = $inline ? 360 : 30;
        $cadence = app(NbaScoreboardCadence::class);
        $day = $success && $inline ? $cadence->inlineDay($success->command) : null;
        if ($day !== null && $success && $day > $success->ran_at->setTimezone('America/Chicago')->toDateString()) {
            $day = null;
        }
        $metadata = ['applicable' => true, 'in_season' => true, 'completed_worker_required' => true,
            'completion_scope' => $inline ? 'inline_date_range_command' : 'scoreboard_child_dispatch_only', 'data_freshness_assessed' => false,
            'last_success_at' => $success?->ran_at?->toDateTimeString(), 'last_failure_at' => $failure?->ran_at?->toDateTimeString(),
            'warning_after_minutes' => $warning, 'failing_after_minutes' => $failing];
        if (! $success || ($inline && $day === null) || (! $inline && ! $cadence->liveMatches($success->command, $success->ran_at))) {
            $this->recordCheck('nba', $type, 'failing', 'No successful sync pipeline heartbeat with qualified scheduled scoreboard worker completion recorded.', $metadata);

            return;
        }
        $metadata += ['age_minutes' => (int) abs(now()->diffInMinutes($success->ran_at)), ...$cadence->age(now(), $success->ran_at, $inline, $day)];
        $newerFailure = $failure && ($failure->ran_at->gt($success->ran_at) || ($failure->ran_at->eq($success->ran_at) && $failure->id > $success->id));
        $age = $metadata['scheduled_age_minutes'];
        $status = $newerFailure || $age > $failing ? 'failing' : ($age > $warning ? 'warning' : 'passing');
        $this->recordCheck('nba', $type, $status, $newerFailure ? 'Scheduled scoreboard command failed after its last success; recovery is unverified.' : 'Scoreboard command cadence assessed; provider data freshness is separate.', $metadata);
    }

    private function checkCfbPropWorkload(array $thresholds): void
    {
        $result = $this->commandFreshness('cfb', ['cfb:sync-player-props%'], $thresholds['warning'], $thresholds['failing'], 'player props sync', ['in_season' => true]);
        try {
            $workload = app(CfbPropHeartbeatWorkload::class)->inspect();
        } catch (\Throwable) {
            $this->recordCheck('cfb', 'heartbeat_player_props', 'failing', 'CFB prop workload could not be established.', [...$result['metadata'], 'workload_assessed' => false, 'data_freshness_assessed' => false]);

            return;
        }
        $metadata = [...$result['metadata'], ...$workload, 'workload_assessed' => true, 'data_freshness_assessed' => false];
        if ($workload['unknown_kickoff_games'] > 0) {
            $this->recordCheck('cfb', 'heartbeat_player_props', 'failing', 'Unknown CFB kickoff evidence prevents prop workload qualification.', $metadata);

            return;
        }
        $success = $this->latestHeartbeat('cfb', ['cfb:sync-player-props%'], 'success');
        $failure = $this->latestHeartbeat('cfb', ['cfb:sync-player-props%'], 'failure');
        $newerFailure = $failure && (! $success || $failure->ran_at->gt($success->ran_at) || ($failure->ran_at->eq($success->ran_at) && $failure->id > $success->id));
        if ($newerFailure) {
            $this->recordCheck('cfb', 'heartbeat_player_props', 'failing', 'Player props command failed after its last success; recovery is unverified.',
                [...$metadata, 'last_success_at' => $success?->ran_at?->toDateTimeString(), 'last_failure_at' => $failure->ran_at->toDateTimeString()]);

            return;
        }
        if ($workload['eligible_games'] === 0) {
            $this->recordCheck('cfb', 'heartbeat_player_props', 'passing', 'No current eligible CFB prop work; scheduler execution and provider coverage are not certified.', [...$metadata, 'applicable' => false]);

            return;
        }
        $this->recordCheck('cfb', 'heartbeat_player_props', $result['status'], $result['message'], $metadata);
    }

    /**
     * @param  array<int, string>  $commandPatterns
     * @param  array<string, mixed>  $context
     */
    protected function evaluateCommandFreshness(
        string $sport,
        string $checkType,
        array $commandPatterns,
        int $warningAfterMinutes,
        int $failingAfterMinutes,
        string $label,
        array $context = []
    ): void {
        if (($context['in_season'] ?? true) === false) {
            $this->recordCheck($sport, $checkType, 'passing', ucfirst($label).' is not scheduled in the off-season; data freshness is not certified.',
                [...$context, 'applicable' => false, 'data_freshness_assessed' => false, 'command_patterns' => $commandPatterns]);

            return;
        }
        $result = $this->commandFreshness($sport, $commandPatterns, $warningAfterMinutes, $failingAfterMinutes, $label, $context);
        $this->recordCheck($sport, $checkType, $result['status'], $result['message'], $result['metadata']);
    }

    /** A dependency result is evaluated independently before the pipeline is aggregated. */
    protected function commandFreshness(string $sport, array $commandPatterns, int $warningAfterMinutes, int $failingAfterMinutes, string $label, array $context = []): array
    {
        $completionRequired = (bool) ($context['completed_worker_required'] ?? false);
        $latestSuccess = $this->latestHeartbeat($sport, $commandPatterns, 'success', $completionRequired);
        $latestFailure = $this->latestHeartbeat($sport, $commandPatterns, 'failure', $completionRequired);
        $metadata = [...$context, 'applicable' => true, 'command_patterns' => $commandPatterns,
            'last_success_at' => $latestSuccess?->ran_at?->toDateTimeString(),
            'last_failure_at' => $latestFailure?->ran_at?->toDateTimeString(),
            'last_failure_error' => $latestFailure?->error,
            'warning_after_minutes' => $warningAfterMinutes, 'failing_after_minutes' => $failingAfterMinutes];
        if (! $latestSuccess) {
            return ['status' => 'failing', 'message' => "No successful {$label} heartbeat recorded.".($latestFailure ? " Last failure: {$latestFailure->ran_at?->toDateTimeString()}." : ''), 'metadata' => $metadata];
        }
        $age = (int) abs(now()->diffInMinutes($latestSuccess->ran_at));
        $metadata['age_minutes'] = $age;
        if ($latestFailure && ($latestFailure->ran_at->gt($latestSuccess->ran_at)
            || ($latestFailure->ran_at->eq($latestSuccess->ran_at) && $latestFailure->id > $latestSuccess->id))) {
            return ['status' => 'failing', 'message' => ucfirst($label).' failed after its last successful execution; recovery is unverified.', 'metadata' => $metadata];
        }
        $status = $age > $failingAfterMinutes ? 'failing' : ($age > $warningAfterMinutes ? 'warning' : 'passing');
        $description = ['passing' => 'healthy', 'warning' => 'stale', 'failing' => 'overdue'][$status];

        return ['status' => $status, 'message' => ucfirst($label)." heartbeat is {$description}. Last success {$age} min ago.", 'metadata' => $metadata];
    }

    /**
     * @param  array<int, string>  $commandPatterns
     */
    protected function latestHeartbeat(string $sport, array $commandPatterns, string $status, bool $completedWorkerRequired = false): ?CommandHeartbeat
    {
        return CommandHeartbeat::query()
            ->where('sport', $sport)
            ->where('status', $status)
            ->when($completedWorkerRequired, fn ($query) => $query->where('source', 'worker')
                ->when($status === 'success', fn ($success) => $success->where('metadata->state', 'complete')))
            ->where('ran_at', '<=', now())
            ->where(function (Builder $query) use ($commandPatterns) {
                foreach ($commandPatterns as $index => $pattern) {
                    if ($index === 0) {
                        $query->where('command', 'like', $pattern);
                    } else {
                        $query->orWhere('command', 'like', $pattern);
                    }
                }
            })
            ->latest('ran_at')->latest('id')
            ->first();
    }

    protected function isActiveSeason(string $sport): bool
    {
        if ($sport === 'mlb') {
            return MlbSeasonActivity::isActive();
        }

        return in_array(now()->month, (array) config("healthchecks.season_months.{$sport}", []), true);
    }

    /**
     * @return array{start:int,end:int}
     */
    protected function gameHoursForSport(string $sport): array
    {
        return (array) config("healthchecks.game_hours.{$sport}", ['start' => 12, 'end' => 2]);
    }

    protected function recordCheck(string $sport, string $checkType, string $status, string $message, array $metadata = []): void
    {
        $this->checks[] = ['sport' => $sport, 'check_type' => $checkType, 'status' => $status,
            'message' => $message, 'metadata' => $metadata, 'checked_at' => now()];
    }
}
