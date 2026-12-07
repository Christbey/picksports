<?php

namespace App\Http\Resources\CFB;

use App\Models\CFB\PlayerStat;
use App\Services\CFB\Data\CfbPlayerCreditConsumer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PlayerStatResource extends JsonResource
{
    private ?array $creditBatch = null;

    public static function collection($resource)
    {
        return new PlayerStatCollection($resource);
    }

    /** Internal authority-service batch, never request data. */
    public function withCreditBatch(array $proofs): self
    {
        $this->creditBatch = $proofs;

        return $this;
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $credit = app(CfbPlayerCreditConsumer::class);
        $row = $this->resource;
        $proofs = $this->creditBatch ?? ($row instanceof PlayerStat ? $credit->proofs(collect([$row])) : []);
        $authority = $row instanceof PlayerStat ? $credit->publicProof($row, $proofs, CfbPlayerCreditConsumer::statFields()) : null;
        $data = [
            'id' => $this->id,
            'player_id' => $this->player_id,
            'game_id' => $this->game_id,
            'team_id' => $this->team_id,
            'passing_completions' => $this->passing_completions,
            'passing_attempts' => $this->passing_attempts,
            'passing_yards' => $this->passing_yards,
            'passing_touchdowns' => $this->passing_touchdowns,
            'interceptions_thrown' => $this->interceptions_thrown,
            'rushing_attempts' => $this->rushing_attempts,
            'rushing_yards' => $this->rushing_yards,
            'rushing_touchdowns' => $this->rushing_touchdowns,
            'receptions' => $this->receptions,
            'receiving_yards' => $this->receiving_yards,
            'receiving_touchdowns' => $this->receiving_touchdowns,
            'receiving_targets' => $this->receiving_targets,
            'tackles_total' => $this->tackles_total,
            'sacks' => $this->sacks,
            'interceptions' => $this->interceptions,
            'passes_defended' => $this->passes_defended,
            'fumbles_recovered' => $this->fumbles_recovered,
            'field_goals_made' => $this->field_goals_made,
            'field_goals_attempted' => $this->field_goals_attempted,
            'extra_points_made' => $this->extra_points_made,
            'extra_points_attempted' => $this->extra_points_attempted,
            'total_yards' => (int) (($this->passing_yards ?? 0) + ($this->rushing_yards ?? 0) + ($this->receiving_yards ?? 0)),
            'total_touchdowns' => (int) (($this->passing_touchdowns ?? 0) + ($this->rushing_touchdowns ?? 0) + ($this->receiving_touchdowns ?? 0)),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'player' => PlayerResource::make($this->whenLoaded('player')),
            'game' => GameResource::make($this->whenLoaded('game')),
            'team' => TeamResource::make($this->whenLoaded('team')),
        ];
        if ($authority !== null) {
            foreach (CfbPlayerCreditConsumer::statFields() as $field) {
                if (array_key_exists($field, $data)) {
                    $data[$field] = $credit->value($row, $field, $proofs);
                }
            }
            $coverage = [];
            foreach (['total_yards' => ['passing_yards', 'rushing_yards', 'receiving_yards'],
                'total_touchdowns' => ['passing_touchdowns', 'rushing_touchdowns', 'receiving_touchdowns']] as $total => $fields) {
                $values = array_map(fn ($field) => $credit->value($row, $field, $proofs), $fields);
                $observed = array_filter($values, fn ($value) => $value !== null);
                $complete = count($observed) === count($fields);
                $data[$total] = $complete ? array_sum($observed) : null;
                $coverage[$total] = ['state' => $complete ? 'complete' : 'partial',
                    'observed_fields' => count($observed), 'required_fields' => count($fields),
                    'observed_subtotal' => $observed === [] ? null : array_sum($observed)];
            }
            $data['derived_coverage'] = $coverage;
            $data['field_authority'] = $authority;
            $data['has_observed_stat'] = $credit->hasObservation($row, $proofs);
        }

        return $data;
    }
}
