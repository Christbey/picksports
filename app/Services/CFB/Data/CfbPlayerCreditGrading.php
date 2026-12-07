<?php

namespace App\Services\CFB\Data;

use App\Models\CFB\PlayerStat;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/** Called only inside the existing CFB Game/stat grading locks. */
class CfbPlayerCreditGrading
{
    public function inspect(Model $prop, Collection $stats): ?array
    {
        $field = match ($prop->market) {
            'player_pass_yds' => 'passing_yards', 'player_rush_yds' => 'rushing_yards',
            'player_reception_yds' => 'receiving_yards', default => null,
        };
        if ($field === null) {
            return null;
        }
        $credit = app(CfbPlayerCreditConsumer::class);
        $affected = $stats->filter(fn ($row) => $row instanceof PlayerStat && $credit->affectedField($row, $field));
        if ($affected->isEmpty()) {
            return null;
        }
        $proofs = $credit->proofs($affected);
        $rows = [];
        $allowed = true;
        foreach ($affected as $row) {
            $state = $credit->state($row, $field, $proofs);
            $allowed = $allowed && ($state['admitted'] ?? false) && ($state['readable'] ?? false)
                && in_array($state['state'] ?? null, ['observed', 'corrected'], true) && $credit->value($row, $field, $proofs) !== null;
            $rows[] = ['stat_id' => $row->id, 'player_id' => $row->player_id,
                'receipt_id' => $proofs[$row->id]['receipt_id'] ?? null, 'fingerprint' => $proofs[$row->id]['fingerprint'] ?? null,
                'field' => $state];
        }

        return ['field' => $field, 'readable' => $allowed, 'rows' => $rows];
    }
}
