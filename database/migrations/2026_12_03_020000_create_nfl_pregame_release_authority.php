<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nfl_pregame_release_authority', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->boolean('managed')->default(false);
            $table->unsignedInteger('generation')->default(0);
            $table->foreignId('calculation_release_id')->nullable()->constrained('calculation_releases')->restrictOnDelete();
            $table->dateTime('changed_at_utc', 6)->nullable();
            $table->string('actor')->nullable();
            $table->string('reason', 1024)->nullable();
        });
        // Existing selection/publication semantics remain in force until an explicit gated transition.
        DB::table('nfl_pregame_release_authority')->insert(['id' => 1, 'managed' => false, 'generation' => 0]);
    }

    public function down(): void
    {
        Schema::dropIfExists('nfl_pregame_release_authority');
    }
};
