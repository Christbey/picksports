<?php

use App\Application\Predictions\Data\CalculationReleaseData;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Models\SportEvent;
use App\Services\CFB\Elo\CfbEloExecutionProfile;
use App\Services\CFB\Predictions\CfbCalculationReleaseDefinition;
use App\Services\CFB\Predictions\CfbInputSnapshotBuilder;
use App\Services\Predictions\CanonicalPayloadHasher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;
use Tests\Support\ObservedCfbGameFixture;

uses(StandaloneEloTestCase::class);

function profileSnapshotConfiguration(): array
{
    $config = CfbEloExecutionProfile::prospectiveFinalRecovery()->releaseConfiguration(app(CfbCalculationReleaseDefinition::class)->configuration());
    // Synthetic source-capture contract only; learned-artifact compatibility has its own unfinished scope.
    foreach (['football_signals', 'candidate_suite', 'independent_result_rating'] as $key) {
        $config[$key]['enabled'] = false;
    }
    $config['scoring_challenger'] = [];

    return $config;
}

function profileSnapshotRelease(array $config, string $sport = 'cfb', string $calculator = 'cfb-pregame-rules', ?string $hash = null): CalculationReleaseData
{
    return new CalculationReleaseData('synthetic-profile', $sport, 'pregame', $calculator, 'rules', '1.11.2',
        'synthetic-source', $hash ?? app(CanonicalPayloadHasher::class)->hash($config), 'cfb-pregame-v1', $config);
}

it('routes a valid explicit frozen release through the same profile-owned capture and point-in-time reader', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-02T12:00:00Z'));
    try {
        $event = SportEvent::factory()->create(['sport' => 'cfb', 'season' => 2026, 'starts_at' => now()->addDay()]);
        $home = Team::factory()->create(['espn_id' => '100', 'elo_rating' => 2100]);
        $away = Team::factory()->create(['espn_id' => '200', 'elo_rating' => 1900]);
        $game = Game::factory()->create(['sport_event_id' => $event->id, 'season' => 2026, 'season_type' => '2',
            'home_team_id' => $home->id, 'away_team_id' => $away->id, 'status' => 'STATUS_SCHEDULED',
            'home_score' => null, 'away_score' => null]);
        ObservedCfbGameFixture::observe($game, $event->starts_at);
        $snapshot = app(CfbInputSnapshotBuilder::class)->build($event->fresh(), profileSnapshotRelease(profileSnapshotConfiguration()));
        expect(data_get($snapshot->metadata, 'cfb_elo_input_capture.execution_profile.model_version'))->toBe('cfb-elo-2.0.3')
            ->and(data_get($snapshot->inputs, 'home.elo_evidence.ancestor_capture.policy'))->toBe('cfb-owned-ancestor-input-cohort-v2')
            ->and(data_get($snapshot->inputs, 'home.elo'))->toBe(1500.0)
            ->and(data_get($snapshot->inputs, 'home.elo_evidence.qualified'))->toBeFalse()
            ->and(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
    } finally {
        $this->travelBack();
    }
});

it('refuses incompatible prospective release projections before any SQL', function (string $case): void {
    $config = profileSnapshotConfiguration();
    $sport = 'cfb';
    $calculator = 'cfb-pregame-rules';
    $hash = null;
    match ($case) {
        'hash' => $hash = str_repeat('0', 64),
        'sport' => $sport = 'nfl',
        'calculator' => $calculator = 'other-calculator',
        'policy' => $config['inputs']['elo_integrity']['model_version'] = 'cfb-elo-2.0.2',
        'reader' => $config['inputs']['point_in_time_elo'] = false,
    };
    $release = profileSnapshotRelease($config, $sport, $calculator, $hash);
    $connection = DB::connection();
    $dispatcher = $connection->getEventDispatcher();
    $connection->setEventDispatcher(clone $dispatcher);
    $queries = 0;
    $connection->listen(function () use (&$queries): void {
        $queries++;
    });
    try {
        expect(fn () => app(CfbInputSnapshotBuilder::class)->build(new SportEvent, $release))->toThrow(EloAdmissionRefused::class);
        expect($queries)->toBe(0)->and($connection->transactionLevel())->toBe(0);
    } finally {
        $connection->setEventDispatcher($dispatcher);
    }
})->with(['hash', 'sport', 'calculator', 'policy', 'reader']);
