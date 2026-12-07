<?php

namespace App\Services\CFB\Data;

use App\Models\CFB\PlayerStat;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/** Read projection only: this adapter never creates field authority or writes a model. */
class CfbPlayerCreditConsumer
{
    public function __construct(private readonly CfbPlayerCreditAuthority $authority) {}

    public static function statFields(): array
    {
        return array_values(array_diff((new PlayerStat)->getFillable(), ['player_id', 'game_id', 'team_id']));
    }

    public function affectedScopes(): array
    {
        return $this->authority->affectedScopes();
    }

    public function affectedField(PlayerStat $row, string $field): bool
    {
        return in_array($field, $this->affectedScopes()[$row->game_id][$row->player_id] ?? [], true);
    }

    public function proofs(Collection $rows, ?CarbonInterface $asOf = null): array
    {
        $out = [];
        foreach ($rows->filter(fn (PlayerStat $row): bool => $this->authority->rowHasAffectedFields($row))->values()->chunk(500) as $batch) {
            $out += $this->authority->forRows($batch, $asOf);
        }

        return $out;
    }

    public function state(PlayerStat $row, string $field, array $proofs): array
    {
        if ($this->authority->rowHasAffectedFields($row)) {
            return $proofs[$row->id]['fields'][$field] ?? $this->unavailable();
        }
        $value = $row->getAttribute($field);
        $numeric = is_numeric($value) && is_finite((float) $value);

        return ['state' => $numeric ? 'observed' : 'unavailable', 'value' => $numeric ? $value + 0 : null,
            'readable' => $numeric, 'admitted' => false, 'provenance' => $numeric ? ['kind' => 'legacy_projection'] : []];
    }

    public function value(PlayerStat $row, string $field, array $proofs): int|float|null
    {
        $state = $this->state($row, $field, $proofs);
        $value = $state['value'] ?? null;

        return ($state['readable'] ?? false) && in_array($state['state'] ?? null, ['observed', 'corrected'], true)
            && (! $this->affectedField($row, $field) || ($state['admitted'] ?? false))
            && is_numeric($value) && is_finite((float) $value) ? $value + 0 : null;
    }

    /** Public evidence intentionally excludes source paths, locators and private raw decisions. */
    public function publicProof(PlayerStat $row, array $proofs, array $fields): ?array
    {
        if (! $this->authority->rowHasAffectedFields($row)) {
            return null;
        }
        $states = [];
        foreach ($fields as $field) {
            $state = $this->state($row, $field, $proofs);
            $states[$field] = array_intersect_key($state, array_flip(['state', 'value', 'readable', 'admitted']));
        }

        return ['verified' => $proofs[$row->id]['verified'] ?? false, 'receipt_id' => $proofs[$row->id]['receipt_id'] ?? null,
            'fingerprint' => $proofs[$row->id]['fingerprint'] ?? null, 'fields' => $states];
    }

    /** Preserve raw source models and return nonpersistable effective projections only where needed. */
    public function readRows(Collection $rows, ?CarbonInterface $asOf = null): Collection
    {
        $proofs = $this->proofs($rows, $asOf);

        return $rows->map(function (PlayerStat $row) use ($proofs) {
            $public = $this->publicProof($row, $proofs, self::statFields());
            if ($public === null) {
                return $this->hasObservation($row, $proofs) ? $row : null;
            }
            $copy = new CfbPlayerStatReadProjection;
            $copy->setConnection($row->getConnectionName());
            $copy->setRawAttributes($row->getRawOriginal(), true);
            $copy->setRelations($row->getRelations());
            $copy->exists = true;
            foreach (self::statFields() as $field) {
                $copy->setAttribute($field, $this->value($row, $field, $proofs));
            }
            $copy->setRelation('cfbCredit', $public);

            return $copy;
        })->filter()->values();
    }

    public function hasObservation(PlayerStat $row, array $proofs): bool
    {
        foreach (self::statFields() as $field) {
            if ($this->value($row, $field, $proofs) !== null) {
                return true;
            }
        }

        return false;
    }

    private function unavailable(): array
    {
        return ['state' => 'unavailable', 'value' => null, 'readable' => false, 'admitted' => false, 'provenance' => []];
    }
}
