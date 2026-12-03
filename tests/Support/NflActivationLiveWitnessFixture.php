<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Synthetic local SQL witnesses only. Never production observations, model evaluation or activation approval. */
trait NflActivationLiveWitnessFixture
{
    protected function seedNflActivationLiveWitnesses(array $markets = ['spread']): void
    {
        for ($index = 0; $index < 25; $index++) {
            $game = 10000 + $index;
            $snapshot = DB::table('prediction_feature_snapshots')->insertGetId(['sport' => 'nfl', 'prediction_table' => 'synthetic_control',
                'prediction_id' => $game, 'game_id' => $game, 'snapshot_run_id' => (string) Str::uuid(), 'model_run_id' => $this->training->id,
                'model_version' => 'synthetic-control', 'feature_version' => 'nfl-pregame-ml-v3', 'blend_version' => 'synthetic-control',
                'features' => '{}', 'outputs' => '{}', 'feature_hash' => hash('sha256', 'synthetic-source-'.$index),
                'generated_at' => now()->subDays(2), 'features_available_at' => now()->subDays(2), 'game_start_at' => now()->subDay(),
                'pregame_safe' => true, 'availability_status' => 'observed_pregame']);
            foreach ($markets as $market) {
                $shadow = DB::table('shadow_model_outputs')->insertGetId(['inference_run_id' => $this->training->id,
                    'model_artifact_id' => $this->artifact->id, 'prediction_feature_snapshot_id' => $snapshot,
                    'sport' => 'nfl', 'game_table' => 'nfl_games', 'game_id' => $game, 'prediction_table' => 'synthetic_control',
                    'prediction_id' => $game, 'market_type' => $market, 'baseline_output' => 0.5, 'challenger_output' => 0.6,
                    'output_delta' => 0.1, 'status' => 'shadow', 'generated_at' => now()->subDays(2)]);
                if ($index < 10) {
                    $decision = DB::table('bet_decisions')->insertGetId(['decision_run_id' => (string) Str::uuid(),
                        'model_artifact_id' => $this->artifact->id, 'shadow_model_output_id' => $shadow, 'prediction_feature_snapshot_id' => $snapshot,
                        'sport' => 'nfl', 'game_table' => 'nfl_games', 'game_id' => $game, 'market_type' => $market,
                        'market_key' => $market === 'spread' ? 'spreads' : 'h2h', 'side' => 'home', 'status' => 'synthetic-tracking-only',
                        'pregame_safe' => true, 'decided_at' => now()->subDays(2), 'decision_hash' => hash('sha256', $market.'-'.$index)]);
                    DB::table('bet_settlements')->insert(['bet_decision_id' => $decision, 'result_status' => 'win', 'result_value' => 1,
                        'profit_units' => 0, 'graded_at' => now(), 'settled_at' => now()]);
                }
            }
        }
    }
}
