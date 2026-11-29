<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['effective_at_utc', 'approved_at_utc', 'retired_at_utc', 'invalidated_at_utc'] as $column) {
            if (Schema::hasColumn('calculation_releases', $column)) {
                throw new RuntimeException('Partial UTC release expansion requires reviewed forward repair.');
            }
        }
        if (Schema::hasIndex('calculation_releases', 'calculation_releases_utc_selection_idx')) {
            throw new RuntimeException('Existing UTC release index requires reviewed forward repair.');
        }
        Schema::table('calculation_releases', function (Blueprint $table): void {
            // Legacy application-wall TIMESTAMP values do not identify unique UTC instants.
            $table->dateTime('effective_at_utc', 6)->nullable();
            $table->dateTime('approved_at_utc', 6)->nullable();
            $table->dateTime('retired_at_utc', 6)->nullable();
            $table->dateTime('invalidated_at_utc', 6)->nullable();
            $table->index(['sport', 'phase', 'status', 'effective_at_utc'], 'calculation_releases_utc_selection_idx');
        });
    }

    public function down(): void
    {
        throw new LogicException('UTC release instants are retained evidence; use reviewed forward repair.');
    }
};
