<?php

use App\Exceptions\EloAdmissionRefused;
use App\Services\CFB\Elo\CfbEloExecutionProfile;
use App\Services\CFB\Elo\CfbEloProfileRouter;
use App\Services\Predictions\CanonicalPayloadHasher;

function profileFrozenReleaseFixture(array $configuration, string $version = '1.11.1'): array
{
    return ['sport' => 'cfb', 'phase' => 'pregame', 'calculator_name' => 'cfb-pregame-rules',
        'semantic_version' => $version, 'configuration' => $configuration,
        'configuration_hash' => (new CanonicalPayloadHasher)->hash($configuration),
        'status' => 'draft']; // Compatibility values are not a current approval gate.
}

it('keeps the default immutable literal source147 profile separate from the explicitly requested prospective capability', function (): void {
    $router = new CfbEloProfileRouter(new CanonicalPayloadHasher);
    $old = $router->defaultProfile();
    expect($old->name)->toBe('source147-v1-clock')->and($old->modelVersion)->toBe('cfb-elo-2.0.2')
        ->and($old->fingerprintPolicy)->toBe('cfb-elo-verified-source-v2')
        ->and($old->clockAdmission)->toBe('CfbGameStart::for-v1')->and($old->releaseVersion)->toBe('1.11.1');
    $new = CfbEloExecutionProfile::prospectiveFinalRecovery();
    expect($new->modelVersion)->toBe('cfb-elo-2.0.3')->and($new->clockAdmission)->toBe('cfb-elo-start-evidence-v3')
        ->and($router->defaultProfile()->integrityConfiguration())->toBe($old->integrityConfiguration());
    expect(function () use ($old): void {
        $old->modelVersion = 'changed';
    })->toThrow(Error::class);
});

it('routes explicit frozen versions only when their exact configuration and policy match without modifying the release', function (): void {
    $hash = new CanonicalPayloadHasher;
    $router = new CfbEloProfileRouter($hash);
    $old = CfbEloExecutionProfile::source147();
    $config = ['inputs' => ['point_in_time_elo' => true, 'elo_integrity' => $old->integrityConfiguration()]];
    $release = profileFrozenReleaseFixture($config);
    $before = $release;
    expect($router->forFrozenRelease($release, $release['configuration_hash'])->name)->toBe($old->name)
        ->and($release)->toBe($before)->and($release['status'])->toBe('draft');
    $prospective = CfbEloExecutionProfile::prospectiveFinalRecovery();
    $newConfig = $prospective->releaseConfiguration($config);
    $new = profileFrozenReleaseFixture($newConfig, '1.11.2');
    expect($router->forFrozenRelease($new, $new['configuration_hash'])->name)->toBe($prospective->name)
        ->and($new['status'])->toBe('draft')->and($release)->toBe($before);
    foreach ([['semantic_version', '1.11.0'], ['sport', 'nfl'], ['phase', 'live']] as [$field, $value]) {
        $wrong = $release;
        $wrong[$field] = $value;
        expect(fn () => $router->forFrozenRelease($wrong, $wrong['configuration_hash']))->toThrow(EloAdmissionRefused::class);
    }
    $wrong = profileFrozenReleaseFixture($newConfig, '1.11.1');
    expect(fn () => $router->forFrozenRelease($wrong, $wrong['configuration_hash']))->toThrow(EloAdmissionRefused::class);
    $wrong = profileFrozenReleaseFixture($config, '1.11.2');
    expect(fn () => $router->forFrozenRelease($wrong, $wrong['configuration_hash']))->toThrow(EloAdmissionRefused::class);
    expect(fn () => $router->forFrozenRelease($release, str_repeat('0', 64)))->toThrow(EloAdmissionRefused::class);
});

it('preserves the old point-in-time-off compatibility condition while forbidding it for the prospective profile', function (): void {
    $router = new CfbEloProfileRouter(new CanonicalPayloadHasher);
    $config = ['inputs' => ['point_in_time_elo' => false]];
    $old = profileFrozenReleaseFixture($config);
    expect($router->forFrozenRelease($old, $old['configuration_hash'])->name)->toBe('source147-v1-clock');
    $new = profileFrozenReleaseFixture($config, '1.11.2');
    expect(fn () => $router->forFrozenRelease($new, $new['configuration_hash']))->toThrow(EloAdmissionRefused::class);
});

it('recognizes only the exact pre-integrity release without granting a newer execution profile', function (): void {
    $router = new CfbEloProfileRouter(new CanonicalPayloadHasher);
    $release = profileFrozenReleaseFixture(['inputs' => ['point_in_time_elo' => true]], '1.11.0');
    $before = $release;
    expect($router->isPreIntegrityRelease($release, $release['configuration_hash']))->toBeTrue()
        ->and($release)->toBe($before);
    expect(fn () => $router->forFrozenRelease($release, $release['configuration_hash']))
        ->toThrow(EloAdmissionRefused::class, 'cfb_execution_profile_release_version_unsupported');
    foreach (['1.10.1', '1.11.1', '1.11.3'] as $version) {
        $other = [...$release, 'semantic_version' => $version];
        expect($router->isPreIntegrityRelease($other, $other['configuration_hash']))->toBeFalse();
    }
    foreach ([null, CfbEloExecutionProfile::source147()->integrityConfiguration()] as $policy) {
        $marked = profileFrozenReleaseFixture(['inputs' => ['point_in_time_elo' => true, 'elo_integrity' => $policy]], '1.11.0');
        expect($router->isPreIntegrityRelease($marked, $marked['configuration_hash']))->toBeFalse();
    }
    $marked = [...$release, 'metadata' => ['cfb_elo_execution' => null]];
    expect($router->isPreIntegrityRelease($marked, $marked['configuration_hash']))->toBeFalse();
    expect(fn () => $router->isPreIntegrityRelease($release, str_repeat('0', 64)))
        ->toThrow(EloAdmissionRefused::class, 'cfb_execution_profile_frozen_release_mismatch');
});
