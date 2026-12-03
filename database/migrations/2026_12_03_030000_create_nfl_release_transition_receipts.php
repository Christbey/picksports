<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nfl_release_transition_receipts', function (Blueprint $table): void {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->string('operation', 16);
            $table->unsignedInteger('generation')->unique();
            $table->foreignId('from_release_id')->constrained('calculation_releases')->restrictOnDelete();
            $table->foreignId('to_release_id')->constrained('calculation_releases')->restrictOnDelete();
            $table->foreignId('recovery_release_id')->constrained('calculation_releases')->restrictOnDelete();
            $table->char('plan_sha256', 64)->unique();
            $table->string('source_revision', 64);
            $table->string('approval_reference', 1024);
            $table->string('actor');
            $table->string('reason', 1024);
            $table->dateTime('occurred_at_utc', 6);
            $table->json('evidence');
            $table->char('receipt_sha256', 64);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nfl_release_transition_receipts');
    }
};
