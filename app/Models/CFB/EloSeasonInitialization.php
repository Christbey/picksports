<?php

namespace App\Models\CFB;

use App\Casts\UtcEloDateTime;
use Illuminate\Database\Eloquent\Model;

/** Existing CFB initialization storage; no new schema, baseline or approval authority. */
class EloSeasonInitialization extends Model
{
    protected $table = 'cfb_elo_season_initializations';

    // Preserve existing initialization timestamps when acknowledging an unchanged receipt.
    public $timestamps = false;

    protected $fillable = [
        'team_id', 'season', 'model_version', 'prior_rating', 'initial_rating',
        'regression_factor', 'source_rating_id', 'active_slot', 'created_at', 'updated_at', 'recorded_at_utc', 'receipt_hash',
    ];

    protected function casts(): array
    {
        return [
            'team_id' => 'integer', 'season' => 'integer', 'source_rating_id' => 'integer',
            'active_slot' => 'integer', 'prior_rating' => 'decimal:2', 'initial_rating' => 'decimal:2',
            'regression_factor' => 'decimal:4', 'recorded_at_utc' => UtcEloDateTime::class, 'created_at' => 'datetime', 'updated_at' => 'datetime',
        ];
    }
}
