<?php

namespace App\Models;

use App\Support\Models\GuardsCoreEvidenceMutations;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class PredictionEvaluation extends Model
{
    use GuardsCoreEvidenceMutations;

    protected $fillable = [
        'canonical_prediction_id',
        'sport_event_id',
        'sport_event_result_id',
        'evaluation_revision',
        'supersedes_prediction_evaluation_id',
        'sport',
        'prediction_phase',
        'scoring_version',
        'evaluation_hash',
        'prediction_table',
        'prediction_id',
        'game_id',
        'model_version',
        'feature_version',
        'blend_version',
        'actuals',
        'errors',
        'market_comparison',
        'evaluated_at',
    ];

    protected function casts(): array
    {
        return [
            'actuals' => 'array',
            'errors' => 'array',
            'market_comparison' => 'array',
            'evaluation_revision' => 'integer',
            'evaluated_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $evaluation): void {
            if ($evaluation->getOriginal('canonical_prediction_id') !== null || in_array($evaluation->getOriginal('blend_version'), ['nfl-prop-shadow-v1', 'nfl-game-simulation-shadow-v1'], true)) {
                throw new LogicException(in_array($evaluation->getOriginal('blend_version'), ['nfl-prop-shadow-v1', 'nfl-game-simulation-shadow-v1'], true) ? 'NFL shadow evaluations are immutable.' : 'Canonical prediction evaluations are immutable.');
            }
        });

        static::deleting(function (self $evaluation): void {
            if ($evaluation->getOriginal('canonical_prediction_id') !== null || in_array($evaluation->getOriginal('blend_version'), ['nfl-prop-shadow-v1', 'nfl-game-simulation-shadow-v1'], true)) {
                throw new LogicException(in_array($evaluation->getOriginal('blend_version'), ['nfl-prop-shadow-v1', 'nfl-game-simulation-shadow-v1'], true) ? 'NFL shadow evaluations are immutable.' : 'Canonical prediction evaluations are immutable.');
            }
        });
    }

    /** Correlated against the evaluation, including when a correction is pending. */
    public static function latestResultId(): Builder
    {
        return SportEventResult::query()
            ->select('id')
            ->whereColumn('sport_event_results.sport_event_id', 'prediction_evaluations.sport_event_id')
            ->orderByDesc('revision')
            ->limit(1);
    }

    public function canonicalPrediction(): BelongsTo
    {
        return $this->belongsTo(CanonicalPrediction::class);
    }

    public function sportEvent(): BelongsTo
    {
        return $this->belongsTo(SportEvent::class);
    }

    public function eventResult(): BelongsTo
    {
        return $this->belongsTo(SportEventResult::class, 'sport_event_result_id');
    }

    public function supersedes(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_prediction_evaluation_id');
    }

    public function corrections(): HasMany
    {
        return $this->hasMany(self::class, 'supersedes_prediction_evaluation_id');
    }
}
