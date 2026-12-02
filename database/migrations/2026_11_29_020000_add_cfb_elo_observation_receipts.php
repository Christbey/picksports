<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['cfb_elo_ratings', 'cfb_elo_season_initializations'] as $table) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->dateTime('recorded_at_utc', 6)->nullable();
                $blueprint->char('receipt_hash', 64)->nullable();
            });
        }
        Schema::table('cfb_elo_ratings', function (Blueprint $table): void {
            $table->index(['team_id', 'season', 'active_slot', 'recorded_at_utc'], 'cfb_elo_recorded_utc_lookup');
        });
        // Deliberately no UPDATE: legacy wall-clock timestamps are not UTC observation evidence.
    }

    public function down(): void
    {
        // A count-then-DROP races new receipt writes across MySQL's implicit DDL commit.
        // Older binaries can ignore these nullable additions without erasing any evidence.
        throw new RuntimeException('CFB observation receipts are forward-only; retain the nullable columns during binary rollback and use a reviewed forward repair.');
    }
};
