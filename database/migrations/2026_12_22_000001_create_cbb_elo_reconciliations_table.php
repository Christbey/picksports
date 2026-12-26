<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cbb_elo_reconciliations', function (Blueprint $table): void {
            $table->string('batch')->primary();
            $table->char('fingerprint', 64);
            $table->json('evidence');
            $table->timestamp('applied_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cbb_elo_reconciliations');
    }
};
