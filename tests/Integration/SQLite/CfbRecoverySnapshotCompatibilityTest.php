<?php

use App\Application\Predictions\Data\CalculationReleaseData;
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

it('keeps a frozen recovery identity on the same explicit snapshot profile without granting mutation approval', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-02T12:00:00Z'));
    try {
        $event = SportEvent::factory()->create(['sport' => 'cfb', 'season' => 2026, 'starts_at' => now()->addDay()]);
        $home = Team::factory()->create(['espn_id' => '100', 'elo_rating' => 2100]);
        $away = Team::factory()->create(['espn_id' => '200', 'elo_rating' => 1900]);
        $game = Game::factory()->create(['sport_event_id' => $event->id, 'season' => 2026, 'season_type' => '2',
            'home_team_id' => $home->id, 'away_team_id' => $away->id, 'status' => 'STATUS_SCHEDULED', 'home_score' => null, 'away_score' => null]);
        ObservedCfbGameFixture::observe($game, $event->starts_at);
        $config = CfbEloExecutionProfile::prospectiveFinalRecovery()->releaseConfiguration(app(CfbCalculationReleaseDefinition::class)->configuration());
        // Isolate read-cohort compatibility; learned-artifact qualification remains a separate scope.
        foreach (['football_signals', 'candidate_suite', 'independent_result_rating'] as $key) {
            $config[$key]['enabled'] = false;
        }
        $config['scoring_challenger'] = [];
        $version = '1.11.2+recovery.01k'.str_repeat('0', 23);
        $release = new CalculationReleaseData('synthetic-frozen-read', 'cfb', 'pregame', 'cfb-pregame-rules', 'rules', $version,
            'synthetic-source', app(CanonicalPayloadHasher::class)->hash($config), 'cfb-pregame-v1', $config);
        $snapshot = app(CfbInputSnapshotBuilder::class)->build($event->fresh(), $release);
        expect(data_get($snapshot->metadata, 'cfb_elo_input_capture.execution_profile.model_version'))->toBe('cfb-elo-2.0.3')
            ->and(data_get($snapshot->inputs, 'home.elo_evidence.ancestor_capture.policy'))->toBe('cfb-owned-ancestor-input-cohort-v2')
            ->and(data_get($snapshot->inputs, 'home.elo'))->toBe(1500.0)
            ->and(data_get($snapshot->inputs, 'home.elo_evidence.qualified'))->toBeFalse()
            ->and(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
    } finally {
        $this->travelBack();
    }
});
