<?php

namespace App\Services\NFL\Predictions;

use App\Models\ModelArtifact;
use App\Services\Predictions\CanonicalPayloadHasher;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;

/** Bound, distinct-game witnesses; flat locking joins recheck every admitted parent at physical commit. */
final class NflTabularLiveWitnesses
{
    public function __construct(private readonly CanonicalPayloadHasher $hashes) {}

    public function prepare(string $artifactId, array $markets, array $criteria): array
    {
        $proofs = [];
        foreach ($markets as $market) {
            foreach (['observations' => 'minimum_live_shadow_observations', 'settlements' => 'minimum_settled_shadow_decisions'] as $kind => $key) {
                $minimum = $criteria[$key] ?? null;
                if (! is_int($minimum) || $minimum < ($kind === 'observations' ? 25 : 10) || $minimum > 512) {
                    throw new RuntimeException('NFL activation live witness threshold exceeds its supported admission contract.');
                }
                $query = $this->query($artifactId, $market, $kind);
                $candidates = (clone $query)->limit(8192)->get()->map(fn ($row) => (array) $row)->all();
                $selected = [];
                foreach ($candidates as $row) {
                    $selected[(int) $row['game_id']] ??= $row;
                    if (count($selected) === $minimum) {
                        break;
                    }
                }
                if (count($selected) !== $minimum) {
                    throw new RuntimeException('NFL activation lacks enough actual source-matched live witnesses; an evaluator flag is insufficient.');
                }
                $rows = array_values($selected);
                $ids = array_column($rows, 'evidence_id');
                $locked = (clone $query)->whereIn($kind === 'observations' ? 'shadow.id' : 'decision.id', $ids)->limit($minimum + 1)->lockForUpdate();
                $proofs[$market][$kind] = ['minimum' => $minimum, 'ids' => $ids, 'sha256' => $this->hashes->hash($rows),
                    'sql' => $locked->toSql(), 'bindings' => DB::connection()->prepareBindings($locked->getBindings())];
            }
        }

        return $proofs;
    }

    public function assertCurrent(PDO $pdo, array $proofs): void
    {
        foreach ($proofs as $market) {
            foreach ($market as $proof) {
                $statement = $pdo->prepare($proof['sql']);
                $statement->execute($proof['bindings']);
                $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
                if (count($rows) !== $proof['minimum'] || count(array_unique(array_column($rows, 'game_id'))) !== $proof['minimum']
                    || $this->hashes->hash($rows) !== $proof['sha256']) {
                    throw new RuntimeException('NFL activation live witness identity, availability or settlement changed.');
                }
            }
        }
    }

    public function receipt(array $proofs): array
    {
        return array_map(fn ($market) => array_map(fn ($proof) => array_intersect_key($proof, array_flip(['minimum', 'ids', 'sha256'])), $market), $proofs);
    }

    private function query(string $artifactId, string $market, string $kind): Builder
    {
        $normalized = ModelArtifact::normalizeMarketType($market);
        if (! in_array($normalized, ['win_probability', 'spread'], true)) {
            throw new RuntimeException('NFL activation does not admit an unsupported live witness market.');
        }
        if ($kind === 'observations') {
            $query = DB::table('shadow_model_outputs as shadow')->useWritePdo()
                ->join('prediction_feature_snapshots as snapshot', 'snapshot.id', '=', 'shadow.prediction_feature_snapshot_id')
                ->where('shadow.model_artifact_id', $artifactId)->where('shadow.market_type', $normalized)
                ->whereColumn('shadow.game_id', 'snapshot.game_id')
                ->select(['shadow.id as evidence_id', 'shadow.game_id', 'snapshot.id as snapshot_id', 'snapshot.feature_hash',
                    'snapshot.game_start_at', 'snapshot.features_available_at', 'shadow.baseline_output', 'shadow.challenger_output', 'shadow.generated_at'])
                ->orderBy('shadow.game_id')->orderBy('shadow.id');
        } else {
            $aliases = $normalized === 'win_probability' ? ['win_probability', 'moneyline', 'winner', 'h2h'] : ['spread', 'home_margin', 'margin'];
            $query = DB::table('bet_decisions as decision')->useWritePdo()
                ->join('prediction_feature_snapshots as snapshot', 'snapshot.id', '=', 'decision.prediction_feature_snapshot_id')
                ->join('shadow_model_outputs as shadow', 'shadow.id', '=', 'decision.shadow_model_output_id')
                ->join('bet_settlements as settlement', 'settlement.bet_decision_id', '=', 'decision.id')
                ->where('decision.model_artifact_id', $artifactId)->where('decision.pregame_safe', true)->whereIn('decision.market_type', $aliases)
                ->where('shadow.model_artifact_id', $artifactId)->where('shadow.market_type', $normalized)
                ->whereColumn('decision.game_id', 'snapshot.game_id')->whereColumn('shadow.game_id', 'decision.game_id')
                ->whereColumn('shadow.prediction_feature_snapshot_id', 'snapshot.id')
                ->select(['decision.id as evidence_id', 'decision.game_id', 'snapshot.id as snapshot_id', 'snapshot.feature_hash',
                    'snapshot.game_start_at', 'snapshot.features_available_at', 'shadow.id as shadow_id', 'decision.decision_hash',
                    'settlement.id as settlement_id', 'settlement.result_status', 'settlement.result_value', 'settlement.profit_units',
                    'settlement.graded_at', 'settlement.settled_at'])
                ->orderBy('decision.game_id')->orderBy('decision.id');
        }

        return $query->where('snapshot.pregame_safe', true)->where('snapshot.availability_status', 'observed_pregame')
            ->whereColumn('snapshot.features_available_at', '<=', 'snapshot.game_start_at');
    }
}
