<?php

namespace App\Models;

use App\Casts\UtcEloDateTime;
use App\Models\Concerns\ImmutableEloReceipt;
use Illuminate\Database\Eloquent\Model;

/** Records this explicit legacy operation, never certifies historical or managed-model provenance. */
class SportEloLegacyRollover extends Model
{
    use ImmutableEloReceipt;

    public $timestamps = false;

    protected $table = 'sport_elo_legacy_rollovers';

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['team_id' => 'integer', 'season' => 'integer', 'source_history_id' => 'integer',
            'rating_before' => 'decimal:4', 'baseline_rating' => 'decimal:4', 'rating_after' => 'decimal:4',
            'regression_factor' => 'decimal:7', 'recorded_at' => UtcEloDateTime::class];
    }
}
