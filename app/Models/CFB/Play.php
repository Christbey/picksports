<?php

namespace App\Models\CFB;

use App\Services\CFB\Data\CfbArchivedPlays;
use App\Services\ProviderData\HistoricalJsonReader;
use Database\Factories\CfbPlayFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Play extends Model
{
    /** @use HasFactory<CfbPlayFactory> */
    use HasFactory;

    protected $table = 'cfb_plays';

    protected $fillable = [
        'source_revision',
        'source_state',
        'game_id',
        'possession_team_id',
        'espn_play_id',
        'sequence_number',
        'period',
        'clock',
        'down',
        'distance',
        'yards_to_endzone',
        'play_type',
        'play_text',
        'yards_gained',
        'is_scoring_play',
        'is_turnover',
        'is_penalty',
        'is_epa_eligible',
        'expected_points_before',
        'expected_points_after',
        'true_epa',
        'epa_calculated_at',
        'home_score',
        'away_score',
    ];

    public function getSourceStateAttribute(?string $value): mixed
    {
        $decoded = $this->fromJson($value);
        if ($decoded === CfbArchivedPlays::POINTER) {
            return app(CfbArchivedPlays::class)->play((int) $this->game_id, (string) $this->source_revision, (string) $this->espn_play_id);
        }
        if (! is_array($decoded) || ! array_key_exists(HistoricalJsonReader::MARKER, $decoded)) {
            return $decoded;
        }

        return app(HistoricalJsonReader::class)->resolve($this->getTable(), 'source_state', $this->getKey(), $decoded, ['game_id' => $this->game_id, 'espn_play_id' => $this->espn_play_id]);
    }

    protected function casts(): array
    {
        return [
            'source_state' => 'array',
            'is_scoring_play' => 'boolean',
            'is_turnover' => 'boolean',
            'is_penalty' => 'boolean',
            'is_epa_eligible' => 'boolean',
            'expected_points_before' => 'decimal:3',
            'expected_points_after' => 'decimal:3',
            'true_epa' => 'decimal:3',
            'epa_calculated_at' => 'datetime',
        ];
    }

    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class, 'game_id');
    }

    public function possessionTeam(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'possession_team_id');
    }
}
