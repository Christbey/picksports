<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nfl_shadow_execution_slots', function (Blueprint $table): void {
            $table->string('slot_key', 64)->primary();
            $table->uuid('owner_token')->nullable();
            $table->json('owner_context')->nullable();
            $table->dateTime('claimed_at_utc', 6)->nullable();
            $table->dateTime('released_at_utc', 6)->nullable();
        });
        DB::table('nfl_shadow_execution_slots')->insert(['slot_key' => 'canonical-shadow']);
    }

    public function down(): void
    {
        throw new LogicException('Retain private inference ownership across binary rollback; retire it only after verified zero usage.');
    }
};
