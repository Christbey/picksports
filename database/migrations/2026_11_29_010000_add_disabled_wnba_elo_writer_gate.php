<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // A capability is not activation: no target, baseline, drain or approval is inferred.
        DB::table('sport_elo_writer_gates')->insert([
            'sport' => 'wnba', 'mode' => 'disabled', 'protocol_version' => 1,
            'generation' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            $gate = DB::table('sport_elo_writer_gates')->where('sport', 'wnba')->lockForUpdate()->first();
            if ($gate === null) {
                return;
            }
            if ($gate->mode !== 'disabled' || $gate->calculation_version !== null
                || $gate->configuration_hash !== null || (int) $gate->generation !== 0
                || $gate->drain_reference !== null || $gate->drain_verified_at !== null
                || DB::table('sport_elo_season_initializations')->where('sport', 'wnba')->exists()
                || DB::table('sport_elo_applications')->where('sport', 'wnba')->exists()
                || DB::table('sport_elo_entity_heads')->where('sport', 'wnba')->exists()) {
                throw new RuntimeException('Admitted WNBA Elo authority requires reviewed recovery, not migration rollback.');
            }
            if (DB::table('sport_elo_writer_gates')->where('sport', 'wnba')->delete() !== 1) {
                throw new RuntimeException('WNBA gate rollback was not acknowledged.');
            }
        });
    }
};
