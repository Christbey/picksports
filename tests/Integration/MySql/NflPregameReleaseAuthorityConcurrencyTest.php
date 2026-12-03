<?php

use App\Services\NFL\Predictions\NflCalculationReleaseRegistrar;
use App\Services\NFL\Predictions\NflPregameReleaseAuthority;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

it('excludes an independently connected contender until the managed authority transition commits', function () {
    $owner = DB::connection();
    expect($owner->getDriverName())->toBe('mysql');
    $release = app(NflCalculationReleaseRegistrar::class)->register('1.3.2');
    $alias = 'nfl_authority_test_contender';
    config(['database.connections.'.$alias => $owner->getConfig()]);
    $other = DB::connection($alias);
    $other->statement('SET SESSION innodb_lock_wait_timeout = 1');
    $authority = app(NflPregameReleaseAuthority::class);
    try {
        expect($other->getPdo())->not->toBe($owner->getPdo());
        $owner->beginTransaction();
        $authority->lock($owner);
        $owner->table(NflPregameReleaseAuthority::TABLE)->where('id', 1)->update(['managed' => true, 'generation' => 1,
            'calculation_release_id' => $release->id, 'changed_at_utc' => now('UTC')->format('Y-m-d H:i:s.u'),
            'actor' => 'synthetic-native-control', 'reason' => 'Synthetic atomic transition exclusion test']);
        $other->beginTransaction();
        try {
            $authority->lock($other);
            test()->fail('An independently connected contender acquired an authority row held by its peer.');
        } catch (QueryException $error) {
            expect((int) ($error->errorInfo[1] ?? 0))->toBe(1205);
        } finally {
            $other->rollBack();
        }
        $owner->commit();
        $other->beginTransaction();
        $visible = $authority->lock($other);
        expect((int) $visible['managed'])->toBe(1)->and((int) $visible['generation'])->toBe(1)
            ->and((int) $visible['calculation_release_id'])->toBe($release->id);
        $other->commit();
    } finally {
        foreach ([$other, $owner] as $connection) {
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }
        }
        DB::purge($alias);
        config(['database.connections.'.$alias => null]);
    }
});
