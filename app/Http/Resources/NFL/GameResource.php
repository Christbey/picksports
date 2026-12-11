<?php

namespace App\Http\Resources\NFL;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class GameResource extends JsonResource
{
    public function __construct(mixed $resource, private readonly ?array $liveWinProbability = null)
    {
        parent::__construct($resource);
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'espn_id' => $this->espn_event_id,
            'home_team_id' => $this->home_team_id,
            'away_team_id' => $this->away_team_id,
            'season' => $this->season,
            'season_type' => $this->season_type,
            'week' => $this->week,
            'game_date' => $this->game_date ? date('Y-m-d', strtotime($this->game_date)) : null,
            'game_time' => $this->game_time,
            'venue' => $this->venue_name,
            'venue_name' => $this->venue_name,
            'attendance' => $this->attendance,
            'status' => $this->status,
            'period' => $this->period,
            'clock' => $this->game_clock,
            'game_clock' => $this->game_clock,
            'home_score' => $this->home_score,
            'away_score' => $this->away_score,
            'home_linescores' => $this->home_linescores,
            'away_linescores' => $this->away_linescores,
            'broadcast_networks' => $this->broadcast_networks,
            'quarterback_roles' => $this->resource->quarterbackRoles(),
            'matchup_context' => $this->resource->getAttribute('matchup_context'),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'home_team' => TeamResource::make($this->whenLoaded('homeTeam')),
            'away_team' => TeamResource::make($this->whenLoaded('awayTeam')),
            'team_stats' => TeamStatResource::collection($this->whenLoaded('teamStats')),
            'prediction' => PredictionResource::make($this->whenLoaded('prediction')),
            'live_win_probability' => $this->liveWinProbability,
        ];
    }
}
