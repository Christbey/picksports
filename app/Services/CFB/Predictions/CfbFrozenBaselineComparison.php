<?php

namespace App\Services\CFB\Predictions;

use App\Services\CFB\Elo\CfbEloExecutionProfile;
use Carbon\CarbonImmutable;

/** Fixed-coefficient diagnostics on frozen pregame evidence; never fits on held-out outcomes. */
class CfbFrozenBaselineComparison
{
    public function evaluate(array $inputs, CarbonImmutable $capturedAt, CarbonImmutable $kickoff, float $actualMargin): array
    {
        if ($capturedAt->gte($kickoff)) {
            return ['excluded' => 'snapshot_not_pregame'];
        }
        $asOf = $capturedAt;
        $safeEvidence = static function (mixed $observed) use ($asOf): bool {
            if (! is_string($observed) || $observed === '') {
                return false;
            }
            try {
                return CarbonImmutable::parse($observed)->lte($asOf);
            } catch (\Throwable) {
                return false;
            }
        };
        $hfa = data_get($inputs, 'event.neutral_site', false) ? 0.0 : 2.2;
        $fpiAvailable = $eloAvailable = true;
        $unsupportedProfile = false;
        foreach (['home', 'away'] as $side) {
            $fpiAvailable = $fpiAvailable && is_numeric(data_get($inputs, $side.'.metrics.fpi'))
                && data_get($inputs, $side.'.rating_evidence.source') === 'cfbd_fpi'
                && data_get($inputs, $side.'.rating_evidence.units') === 'points_above_average'
                && (int) data_get($inputs, $side.'.rating_evidence.season') === (int) data_get($inputs, 'event.season')
                && $safeEvidence(data_get($inputs, $side.'.rating_evidence.observed_at'));
            $evidence = data_get($inputs, $side.'.elo_evidence');
            $supported = $this->supportedEloEvidence($evidence);
            $unsupportedProfile = $unsupportedProfile || (data_get($evidence, 'qualified') === true
                && data_get($evidence, 'model_version') === 'cfb-elo-2.0.3' && ! $supported);
            $eloAvailable = $eloAvailable && is_numeric(data_get($inputs, $side.'.elo'))
                && data_get($inputs, $side.'.elo_evidence.qualified') === true
                && $supported
                && $safeEvidence(data_get($inputs, $side.'.elo_evidence.observed_at'));
        }
        $mixedProfiles = $eloAvailable && data_get($inputs, 'home.elo_evidence.model_version') !== data_get($inputs, 'away.elo_evidence.model_version');
        $eloAvailable = $eloAvailable && ! $mixedProfiles;
        $margins = [];
        if ($fpiAvailable) {
            $margins['fpi'] = $inputs['home']['metrics']['fpi'] - $inputs['away']['metrics']['fpi'] + $hfa;
        }
        if ($eloAvailable) {
            $margins['corrected_elo'] = ($inputs['home']['elo'] - $inputs['away']['elo']) / 25 + $hfa;
        }
        if ($eloAvailable && $fpiAvailable) {
            $margins['fixed_half_blend'] = ($margins['fpi'] + $margins['corrected_elo']) / 2;
        }

        return ['margins' => $margins, 'errors' => array_map(fn ($margin) => $margin - $actualMargin, $margins),
            'paired' => $eloAvailable && $fpiAvailable,
            'evidence_coverage' => $this->evidenceCoverage($inputs, $fpiAvailable, $eloAvailable, $asOf),
            'unavailable' => array_values(array_filter([$fpiAvailable ? null : 'fpi_missing_contemporaneous_provenance',
                $eloAvailable ? null : ($mixedProfiles ? 'corrected_elo_mixed_execution_profiles'
                    : ($unsupportedProfile ? 'corrected_elo_unsupported_execution_profile' : 'corrected_elo_missing_contemporaneous_provenance'))]))];
    }

    /** Read-only frozen compatibility, never current release or write approval. */
    private function supportedEloEvidence(mixed $evidence): bool
    {
        if (! is_array($evidence)) {
            return false;
        }
        if (($evidence['model_version'] ?? null) === CfbEloExecutionProfile::source147()->modelVersion) {
            return true; // Preserve the published historical comparison contract.
        }
        $profile = CfbEloExecutionProfile::prospectiveFinalRecovery();
        $policy = data_get($evidence, 'ancestor_capture.execution_profile');
        $expected = $profile->integrityConfiguration();
        if (($evidence['model_version'] ?? null) !== $profile->modelVersion
            || ($evidence['record_time_policy'] ?? null) !== $profile->recordTimePolicy
            || data_get($evidence, 'ancestor_capture.policy') !== 'cfb-owned-ancestor-input-cohort-v2'
            || ! is_array($policy) || count($policy) !== count($expected)) {
            return false;
        }
        foreach ($expected as $key => $value) {
            if (($policy[$key] ?? null) !== $value) {
                return false;
            }
        }

        return true;
    }

    /** Exclusive buckets allow totals to add up; cumulative flags intentionally overlap. */
    public function spreadBuckets(?float $homeLine): array
    {
        if ($homeLine === null) {
            return ['exclusive' => 'missing_market_spread', 'cumulative' => []];
        }
        $size = abs($homeLine);

        return ['exclusive' => match (true) {
            $size >= 35 => '35_plus', $size >= 28 => '28_to_under_35',
            $size >= 20 => '20_to_under_28', default => 'under_20',
        }, 'cumulative' => array_values(array_filter([
            $size >= 20 ? '20_plus' : null, $size >= 28 ? '28_plus' : null, $size >= 35 ? '35_plus' : null,
        ]))];
    }

    private function evidenceCoverage(array $inputs, bool $fpiAvailable, bool $eloAvailable, CarbonImmutable $capturedAt): array
    {
        $coverage = ['opponent_strength' => ['fpi' => $fpiAvailable ? 'both_teams_contemporaneous' : 'missing_or_unverified',
            'elo' => $eloAvailable ? 'both_teams_contemporaneous' : 'missing_or_unverified']];
        foreach (['pace' => ['plays_per_game', 'seconds_per_play'],
            'late_game' => ['fourth_quarter_margin', 'garbage_time_scoring_rate']] as $group => $fields) {
            foreach (['home', 'away'] as $side) {
                $evidence = data_get($inputs, $side.'.large_spread_evidence');
                $observed = data_get($evidence, 'latest_source_observed_at');
                try {
                    $safe = is_string($observed) && CarbonImmutable::parse($observed)->lte($capturedAt);
                } catch (\Throwable) {
                    $safe = false;
                }
                if ($safe && is_array(data_get($evidence, $group))) {
                    $coverage[$group][$side] = [...$evidence[$group], 'applied_to_prediction' => false];

                    continue;
                }
                $values = [];
                foreach ($fields as $field) {
                    $value = data_get($inputs, $side.'.metrics.'.$field);
                    if (is_numeric($value)) {
                        $values[$field] = (float) $value;
                    }
                }
                $coverage[$group][$side] = ['status' => $values ? 'frozen_values_available_not_applied' : 'missing_frozen_evidence', 'values' => $values];
            }
        }

        return $coverage;
    }

    public function summarize(array $errors): array
    {
        return ['n' => count($errors), 'mae' => $errors ? round(array_sum(array_map('abs', $errors)) / count($errors), 4) : null,
            'bias' => $errors ? round(array_sum($errors) / count($errors), 4) : null];
    }
}
