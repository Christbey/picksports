<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cbb_score_corrections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('game_id')->constrained('cbb_games')->restrictOnDelete();
            $table->string('espn_event_id');
            $table->unsignedSmallInteger('season');
            $table->integer('old_home_score')->nullable();
            $table->integer('old_away_score')->nullable();
            $table->integer('home_score');
            $table->integer('away_score');
            $table->char('summary_sha256', 64);
            $table->timestamp('verified_at');
            $table->string('elo_status')->default('pending')->index();
            $table->json('elo_evidence')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cbb_score_corrections');
    }
};
