<?php

use App\Actions\CFB\GenerateCanonicalPrediction;
use App\Actions\ESPN\CFB\SyncGameMetadata;
use App\Application\Predictions\Data\CalculationReleaseData;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CalculationRelease;
use App\Models\CFB\EloRating;
use App\Models\CFB\FpiRating;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Models\ModelArtifact;
use App\Models\ModelRun;
use App\Models\SportEvent;
use App\Services\Api\V2\CanonicalSportPredictionQuery;
use App\Services\CFB\Predictions\CfbCalculationReleaseDefinition;
use App\Services\CFB\Predictions\CfbCalculator;
use App\Services\CFB\Predictions\CfbInputSnapshotBuilder;
use App\Services\CFB\Predictions\CfbResultOnlyInputSnapshotBuilder;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Support\CFB\CfbGameStart;
use App\Support\CFB\CfbWeek;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-04T18:00:00Z'));
    config(['app.timezone' => 'America/Chicago', 'prediction_lifecycle.canonical_pipeline.cfb' => true,
        'prediction_lifecycle.canonical_reads.cfb' => true]);
    Http::preventStrayRequests();
});
afterEach(fn () => $this->travelBack());

function resultRecoveryFixture(?bool $forecastAllowed = null): array
{
    $configuration = app(CfbCalculationReleaseDefinition::class)->configuration();
    unset($configuration['inputs']['elo_integrity']);
    if ($forecastAllowed !== null) {
        $run = ModelRun::create(['id' => (string) Str::uuid(), 'sport' => 'cfb', 'run_type' => 'training',
            'model_version' => 'fixture', 'feature_version' => 'fixture', 'blend_version' => 'fixture',
            'config_hash' => str_repeat('a', 64), 'code_version' => 'fixture', 'status' => 'completed', 'started_at' => now()]);
        $artifact = ModelArtifact::create(['training_run_id' => $run->id, 'sport' => 'cfb',
            'market_type' => 'multi_market', 'model_type' => 'cfb_possession', 'model_version' => 'fixture',
            'feature_version' => 'fixture', 'dataset_hash' => str_repeat('a', 64),
            'artifact_path' => 'fixture-not-read.json', 'artifact_hash' => str_repeat('b', 64),
            'status' => $forecastAllowed ? 'promoted' : 'challenger',
            'promotion_decision' => ['forecast_allowed' => $forecastAllowed, 'betting_allowed' => false]]);
        $configuration['scoring_challenger']['artifact_id'] = $artifact->id;
    }

    $release = CalculationRelease::factory()->approved()->create([
        'sport' => 'cfb', 'phase' => 'pregame', 'calculator_name' => 'cfb-pregame-rules',
        'release_type' => 'rules', 'semantic_version' => '1.11.0', 'input_schema_version' => 'cfb-pregame-v1',
        'configuration' => $configuration, 'configuration_hash' => app(CanonicalPayloadHasher::class)->hash($configuration),
        'metadata' => null, 'effective_at' => '2026-11-01 00:00:00', 'approved_at' => '2026-11-01 00:00:00',
        'effective_at_utc' => null, 'approved_at_utc' => null,
    ]);
    $home = Team::factory()->create(['elo_rating' => 9999]);
    $away = Team::factory()->create(['elo_rating' => 1]);
    $past = null;
    foreach (range(1, 8) as $i) {
        $past = Game::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
            'season' => 2026, 'season_type' => 2, 'status' => 'STATUS_FINAL',
            'game_date' => '2026-10-'.str_pad((string) $i, 2, '0', STR_PAD_LEFT),
            'home_score' => 28 + $i, 'away_score' => 21, 'neutral_site' => true,
            'created_at' => '2026-11-01 00:00:00', 'updated_at' => '2026-11-01 00:00:00']);
    }
    $history = EloRating::factory()->create(['team_id' => $home->id, 'game_id' => $past->id,
        'season' => 2026, 'season_type' => '2', 'week' => 1, 'date' => '2026-10-08', 'elo_rating' => 1550, 'elo_change' => 10,
        'model_version' => 'cfb-elo-2.0.1', 'active_slot' => 1]);
    $event = SportEvent::factory()->create(['sport' => 'cfb', 'season' => 2026, 'season_type' => '2',
        'status' => 'STATUS_SCHEDULED', 'starts_at' => '2026-12-05 11:00:00', 'neutral_site' => true]);
    $game = Game::factory()->create(['sport_event_id' => $event->id, 'espn_event_id' => '401999002',
        'home_team_id' => $home->id, 'away_team_id' => $away->id, 'season' => 2026, 'season_type' => 2,
        'status' => 'STATUS_SCHEDULED', 'neutral_site' => true,
        ...CfbGameStart::attributes('2026-12-05T17:00:00Z', [], 'espn_verified_summary', '401999002')]);

    return [$event->fresh(), $game->fresh(), $release->fresh(), $history->fresh()];
}

