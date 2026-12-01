<?php

use App\Exceptions\EloAdmissionRefused;
use App\Services\CFB\Elo\CfbEloExecutionProfile;
use App\Services\CFB\Elo\CfbEloProfileRouter;
use App\Services\Predictions\CanonicalPayloadHasher;

it('keeps a strict recovery identity on the exact same immutable model and policy without changing historical defaults', function (): void {
    $old = CfbEloExecutionProfile::source147();
    $profile = CfbEloExecutionProfile::prospectiveFinalRecovery();
    $alias = '1.11.2+recovery.01k'.str_repeat('0', 23);
    expect($old->supportsReleaseVersion('1.11.1'))->toBeTrue()->and($old->supportsReleaseVersion($alias))->toBeFalse()
        ->and($profile->supportsReleaseVersion('1.11.2'))->toBeTrue()->and($profile->supportsReleaseVersion($alias))->toBeTrue()
        ->and($profile->releaseVersion)->toBe('1.11.2')->and($profile->modelVersion)->toBe('cfb-elo-2.0.3');
    $config = $profile->releaseConfiguration(['inputs' => []]);
    $hash = new CanonicalPayloadHasher;
    $projection = ['sport' => 'cfb', 'phase' => 'pregame', 'calculator_name' => 'cfb-pregame-rules',
        'semantic_version' => $alias, 'configuration' => $config, 'configuration_hash' => $hash->hash($config), 'status' => 'draft'];
    $before = $projection;
    $router = new CfbEloProfileRouter($hash);
    expect($router->forFrozenRelease($projection, $projection['configuration_hash'])->integrityConfiguration())->toBe($profile->integrityConfiguration())
        ->and($projection)->toBe($before)->and($router->defaultProfile()->modelVersion)->toBe('cfb-elo-2.0.2');
    $projection['configuration']['inputs']['point_in_time_elo'] = false;
    $projection['configuration_hash'] = $hash->hash($projection['configuration']);
    expect(fn () => $router->forFrozenRelease($projection, $projection['configuration_hash']))->toThrow(EloAdmissionRefused::class);
});

it('rejects unsupported or malformed prospective recovery versions instead of choosing a newer model', function (string $case): void {
    $id = '01k'.str_repeat('0', 23);
    $version = match ($case) {
        'future' => '1.11.3',
        'old' => '1.11.1+recovery.'.$id,
        'unknown' => '1.11.2+unknown.'.$id,
        'short' => '1.11.2+recovery.'.substr($id, 0, -1),
        'long' => '1.11.2+recovery.'.$id.'0',
        'uppercase' => '1.11.2+recovery.'.strtoupper($id),
        'overflow' => '1.11.2+recovery.8'.substr($id, 1),
        'suffix' => '1.11.2+recovery.'.$id.'.extra',
    };
    $profile = CfbEloExecutionProfile::prospectiveFinalRecovery();
    expect($profile->supportsReleaseVersion($version))->toBeFalse();
    $config = $profile->releaseConfiguration(['inputs' => []]);
    $hash = new CanonicalPayloadHasher;
    $projection = ['sport' => 'cfb', 'phase' => 'pregame', 'calculator_name' => 'cfb-pregame-rules',
        'semantic_version' => $version, 'configuration' => $config, 'configuration_hash' => $hash->hash($config)];
    expect(fn () => (new CfbEloProfileRouter($hash))->forFrozenRelease($projection, $projection['configuration_hash']))
        ->toThrow(EloAdmissionRefused::class);
})->with(['future', 'old', 'unknown', 'short', 'long', 'uppercase', 'overflow', 'suffix']);
