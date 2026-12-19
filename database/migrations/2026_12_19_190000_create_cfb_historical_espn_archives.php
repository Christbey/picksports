<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cfb_historical_weekly_fpi', function (Blueprint $table): void {
            $table->id();
            $table->unsignedSmallInteger('season');
            $table->unsignedTinyInteger('season_type');
            $table->unsignedTinyInteger('week');
            $table->unsignedBigInteger('espn_team_id');
            $table->decimal('fpi', 12, 8);
            $table->char('run_date_time_key', 14);
            $table->dateTime('last_updated_utc');
            $table->boolean('out_of_sequence');
            $table->boolean('contemporaneous');
            $table->char('file_sha256', 64);
            $table->string('source_url');
            $table->dateTime('retrieved_at_utc');
            $table->unique(['season', 'season_type', 'week', 'espn_team_id'], 'cfb_archive_fpi_slot');
        });

        // Preserve provider-specific open, close and current objects without promoting
        // the retrieval clock to a historical quote timestamp.
        Schema::create('cfb_historical_espn_odds', function (Blueprint $table): void {
            $table->id();
            $table->unsignedSmallInteger('season')->index();
            $table->unsignedBigInteger('game_id')->unique();
            $table->unsignedBigInteger('espn_event_id')->unique();
            $table->string('source_url');
            $table->char('payload_sha256', 64);
            $table->json('providers');
            $table->dateTime('retrieved_at_utc');
            $table->dateTime('quote_at_utc')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cfb_historical_espn_odds');
        Schema::dropIfExists('cfb_historical_weekly_fpi');
    }
};
