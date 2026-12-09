<?php

namespace App\Services\CFB\Data;

use App\Models\CFB\Game;
use App\Models\CFB\PlayerStat;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/** Batched field-local view. A numeric projection alone cannot admit an affected credit. */
class CfbPlayerCreditAuthority
{
    public function __construct(private readonly CfbOfficialPlayerCreditRepair $repair) {}

    /** Pure policy selector, not evidence or admission. @return array<int,array<int,list<string>>> */
    public function affectedScopes(): array
    {
        $scopes = [];
        foreach (config('cfb_player_credit_corrections.cases', []) as $spec) {
            $scopes[$spec['game_id']] = $spec['fields'];
        }

        return $scopes;
    }

    public function rowHasAffectedFields(PlayerStat $row): bool
    {
        return isset($this->affectedScopes()[$row->game_id][$row->player_id]);
    }

    public function field(PlayerStat $row, string $field, ?CarbonInterface $asOf = null): array
    {
        return $this->forRows([$row], $asOf)[$row->id]['fields'][$field]
            ?? ['state' => 'unavailable', 'value' => null, 'readable' => false, 'admitted' => false, 'provenance' => []];
    }

    /** @return array<int,array{configured:bool,affected:bool,verified:bool,receipt_id:?int,fingerprint:?string,fields:array,identity_only:bool}> */
    public function forRows(iterable $rows, ?CarbonInterface $asOf = null): array
    {
        $scopes = $this->affectedScopes();
        $out = $proofs = [];
        $owner = null;
        $statFields = array_diff((new PlayerStat)->getFillable(), ['player_id', 'game_id', 'team_id']);
        $count = 0;
        foreach ($rows as $row) {
            if (! $row instanceof PlayerStat || ! $row->exists || ++$count > 500 || isset($out[$row->id])) {
                throw new InvalidArgumentException('Bounded unique persisted player-stat rows required.');
            }
            $connection = $row->getConnection();
            $owner ??= $connection->getPdo();
            if ($connection->getPdo() !== $owner || $connection->getReadPdo() !== $owner) {
                throw new InvalidArgumentException('Authority rows must share one physical PDO.');
            }
            $affected = $scopes[$row->game_id][$row->player_id] ?? [];
            $configured = isset($scopes[$row->game_id]);
            if ($affected !== [] && ! array_key_exists($row->game_id, $proofs)) {
                $game = Game::on($row->getConnectionName())->find($row->game_id);
                $proofs[$row->game_id] = $game === null ? null : $this->repair->currentProof($game, $asOf);
            }
            $proof = $proofs[$row->game_id] ?? null;
            $fields = [];
            $identityOnly = true;
            foreach ($statFields as $field) {
                $raw = $row->{$field};
                $numeric = is_numeric($raw) && is_finite((float) $raw);
                $identityOnly = $identityOnly && ! $numeric;
                $fields[$field] = ['state' => $numeric ? 'observed' : 'unavailable', 'value' => $numeric ? $raw + 0 : null,
                    'readable' => $numeric, 'admitted' => false, 'provenance' => $numeric ? ['kind' => 'legacy_projection'] : []];
                if (! in_array($field, $affected, true)) {
                    continue;
                }
                $decision = collect($proof['fields'] ?? [])->first(fn ($f) => $f['player_id'] === (int) $row->player_id && $f['field'] === $field);
                $effective = $decision['proposed_effective'] ?? null;
                // A caller-supplied stale model cannot borrow a fresh cohort proof.
                if ($effective === null || $effective['value'] !== ($numeric ? $raw + 0 : null)) {
                    $fields[$field] = ['state' => 'unavailable', 'value' => null, 'readable' => false, 'admitted' => false,
                        'provenance' => ['reason' => 'effective_field_authority_unverified']];

                    continue;
                }
                $fields[$field] = ['state' => $effective['state'], 'value' => $effective['value'],
                    'readable' => in_array($effective['state'], ['observed', 'corrected'], true), 'admitted' => true,
                    'provenance' => ['kind' => 'effective_field_decision', 'receipt_id' => $proof['receipt_id'],
                        'fingerprint' => $proof['fingerprint'], 'source_continuity' => $proof['source_continuity'] ?? null, 'raw' => $decision['raw'], 'decision' => $effective['evidence']]];
            }
            $out[$row->id] = ['configured' => $configured, 'affected' => $affected !== [], 'verified' => $proof !== null,
                'receipt_id' => $proof['receipt_id'] ?? null, 'fingerprint' => $proof['fingerprint'] ?? null,
                'fields' => $fields, 'identity_only' => $identityOnly];
        }

        return $out;
    }
}