it('uses the existing result baseline without reading or blessing legacy Elo history', function (): void {
    [$event, $game, $release, $history] = resultRecoveryFixture();
    $before = $history->getAttributes();
    $releaseBefore = $release->getAttributes();
    $eloQueries = [];
    DB::listen(function ($query) use (&$eloQueries): void {
        if (str_contains($query->sql, 'cfb_elo_ratings')) {
            $eloQueries[] = $query->sql;
        }
    });
    $data = CalculationReleaseData::fromModel($release);
    $snapshot = app(CfbInputSnapshotBuilder::class)->build($event, $data);
    $output = app(CfbCalculator::class)->calculate($snapshot, $data);
    expect($eloQueries)->toBe([])
        ->and($snapshot->inputs['home']['elo'])->toBe(1500.0)
        ->and($snapshot->inputs['home']['elo_evidence']['qualified'])->toBeFalse()
        ->and($snapshot->inputs['core_forecast_only'])->toBeTrue()
        ->and($snapshot->pregameSafetyStatus)->toBe('verified')
        ->and($output->diagnostics['spread_baseline'])->toBe('independent_completed_results')
        ->and($output->metadata['input_quality']['qualified'])->toBeFalse()
        ->and($output->metadata['input_quality']['risk_flags'])->toContain('core_forecast_only')
        ->and(collect($output->markets)->first(fn ($m) => $m->marketType === 'spread')->projectedLine)
        ->toBe(-$snapshot->inputs['independent_result_rating']['home_margin'])
        ->and($history->fresh()->getAttributes())->toBe($before)
        ->and($release->fresh()->getAttributes())->toBe($releaseBefore)
        ->and(DB::connection()->transactionLevel())->toBe(0);
});

it('publishes a native core forecast under the unchanged approved release', function (): void {
    [$event, $game, $release] = resultRecoveryFixture();
    $prediction = app(GenerateCanonicalPrediction::class)->execute($game);
    expect($prediction->publication_state)->toBe('published')
        ->and($prediction->calculationRun->calculation_release_id)->toBe($release->id)
        ->and($prediction->markets()->count())->toBe(4)
        ->and($prediction->calculationRun->inputSnapshot->cutoff_at->getTimestamp())->toBe(CfbGameStart::for($game)->getTimestamp())
        ->and($release->fresh()->semantic_version)->toBe('1.11.0')
        ->and(app(CanonicalSportPredictionQuery::class)
            ->queryForSport('cfb', ['game_id' => $game->id])->first()?->public_id)->toBe($prediction->public_id);
});

it('does not use result recovery for unreviewed policy shapes or newer releases', function (string $case): void {
    [, , $release] = resultRecoveryFixture();
    if ($case === 'newer') {
        $release->semantic_version = '1.11.1';
    } elseif ($case === 'disabled') {
        $configuration = $release->configuration;
        $configuration['independent_result_rating']['enabled'] = false;
        $release->configuration = $configuration;
        $release->configuration_hash = app(CanonicalPayloadHasher::class)->hash($configuration);
    } else {
        $configuration = $release->configuration;
        $configuration['inputs']['elo_integrity'] = null;
        $release->configuration = $configuration;
        $release->configuration_hash = app(CanonicalPayloadHasher::class)->hash($configuration);
    }
    expect(app(CfbResultOnlyInputSnapshotBuilder::class)->supports(CalculationReleaseData::fromModel($release)))->toBeFalse();
})->with(['newer', 'disabled', 'conflicting_policy']);

it('refuses unsafe timing missing results and changed release facts', function (string $case): void {
    [$event, $game, $release] = resultRecoveryFixture();
    if ($case === 'started') {
        $game->update(['status' => 'STATUS_IN_PROGRESS']);
    } elseif ($case === 'clock') {
        $game->update(['kickoff_observation' => null]);
    } elseif ($case === 'past') {
        $this->travelTo(CarbonImmutable::parse('2026-12-05T18:00:00Z'));
    } elseif ($case === 'no_results') {
        DB::table('cfb_games')->where('status', 'STATUS_FINAL')->update(['home_score' => null]);
    } elseif ($case === 'event_changed') {
        DB::table('sport_events')->where('id', $event->id)->update(['neutral_site' => false]);
    } else {
        DB::table('calculation_releases')->where('id', $release->id)->update(['configuration_hash' => str_repeat('0', 64)]);
    }
    expect(fn () => app(CfbResultOnlyInputSnapshotBuilder::class)->build($event, CalculationReleaseData::fromModel($release)))
        ->toThrow(EloAdmissionRefused::class);
    expect(DB::connection()->transactionLevel())->toBe(0);
})->with(['started', 'clock', 'past', 'no_results', 'event_changed', 'release_changed']);

