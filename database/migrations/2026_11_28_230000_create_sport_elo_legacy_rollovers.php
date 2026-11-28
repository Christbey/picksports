<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sport_elo_legacy_rollovers', function (Blueprint $table): void {
            $table->id();
            $table->string('sport', 8);
            // A polymorphic sport/team identity cannot have a fictitious cross-league FK.
            // No FK to the managed gate: legacy receipts confer no managed authority or late gate lock.
            $table->unsignedBigInteger('team_id');
            $table->unsignedSmallInteger('season');
            $table->string('legacy_version', 32);
            $table->char('configuration_hash', 64);
            $table->string('baseline_kind', 32);
            $table->decimal('rating_before', 12, 4)->nullable();
            $table->decimal('baseline_rating', 12, 4);
            $table->decimal('rating_after', 12, 4);
            $table->decimal('regression_factor', 8, 7);
            $table->string('source_history_table', 64);
            $table->unsignedBigInteger('source_history_id')->nullable();
            $table->char('source_history_hash', 64)->nullable();
            $table->dateTime('recorded_at', 6);
            $table->string('recorded_timezone', 16);
            $table->char('receipt_hash', 64);
            $table->unique(['sport', 'team_id', 'season'], 'sport_elo_legacy_rollover_identity');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Legacy Elo rollover receipts are retained; use reviewed forward recovery.');
    }
};
