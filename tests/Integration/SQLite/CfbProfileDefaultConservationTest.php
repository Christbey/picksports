<?php

use App\Actions\CFB\CalculateElo;
use App\Services\CFB\Elo\CfbEloExecutionProfile;
use App\Services\CFB\Elo\CfbEloProfileRouter;
use App\Services\CFB\Elo\CfbEloReceipt;
use App\Services\CFB\Predictions\CfbCalculationReleaseDefinition;
use App\Services\Predictions\CanonicalPayloadHasher;
use Carbon\CarbonImmutable;
use Tests\TestCase;

uses(TestCase::class);

it('preserves the actual source147 definition configuration and legacy ledger hash inputs exactly by default', function (): void {
    $allConfig = config()->all();
    $definition = new CfbCalculationReleaseDefinition;
    $release = $definition->configuration();
    $elo = config('cfb.elo');
    $hash = new CanonicalPayloadHasher;
    $profile = (new CfbEloProfileRouter($hash))->defaultProfile();
    expect($profile->releaseConfiguration($release))->toBe($release)
        ->and($hash->hash($profile->releaseConfiguration($release)))->toBe($hash->hash($release))
        ->and($profile->ledgerConfiguration($elo))->toBe($elo)
        ->and(json_encode($profile->ledgerConfiguration($elo), JSON_THROW_ON_ERROR))->toBe(json_encode($elo, JSON_THROW_ON_ERROR))
        ->and(hash('sha256', json_encode($profile->ledgerConfiguration($elo), JSON_THROW_ON_ERROR)))
        ->toBe(hash('sha256', json_encode($elo, JSON_THROW_ON_ERROR)))
        ->and($profile->integrityConfiguration())->toBe($release['inputs']['elo_integrity'])
        ->and(CalculateElo::MODEL_VERSION)->toBe('cfb-elo-2.0.2')
        ->and(CalculateElo::FINGERPRINT_POLICY)->toBe('cfb-elo-verified-source-v2')
        ->and(CfbCalculationReleaseDefinition::SEMANTIC_VERSION)->toBe('1.11.1')
        ->and(CfbEloReceipt::POLICY)->toBe('cfb-elo-recorded-utc-v1')
        ->and(config()->all())->toBe($allConfig);
});

it('constructs a separate prospective configuration only by explicit value selection without altering current defaults', function (): void {
    $allConfig = config()->all();
    $definition = new CfbCalculationReleaseDefinition;
    $old = $definition->configuration();
    $elo = config('cfb.elo');
    $profile = CfbEloExecutionProfile::prospectiveFinalRecovery();
    $next = $profile->releaseConfiguration($old);
    $hash = new CanonicalPayloadHasher;
    expect($hash->hash($next))->not->toBe($hash->hash($old))
        ->and($next['inputs']['elo_integrity']['start_evidence_policy'])->toBe('cfb-elo-start-evidence-v3')
        ->and($next['inputs']['elo_integrity']['model_version'])->toBe('cfb-elo-2.0.3')
        ->and($profile->ledgerConfiguration($elo)['source_elo_configuration'])->toBe($elo)
        ->and($profile->ledgerConfiguration($elo)['execution_profile'])->toBe($profile->integrityConfiguration())
        ->and($definition->configuration())->toBe($old)->and(config()->all())->toBe($allConfig)
        ->and((new CfbEloProfileRouter($hash))->defaultProfile()->name)->toBe('source147-v1-clock');
});

it('leaves actual default initialization and history receipt bytes unchanged when prospective values are constructed but not selected', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-02T14:00:00Z'));
    try {
        $receipt = new CfbEloReceipt;
        $initialization = ['team_id' => 1, 'season' => 2026, 'model_version' => 'cfb-elo-2.0.2',
            'prior_rating' => 1520, 'initial_rating' => 1514, 'regression_factor' => 0.3, 'source_rating_id' => 9];
        $history = ['team_id' => 1, 'game_id' => 10, 'season' => 2026, 'week' => 1, 'season_type' => 'regular',
            'date' => '2026-09-01', 'elo_before' => 1514, 'elo_rating' => 1520, 'elo_change' => 6,
            'model_version' => 'cfb-elo-2.0.2', 'result_fingerprint' => str_repeat('a', 64), 'season_initialization_id' => 1];
        $oldInitialization = $receipt->initialization($initialization);
        $oldHistory = $receipt->history($history);
        $prospective = CfbEloExecutionProfile::prospectiveFinalRecovery();
        $prospective->ledgerConfiguration(config('cfb.elo'));
        $prospective->releaseConfiguration((new CfbCalculationReleaseDefinition)->configuration());
        expect($receipt->initialization($initialization))->toBe($oldInitialization)
            ->and($receipt->history($history))->toBe($oldHistory)
            ->and($oldInitialization['recorded_at_utc'])->toBe('2026-09-02 14:00:00.000000')
            ->and($oldHistory['model_version'])->toBe('cfb-elo-2.0.2');
        $receipt->requireInitialization($oldInitialization);
        $receipt->requireHistory($oldHistory);
    } finally {
        $this->travelBack();
    }
});
