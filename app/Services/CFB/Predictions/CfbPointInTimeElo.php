<?php

namespace App\Services\CFB\Predictions;

use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\EloRating;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class CfbPointInTimeElo
{
    public function forTeam(int $teamId, int $season, CarbonImmutable $capturedAt, CarbonImmutable $cutoffAt, float $default = 1500, ?object $owner = null): array
    {
        app(CfbEloInputCapture::class)->assertOwner($owner, $teamId, $season);
        $calculator = app(CfbEloInputCapture::class)->calculator($owner);
        $row = $this->latestObserved($teamId, $season, $capturedAt, $cutoffAt, $owner);
        /* Rating and season initialization are read under the builder's shared Elo write lock. */
        $initial = DB::table('cfb_elo_season_initializations')->where('team_id', $teamId)
            ->where('season', $season)->where('active_slot', 1)->where('model_version', $calculator->executionProfile()->modelVersion)
            ->where('recorded_at_utc', '<=', $capturedAt->utc()->format('Y-m-d H:i:s.u'))
            ->where('recorded_at_utc', '<', $cutoffAt->utc()->format('Y-m-d H:i:s.u'))
            ->orderByDesc('id')->lockForUpdate()->first();
        if ($initial !== null) {
            $calculator->receipts()->requireInitialization((array) $initial);
        }
        if ($row === null && $initial === null) {
            $prior = $this->latestObserved($teamId, $season - 1, $capturedAt, $cutoffAt, $owner);
            $priorInitialization = $prior === null ? null : DB::table('cfb_elo_season_initializations')
                ->where('id', $prior->season_initialization_id)->where('team_id', $teamId)->where('season', $season - 1)
                ->where('active_slot', 1)->where('model_version', $calculator->executionProfile()->modelVersion)
                ->where('recorded_at_utc', '<=', $capturedAt->utc()->format('Y-m-d H:i:s.u'))
                ->where('recorded_at_utc', '<', $cutoffAt->utc()->format('Y-m-d H:i:s.u'))->lockForUpdate()->first();
            if ($priorInitialization !== null) {
                $calculator->receipts()->requireInitialization((array) $priorInitialization);
            }
            if ($prior !== null && $priorInitialization !== null) {
                $factor = (float) config('cfb.elo.offseason_regression_factor', .3);
                $default = (float) config('cfb.elo.default_rating', 1500);

                return ['rating' => round((float) $prior->elo_rating * (1 - $factor) + $default * $factor),
                    'evidence' => ['ancestor_capture' => app(CfbEloInputCapture::class)->metadata($owner), 'status' => 'versioned_point_in_time', 'qualified' => true,
                        'model_version' => $prior->model_version, 'units' => 'elo_points', 'season' => $season,
                        'history_id' => null, 'season_initialization_id' => null, 'source_history_id' => $prior->id,
                        'source_season' => $season - 1, 'source_season_initialization_id' => $prior->season_initialization_id,
                        'regression_factor' => $factor, 'prior_rating' => (float) $prior->elo_rating,
                        'default_rating' => $default, 'configuration_hash' => hash('sha256', json_encode($calculator->eloConfiguration(), JSON_THROW_ON_ERROR)),
                        'latest_game_id' => $prior->game_id, 'latest_game_started_at' => $calculator->observedKickoff($prior->game)->toIso8601String(),
                        'observed_at' => $prior->recorded_at_utc->format('Y-m-d\TH:i:s.u\Z'),
                        'record_time_policy' => $calculator->executionProfile()->recordTimePolicy,
                        'source_receipt_hash' => $prior->receipt_hash,
                        'source_initialization_receipt_hash' => $priorInitialization->receipt_hash,
                        'rebuilt_at' => $prior->rebuilt_at === null ? null : $prior->recorded_at_utc->format('Y-m-d\TH:i:s.u\Z'),
                        'source_kind' => 'derived_season_initialization']];
            }
        }
        $model = $row?->model_version ?? $initial?->model_version;
        $initialId = $row?->season_initialization_id ?? $initial?->id;
        $qualified = $model === $calculator->executionProfile()->modelVersion && $initialId !== null && $initial !== null
            && (int) $initialId === (int) $initial->id && $initial->model_version === $model;

        return ['rating' => (float) ($row?->elo_rating ?? $initial?->initial_rating ?? $default),
            'evidence' => [
                'ancestor_capture' => app(CfbEloInputCapture::class)->metadata($owner),
                'status' => $qualified ? 'versioned_point_in_time' : 'unverified_legacy_or_default',
                'qualified' => $qualified, 'model_version' => $model, 'units' => 'elo_points',
                'history_id' => $row?->id, 'season_initialization_id' => $initialId,
                'season' => $season, 'latest_game_id' => $row?->game_id,
                'latest_game_started_at' => $row === null ? null : $calculator->observedKickoff($row->game)->toIso8601String(),
                'observed_at' => $row?->recorded_at_utc?->format('Y-m-d\TH:i:s.u\Z')
                    ?? ($initial === null ? null : CarbonImmutable::parse($initial->recorded_at_utc, 'UTC')->format('Y-m-d\TH:i:s.u\Z')),
                'record_time_policy' => $calculator->executionProfile()->recordTimePolicy,
                'receipt_hash' => $row?->receipt_hash ?? $initial?->receipt_hash,
                'rebuilt_at' => $row?->rebuilt_at === null ? null : $row->recorded_at_utc->format('Y-m-d\TH:i:s.u\Z'),
                'source_kind' => $row ? ($row->rebuilt_at ? 'retrospective_rebuild' : 'recorded_result_update') : ($initial ? 'season_initialization' : 'default'),
            ]];
    }

    private function latestObserved(int $teamId, int $season, CarbonImmutable $capturedAt, CarbonImmutable $cutoffAt, object $owner): ?EloRating
    {
        $asOf = $capturedAt->min($cutoffAt);
        $calculator = app(CfbEloInputCapture::class)->calculator($owner);

        $rows = EloRating::query()->where('team_id', $teamId)->where('season', $season)
            ->where('model_version', $calculator->executionProfile()->modelVersion)
            ->where('recorded_at_utc', '<=', $capturedAt->utc()->format('Y-m-d H:i:s.u'))
            ->where('recorded_at_utc', '<', $cutoffAt->utc()->format('Y-m-d H:i:s.u'))
            ->orderBy('id')->lockForUpdate()->limit(10001)->get();
        if ($rows->count() > 10000) {
            throw new EloAdmissionRefused('cfb_input_history_budget', [], ['history_rows' => 10000]);
        }
        foreach ($rows as $row) {
            $calculator->receipts()->requireHistory($row->getAttributes());
            $row->setRelation('game', app(CfbEloInputCapture::class)->sourceGame($owner, (int) $row->game_id));
            if ($row->game->status !== 'STATUS_FINAL' || ! hash_equals($row->result_fingerprint, $calculator->fingerprint($row->game))) {
                throw new EloAdmissionRefused('cfb_input_recorded_source_changed', [], []);
            }
        }

        return $rows->filter(fn ($row) => $calculator->observedKickoff($row->game)->lessThan($asOf))
            ->sortByDesc(fn ($row) => $calculator->observedKickoff($row->game)->format('Y-m-d H:i:s.u'))->first();
    }
}
