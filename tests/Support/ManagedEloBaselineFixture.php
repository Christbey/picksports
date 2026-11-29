<?php

namespace Tests\Support;

use App\Models\SportEloWriterGate;
use App\Services\Sports\Elo\EloBaselineAdmission;
use App\Services\Sports\Elo\EloSportRegistry;
use App\Services\Sports\Elo\EloWriteTargetIdentity;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Assert;

/** Synthetic initial-1500 receipt fixture using the shipped coordinated adapter. */
final class ManagedEloBaselineFixture
{
    public static function admit(string $sport, int $season, array $teams, array $pitchers = []): void
    {
        EloClockFixture::prepare();
        $registry = app(EloSportRegistry::class);
        $selections = ['team' => $teams, 'pitcher' => $pitchers];
        foreach ($selections as $type => $ids) {
            if ($ids === []) {
                continue;
            }
            Assert::assertSame(count($ids), count(array_unique($ids)));
            $model = $registry->resolve($sport, $type)['entity_model'];
            $entities = $model::query()->whereIn('id', $ids)->orderBy('id')->get();
            Assert::assertSame(count($ids), $entities->count());
            foreach ($entities as $entity) {
                Assert::assertSame(1500.0, (float) $entity->getRawOriginal('elo_rating'));
            }
        }
        config(['elo_integrity.enabled' => true]);
        $definition = $registry->resolve($sport, 'team');
        Assert::assertSame(1, SportEloWriterGate::whereKey($sport)->update(['mode' => 'admitting', 'protocol_version' => 1,
            'calculation_version' => $definition['version'], 'configuration_hash' => $definition['configuration_hash'],
            'drain_reference' => 'synthetic-calculator-chain-only', 'drain_verified_at' => now()->subMinute()]));
        $admission = app(EloBaselineAdmission::class);
        foreach ($selections as $type => $ids) {
            if ($ids === []) {
                continue;
            }
            $report = $admission->inspect($sport, $season, $type, $ids);
            $admission->apply($sport, $season, $type, $ids, $report['fingerprint'], 'synthetic-initial-1500-chain-review');
        }
        config(['elo_integrity.write_target_fingerprints.'.$sport => app(EloWriteTargetIdentity::class)
            ->describe(DB::connection())['fingerprint']]);
        Assert::assertSame(1, SportEloWriterGate::whereKey($sport)->update(['mode' => 'active']));
    }
}
