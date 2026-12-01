<?php

namespace App\Services\CFB\Elo;

use App\Actions\CFB\CalculateElo;
use App\Casts\UtcEloDateTime;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\EloRating;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Sports\Elo\EloLegacyPersistence;
use Carbon\CarbonImmutable;
use Throwable;

/** Prospective server-record time; never derives an observation from kickoff or legacy wall time. */
final class CfbEloReceipt
{
    public function __construct(private readonly ?CfbEloExecutionProfile $executionProfile = null) {}

    public function withExecutionProfile(CfbEloExecutionProfile $profile): self
    {
        return new self($profile);
    }

    public const POLICY = 'cfb-elo-recorded-utc-v1';

    private const HISTORY = ['team_id', 'game_id', 'season', 'week', 'season_type', 'date',
        'elo_before', 'elo_rating', 'elo_change', 'model_version', 'result_fingerprint', 'season_initialization_id'];

    private const INITIALIZATION = ['team_id', 'season', 'model_version', 'prior_rating',
        'initial_rating', 'regression_factor', 'source_rating_id'];

    /** Called only by the new writer/activation, with no caller-controlled observation instant. */
    public function history(array $attributes): array
    {
        $attributes['recorded_at_utc'] = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
        $attributes['receipt_hash'] = $this->hash($attributes, 'history');

        return $attributes;
    }

    public function initialization(array $attributes): array
    {
        $attributes['source_rating_id'] ??= null;
        $attributes['recorded_at_utc'] = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
        $attributes['receipt_hash'] = $this->hash($attributes, 'initialization');

        return $attributes;
    }

    public function requireHistory(array $attributes): void
    {
        $this->requireReceipt($attributes, 'history');
    }

    public function requireInitialization(array $attributes): void
    {
        $this->requireReceipt($attributes, 'initialization');
    }

    private function requireReceipt(array $attributes, string $kind): void
    {
        try {
            if (! is_string($attributes['receipt_hash'] ?? null) || strlen($attributes['receipt_hash']) !== 64
                || ! hash_equals($attributes['receipt_hash'], $this->hash($attributes, $kind))) {
                throw new EloAdmissionRefused('cfb_receipt_missing_or_changed_requires_review', [], []);
            }
        } catch (EloAdmissionRefused $error) {
            throw $error;
        } catch (Throwable) {
            throw new EloAdmissionRefused('cfb_receipt_missing_or_changed_requires_review', [], []);
        }
    }

    private function hash(array $attributes, string $kind): string
    {
        if (($attributes['model_version'] ?? null) !== ($this->executionProfile?->modelVersion ?? CalculateElo::MODEL_VERSION) || ($attributes['recorded_at_utc'] ?? null) === null) {
            throw new EloAdmissionRefused('cfb_receipt_missing_or_changed_requires_review', [], []);
        }
        $scalar = app(EloLegacyPersistence::class);
        $facts = [];
        foreach ($kind === 'history' ? self::HISTORY : self::INITIALIZATION as $field) {
            if (! array_key_exists($field, $attributes)) {
                throw new EloAdmissionRefused('cfb_receipt_fact_missing', [], []);
            }
            $facts[$field] = $scalar->scalar($field, $attributes[$field]);
        }
        // The reconstructed marker is bound; legacy wall timestamps never establish availability.
        if ($kind === 'history') {
            $facts['reconstructed'] = ($attributes['rebuilt_at'] ?? null) !== null;
        }
        $time = (new UtcEloDateTime)->set(new EloRating, 'recorded_at_utc', $attributes['recorded_at_utc'], []);

        return app(CanonicalPayloadHasher::class)->hash(['policy' => self::POLICY, 'kind' => $kind,
            'configuration_hash' => app(CanonicalPayloadHasher::class)->hash($this->executionProfile?->ledgerConfiguration(config('cfb.elo')) ?? config('cfb.elo')),
            'recorded_at_utc' => $time, 'facts' => $facts]);
    }
}
