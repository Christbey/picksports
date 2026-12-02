<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cfb_final_start_recovery_records')) {
            throw new RuntimeException('Existing CFB recovery records require reviewed forward repair.');
        }
        Schema::create('cfb_final_start_recovery_records', function (Blueprint $table): void {
            $table->id();
            $hash = $table->char('preview_hash', 64);
            $recordHash = $table->char('record_hash', 64);
            if (Schema::getConnection()->getDriverName() === 'mysql') {
                $hash->charset('ascii')->collation('ascii_bin');
                $recordHash->charset('ascii')->collation('ascii_bin');
            }
            $table->enum('record_kind', ['authorization', 'revocation', 'applied']);
            $table->unsignedBigInteger('authorization_id')->nullable();
            $table->foreign('authorization_id', 'cfb_fsr_authorization_fk')->references('id')->on('cfb_final_start_recovery_records')->restrictOnDelete();
            $table->json('payload');
            $table->dateTime('created_at_utc', 6);
            $table->unique(['preview_hash', 'record_kind'], 'cfb_fsr_preview_kind_uq');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('CFB recovery authorization and audit evidence must be retained; use reviewed forward repair.');
    }
};
