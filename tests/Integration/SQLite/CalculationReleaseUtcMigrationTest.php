<?php

use App\Models\CalculationRelease;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

it('expands populated release history without inventing UTC evidence and retains the expansion on down', function (): void {
    Schema::table('calculation_releases', function ($table): void {
        $table->dropIndex('calculation_releases_utc_selection_idx');
        $table->dropColumn(['effective_at_utc', 'approved_at_utc', 'retired_at_utc', 'invalidated_at_utc']);
    });
    $release = CalculationRelease::factory()->approved()->create([
        'sport' => 'nfl', 'effective_at' => '2026-11-01 01:30:00',
        'approved_at' => '2026-11-01 00:30:00',
    ]);
    $before = (array) DB::table('calculation_releases')->where('id', $release->id)->first();
    $migration = require database_path('migrations/2026_11_29_030000_add_calculation_release_utc_instants.php');
    $migration->up();
    $after = (array) DB::table('calculation_releases')->where('id', $release->id)->first();
    expect(array_intersect_key($after, $before))->toBe($before);
    foreach (['effective_at_utc', 'approved_at_utc', 'retired_at_utc', 'invalidated_at_utc'] as $column) {
        expect(Schema::hasColumn('calculation_releases', $column))->toBeTrue()
            ->and($after[$column])->toBeNull();
    }
    expect(Schema::hasIndex('calculation_releases', 'calculation_releases_utc_selection_idx'))->toBeTrue()
        ->and(fn () => $migration->down())->toThrow(LogicException::class, 'retained evidence')
        ->and((array) DB::table('calculation_releases')->where('id', $release->id)->first())->toBe($after);
});

it('refuses a partial clock expansion before altering its existing columns', function (): void {
    Schema::table('calculation_releases', function ($table): void {
        $table->dropIndex('calculation_releases_utc_selection_idx');
        $table->dropColumn(['approved_at_utc', 'retired_at_utc', 'invalidated_at_utc']);
    });
    $columns = Schema::getColumnListing('calculation_releases');
    $migration = require database_path('migrations/2026_11_29_030000_add_calculation_release_utc_instants.php');
    try {
        expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Partial UTC release expansion')
            ->and(Schema::getColumnListing('calculation_releases'))->toBe($columns)
            ->and(Schema::hasIndex('calculation_releases', 'calculation_releases_utc_selection_idx'))->toBeFalse();
    } finally {
        // Native standalone partitions share their migrated schema after each fixture.
        Schema::table('calculation_releases', fn ($table) => $table->dropColumn('effective_at_utc'));
        $migration->up();
    }
});

it('refuses a conflicting UTC index before adding any clock columns', function (): void {
    Schema::table('calculation_releases', function ($table): void {
        $table->dropIndex('calculation_releases_utc_selection_idx');
        $table->dropColumn(['effective_at_utc', 'approved_at_utc', 'retired_at_utc', 'invalidated_at_utc']);
    });
    Schema::table('calculation_releases', fn ($table) => $table->index('effective_at', 'calculation_releases_utc_selection_idx'));
    $columns = Schema::getColumnListing('calculation_releases');
    $migration = require database_path('migrations/2026_11_29_030000_add_calculation_release_utc_instants.php');
    try {
        expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Existing UTC release index')
            ->and(Schema::getColumnListing('calculation_releases'))->toBe($columns);
    } finally {
        Schema::table('calculation_releases', fn ($table) => $table->dropIndex('calculation_releases_utc_selection_idx'));
        $migration->up();
    }
});
