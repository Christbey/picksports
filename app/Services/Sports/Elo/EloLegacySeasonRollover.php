<?php

namespace App\Services\Sports\Elo;

use App\Exceptions\EloAdmissionRefused;
use App\Models\SportEloLegacyRollover;
use App\Services\Predictions\CanonicalPayloadHasher;

/** Explicit legacy season operation; does not create managed heads or historical source approval. */
class EloLegacySeasonRollover
{
    private const VERSION = 'legacy-season-v1';

    private const FIELDS = ['sport', 'team_id', 'season', 'legacy_version', 'configuration_hash', 'baseline_kind',
        'rating_before', 'baseline_rating', 'rating_after', 'regression_factor', 'source_history_table',
        'source_history_id', 'source_history_hash', 'recorded_at', 'recorded_timezone'];

    public function __construct(private readonly EloLegacyPersistence $persistence, private readonly CanonicalPayloadHasher $hasher) {}

    public function execute(string $sport, int $season, int $default, float $factor): array
    {
        if (! in_array($sport, ['nfl', 'cbb', 'wcbb'], true) || $season < 1900 || $season > (int) now()->year + 1
            || ! is_finite($factor) || $factor < 0 || $factor > 1) {
            throw new EloAdmissionRefused('legacy_rollover_scope_invalid', [], []);
        }
        try {
            app(EloFixedScale::class)->factor($factor);
        } catch (\DomainException) {
            throw new EloAdmissionRefused('legacy_rollover_factor_precision', [], []);
        }
        $namespace = 'App\\Models\\'.strtoupper($sport).'\\';
        $teamClass = $namespace.'Team';
        $historyClass = $namespace.'EloRating';
        $prototype = new $teamClass;
        $connection = $prototype->getConnection();
        $pdo = $connection->getPdo();
        if ($connection->transactionLevel() !== 0 || $pdo->inTransaction()) {
            throw new EloAdmissionRefused('legacy_rollover_requires_standalone_entry', [], []);
        }
        $dateField = $sport === 'wcbb' ? 'game_date' : 'date';
        $configuration = $this->hasher->hash(['version' => self::VERSION, 'sport' => $sport, 'default' => $default,
            'factor' => $this->persistence->decimal($factor), 'history_date' => $dateField]);

        return $connection->transaction(function () use ($sport, $season, $default, $factor, $teamClass, $historyClass, $connection, $pdo, $dateField, $configuration): array {
            if (app(EloAdmissionMode::class)->managed($sport, $connection)) {
                throw new EloAdmissionRefused('legacy_rollover_cannot_write_managed_state', [], []);
            }
            // No Event or Game parent locks are requested after this sorted Team lock set.
            $teams = $teamClass::on($connection->getName())->orderBy('id')->lockForUpdate()->limit(10001)->get();
            if ($teams->count() > 10000 || $teams->contains(fn ($team) => $team->getConnection() !== $connection)) {
                throw new EloAdmissionRefused('legacy_rollover_roster_scope', [], []);
            }
            $history = (new $historyClass)->setConnection($connection->getName());
            $receipts = (new SportEloLegacyRollover)->setConnection($connection->getName());
            if ($history->getConnection() !== $connection || $receipts->getConnection() !== $connection) {
                throw new EloAdmissionRefused('legacy_rollover_connection_changed', [], []);
            }
            $existing = $receipts->newQuery()->where('sport', $sport)->where('season', $season)
                ->orderBy('team_id')->lockForUpdate()->limit(10001)->get()->keyBy('team_id');
            if ($existing->count() > 10000 || $existing->keys()->diff($teams->modelKeys())->isNotEmpty()) {
                throw new EloAdmissionRefused('legacy_rollover_receipt_roster_changed', [], []);
            }
            $targetHistory = [];
            foreach ($teams as $team) {
                $targetHistory[$team->id] = $history->newQuery()->where('team_id', $team->id)->where('season', $season)
                    ->orderBy('id')->lockForUpdate()->limit(1)->first(['id']) !== null;
            }
            if ($existing->isEmpty() && in_array(true, $targetHistory, true)) {
                if (in_array(false, $targetHistory, true)) {
                    throw new EloAdmissionRefused('legacy_partial_rollover_history_requires_review', [], []);
                }
                // Preserve an existing complete historical no-op, without inventing new receipts or approval.
                if ($connection->getPdo() !== $pdo) {
                    throw new EloAdmissionRefused('legacy_rollover_connection_changed', [], []);
                }

                return ['changed' => 0, 'reused' => 0, 'unreceipted_history_preserved' => $teams->count()];
            }
            $plans = [];
            foreach ($teams as $team) {
                $prior = $history->newQuery()->where('team_id', $team->id)->where('season', '<', $season)
                    ->orderByDesc('season')->orderByDesc($dateField)->orderByDesc('id')->lockForUpdate()->first();
                $sourceHash = $prior === null ? null : $this->hasher->hash(['id' => (int) $prior->id,
                    'team_id' => (int) $prior->team_id, 'season' => (int) $prior->season,
                    'date' => $this->persistence->scalar($dateField, $prior->getRawOriginal($dateField)),
                    'rating' => $this->persistence->decimal($prior->getRawOriginal('elo_rating'))]);
                if ($receipt = $existing->get($team->id)) {
                    $payload = $this->payload($receipt);
                    if ($receipt->legacy_version !== self::VERSION || $receipt->configuration_hash !== $configuration
                        || $receipt->source_history_id !== $prior?->id || $receipt->source_history_hash !== $sourceHash
                        || ! hash_equals($receipt->receipt_hash, $this->hasher->hash($payload))) {
                        throw new EloAdmissionRefused('legacy_rollover_receipt_conflict', [], []);
                    }

                    continue;
                }
                if ($targetHistory[$team->id]) {
                    throw new EloAdmissionRefused('legacy_partial_rollover_history_requires_review', [], []);
                }
                $before = $team->getRawOriginal('elo_rating');
                $baseline = (int) ($team->elo_rating ?? $default);
                if ($prior !== null) {
                    $baseline = (int) round((float) $prior->elo_rating);
                }
                $after = (int) round(($baseline * (1 - $factor)) + ($default * $factor));
                $plans[] = ['team' => $team, 'prior' => $prior, 'after' => $after, 'payload' => [
                    'sport' => $sport, 'team_id' => $team->id, 'season' => $season, 'legacy_version' => self::VERSION,
                    'configuration_hash' => $configuration, 'baseline_kind' => $prior !== null ? 'prior_history' : ($before === null ? 'declared_default' : 'current_projection'),
                    'rating_before' => $before, 'baseline_rating' => $baseline, 'rating_after' => $after, 'regression_factor' => $factor,
                    'source_history_table' => $history->getTable(), 'source_history_id' => $prior?->id, 'source_history_hash' => $sourceHash,
                    'recorded_at' => now('UTC')->format('Y-m-d H:i:s.u'), 'recorded_timezone' => 'UTC',
                ]];
            }
            // Validate the entire selected operation before its first projection write.
            foreach ($plans as $plan) {
                $this->persistence->updateRating($plan['team'], $plan['after'], $connection);
            }
            foreach ($plans as $plan) {
                $team = $plan['team'];
                if ($sport === 'nfl') {
                    $delta = $plan['prior'] !== null ? round((float) $plan['after'] - (float) $plan['prior']->elo_rating, 1) : 0;
                    $this->persistence->history($history, $connection,
                        ['team_id' => $team->id, 'season' => $season, 'week' => 0], [
                            'game_id' => null, 'date' => today()->toDateString(),
                            'elo_rating' => $plan['after'], 'elo_change' => $delta,
                        ]);
                }
                $record = new SportEloLegacyRollover;
                $record->setConnection($connection->getName());
                $payload = $this->payloadFromArray($plan['payload']);
                $this->persistence->history($record, $connection,
                    ['sport' => $sport, 'team_id' => $team->id, 'season' => $season],
                    [...$plan['payload'], 'receipt_hash' => $this->hasher->hash($payload)], true);
            }
            if ($connection->getPdo() !== $pdo) {
                throw new EloAdmissionRefused('legacy_rollover_connection_changed', [], []);
            }

            return ['changed' => count($plans), 'reused' => $existing->count(), 'unreceipted_history_preserved' => 0];
        });
    }

    private function payload(SportEloLegacyRollover $receipt): array
    {
        $values = [];
        foreach (self::FIELDS as $field) {
            $values[$field] = $receipt->getRawOriginal($field);
        }

        return $this->payloadFromArray($values);
    }

    private function payloadFromArray(array $values): array
    {
        $result = [];
        foreach (self::FIELDS as $field) {
            $result[$field] = $this->persistence->scalar($field, $values[$field]);
        }

        return $result;
    }
}