it('runs the scheduled native forecast without requiring FPI Elo or metric refreshes', function (): void {
    [$event, $game] = resultRecoveryFixture();
    $this->mock(SyncGameMetadata::class)->shouldReceive('execute')->once()->andReturn(true);
    $generations = 0;
    Process::fake(function ($process) use ($game, &$generations) {
        $generations++;
        expect(implode(' ', $process->command))->toContain('cfb:generate-canonical-predictions');
        app(GenerateCanonicalPrediction::class)->execute($game->fresh());

        return Process::result(exitCode: 0);
    });
    $this->artisan('cfb:run-pregame-pipeline', ['--season' => 2026, '--game' => $game->id, '--days-forward' => 8])
        ->assertSuccessful();
    expect(DB::table('predictions')->where('sport_event_id', $event->id)->where('publication_state', 'published')->count())->toBe(1);
    expect($generations)->toBe(1);
});

it('retains the released result baseline with the production-shaped unpromoted shadow artifact', function (): void {
    [$event, $game, $release] = resultRecoveryFixture(false);
    $artifact = ModelArtifact::findOrFail(data_get($release->configuration, 'scoring_challenger.artifact_id'));
    $before = $artifact->getAttributes();
    $data = CalculationReleaseData::fromModel($release);
    expect(app(CfbResultOnlyInputSnapshotBuilder::class)->supports($data))->toBeTrue();
    $snapshot = app(CfbInputSnapshotBuilder::class)->build($event, $data);
    $output = app(CfbCalculator::class)->calculate($snapshot, $data);
    expect($snapshot->inputs['scoring_challenger']['state'])->toBe('shadow_only')
        ->and($output->metadata['scoring_challenger']['promoted'])->toBeFalse()
        ->and($output->metadata['input_quality']['qualified'])->toBeFalse()
        ->and($output->diagnostics['spread_baseline'])->toBe('independent_completed_results')
        ->and(app(GenerateCanonicalPrediction::class)->execute($game)->publication_state)->toBe('published')
        ->and($artifact->fresh()->getAttributes())->toBe($before);
});

it('never replaces an actually promoted forecast challenger with result-only recovery', function (): void {
    [$event, , $release] = resultRecoveryFixture(true);
    $data = CalculationReleaseData::fromModel($release);
    expect(app(CfbResultOnlyInputSnapshotBuilder::class)->supports($data))->toBeFalse();
    expect(fn () => app(CfbResultOnlyInputSnapshotBuilder::class)->build($event, $data))
        ->toThrow(EloAdmissionRefused::class, 'cfb_result_only_requires_supported_standalone_capture');
});

it('uses paired calendar-week postseason FPI and frozen scores while holding unverified Elo', function (): void {
    [$event, $game, $release] = resultRecoveryFixture();
    $event->update(['season_type' => '3']);
    $game->update(['season_type' => 3, 'week' => 1]);
    $data = CalculationReleaseData::fromModel($release);
    $capture = fn () => app(CfbInputSnapshotBuilder::class)->build($event->fresh(), $data);
    $week = CfbWeek::productWeekForDate(2026);
    foreach ([$game->home_team_id => 24.4, $game->away_team_id => 9.0] as $team => $rating) {
        $row = FpiRating::create(['team_id' => $team, 'season' => 2026, 'week' => $week, 'fpi' => $rating]);
        if ($team === $game->home_team_id) {
            expect($capture()->inputs)->toHaveKey('independent_result_rating');
        }
    }
    $snapshot = $capture();
    $output = app(CfbCalculator::class)->calculate($snapshot, $data);
    expect($snapshot->inputs)->not->toHaveKey('independent_result_rating')
        ->and($snapshot->inputs['home']['metrics']['points_per_game'])->toEqual(32.5)
        ->and($output->diagnostics['spread_baseline'])->toBe('fpi_points')
        ->and($output->diagnostics['fpi_home_margin'])->toEqual(15.4)
        ->and($output->metadata['input_quality']['qualified'])->toBeFalse()
        ->and($output->metadata['input_quality']['risk_flags'])->toContain('core_forecast_only', 'home_unverified_elo_provenance');
    $published = app(GenerateCanonicalPrediction::class)->execute($game->fresh());
    expect($published->publication_state)->toBe('published')
        ->and($published->calculationRun->inputSnapshot->inputs['home']['metrics']['fpi'])->toEqual(24.4);
    DB::table('cfb_fpi_ratings')->where('id', $row->id)->update(['updated_at' => now()->addHour()]);
    expect($capture()->inputs)->toHaveKey('independent_result_rating');
});
