<?php

namespace App\Services\Sports\Elo;

use Illuminate\Support\Facades\Log;
use Throwable;

/** A diagnostic event, never a worker-completion or recovery receipt. */
final class EloRefusalDiagnostic
{
    private const COMMANDS = [
        'NBA' => 'nba:calculate-elo',
        'WNBA' => 'wnba:calculate-elo',
        'CBB' => 'cbb:calculate-elo',
        'WCBB' => 'wcbb:calculate-elo',
        'NFL' => 'nfl:calculate-elo',
        'CFB' => 'cfb:calculate-elo',
        'MLB' => 'mlb:calculate-elo',
    ];

    // Deliberately finite: new refusal reasons remain private until reviewed here.
    private const REASONS = [
        'legacy_unrecorded_predecessor_requires_cutover',
        'legacy_unreceipted_history_requires_cutover',
        'legacy_unreceipted_lineage_requires_cutover',
        'legacy_history_pair_invalid',
        'legacy_calendar_source_requires_review',
        'legacy_source_clock_requires_review',
        'legacy_source_game_capacity_requires_review',
        'legacy_source_repeatable_read_required',
        'legacy_source_managed_mode_requires_standalone_entry',
        'legacy_source_gate_missing',
        'legacy_persistence_refused',
        'durable_elo_admission_disabled',
        'elo_command_requires_standalone_entry',
        'elo_foreign_transaction_requires_standalone_entry',
        'legacy_rollover_explicit_season_required',
    ];

    public static function record(string $sport, string $command, string $reason): void
    {
        $knownCommand = isset(self::COMMANDS[$sport]) && self::COMMANDS[$sport] === $command;

        try {
            Log::warning('elo.command.refused', [
                'schema' => 'elo-command-refusal-v1',
                'sport' => $knownCommand ? strtolower($sport) : 'unknown',
                'command' => $knownCommand ? $command : 'unknown',
                'reason' => in_array($reason, self::REASONS, true) ? $reason : 'admission_refused_unknown',
                'exit_code' => 1,
            ]);
        } catch (Throwable) {
            // Diagnostic failure cannot change the original refusal or job outcome.
        }
    }
}
