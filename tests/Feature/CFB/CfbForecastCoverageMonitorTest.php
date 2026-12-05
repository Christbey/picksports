<?php

use App\Models\CalculationRelease;
use App\Models\CalculationRun;
use App\Models\CanonicalPrediction;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Models\EventInputSnapshot;
use App\Models\Healthcheck;
use App\Models\SportEvent;
use App\Models\User;
use App\Notifications\CfbForecastCoverageAlert;
use App\Services\CFB\Predictions\CfbForecastCoverage;
use App\Support\CFB\CfbGameStart;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-28 12:00:00', 'America/Chicago'));
    config(['app.timezone' => 'America/Chicago', 'prediction_lifecycle.canonical_pipeline.cfb' => true]);
    Http::preventStrayRequests();
    Notification::fake();
});
afterEach(fn () => $this->travelBack());

function coverageMonitorGame(string $start = '2026-12-30 18:00:00'): Game
{
    $kickoff = CarbonImmutable::parse($start, 'America/Chicago');
    $event = SportEvent::factory()->create(['sport' => 'cfb', 'season' => 2026, 'season_type' => '3',
        'starts_at' => $kickoff, 'status' => 'STATUS_SCHEDULED']);

    $espnId = '401999'.str_pad((string) $event->id, 3, '0', STR_PAD_LEFT);

    return Game::factory()->create(['sport_event_id' => $event->id, 'season' => 2026, 'season_type' => '3',
        'postseason_round' => 3, 'home_team_id' => Team::factory(), 'away_team_id' => Team::factory(),
        'espn_event_id' => $espnId, 'status' => 'STATUS_SCHEDULED',
        ...CfbGameStart::attributes($kickoff->utc()->toIso8601String(), [], 'espn_verified_summary', $espnId)]);
}

function coverageMonitorPrediction(Game $game, int $ageHours = 0): CanonicalPrediction
{
    $release = CalculationRelease::factory()->approved()->create(['sport' => 'cfb', 'phase' => 'pregame']);
    $inputs = ['home_rating' => 1510.0 + $ageHours, 'away_rating' => 1490.0];
    $snapshot = EventInputSnapshot::factory()->create(['inputs' => $inputs,
        'content_hash' => hash('sha256', json_encode($inputs, JSON_THROW_ON_ERROR)), 'sport' => 'cfb', 'phase' => 'pregame',
        'sport_event_id' => $game->sport_event_id, 'captured_at' => now()->subHours($ageHours),
        'cutoff_at' => $game->sportEvent->starts_at, 'pregame_safety_status' => 'verified']);
    $run = CalculationRun::factory()->create(['sport_event_id' => $game->sport_event_id,
        'calculation_release_id' => $release->id, 'event_input_snapshot_id' => $snapshot->id, 'status' => 'succeeded']);
    $prediction = CanonicalPrediction::factory()->create(['sport_event_id' => $game->sport_event_id,
        'revision' => 1 + (int) CanonicalPrediction::where('sport_event_id', $game->sport_event_id)->where('phase', 'pregame')->max('revision'),
        'calculation_run_id' => $run->id, 'sport' => 'cfb', 'phase' => 'pregame', 'publication_state' => 'draft',
        'generated_at' => now()->subHours($ageHours), 'published_at' => now()->subHours($ageHours),
        'output_metadata' => ['input_quality' => ['qualified' => false, 'risk_flags' => ['core_forecast_only']]]]);
    foreach (['spread' => -7, 'total' => 50] as $type => $line) {
        $prediction->markets()->create(['market_type' => $type, 'selection' => $type === 'spread' ? 'home' : 'combined', 'projected_line' => $line]);
    }
    $prediction->update(['publication_state' => 'published']);

    return $prediction;
}

it('reports fresh core forecasts without treating betting holds or missing metrics as an outage', function (): void {
    $game = coverageMonitorGame();
    coverageMonitorPrediction($game);
    $report = app(CfbForecastCoverage::class)->report(2026, 8, 6);
    expect($report['ready'])->toBeTrue()->and($report['fresh_count'])->toBe(1)->and($report['issues'])->toBe([]);
});

it('uses only aggregate projections when selecting the latest readable revisions', function (): void {
    $game = coverageMonitorGame();
    coverageMonitorPrediction($game, 7);
    $fresh = coverageMonitorPrediction($game);
    DB::enableQueryLog();
    try {
        $report = app(CfbForecastCoverage::class)->report(2026, 8, 6);
        $grouped = collect(DB::getQueryLog())->pluck('query')->filter(fn ($sql) => str_contains($sql, 'MAX(predictions.id)'))->sole();
        // SQLite accepts a wildcard beside MAX; MySQL ONLY_FULL_GROUP_BY must reject it.
        expect(strstr($grouped, ' from ', true))->not->toContain('*')
            ->and($report['games'][0]['prediction_id'])->toBe($fresh->public_id)
            ->and($report['ready'])->toBeTrue();
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
});

it('finds missing and stale forecasts including January playoff matchups', function (): void {
    $missing = coverageMonitorGame('2027-01-02 18:00:00');
    $stale = coverageMonitorGame();
    coverageMonitorPrediction($stale, 7);
    $report = app(CfbForecastCoverage::class)->report(2026, 8, 6);
    $issues = collect($report['issues'])->keyBy('game_id');
    expect($report['issue_count'])->toBe(2)
        ->and($issues[$missing->id]['risk_flags'])->toContain('missing_forecast')
        ->and($issues[$stale->id]['risk_flags'])->toContain('stale_forecast');
});

it('excludes known past kickoffs and distant rounds from missing forecast alerts', function (): void {
    coverageMonitorGame('2026-12-28 11:00:00');
    coverageMonitorGame('2027-01-20 18:00:00');
    $report = app(CfbForecastCoverage::class)->report(2026, 8, 6);
    expect($report['known_matchups'])->toBe(0)->and($report['ready'])->toBeTrue()
        ->and($report['limitations'])->not->toBe([]);
});

it('flags unknown kickoff evidence instead of inventing a future start', function (): void {
    $game = coverageMonitorGame();
    $game->update(['kickoff_observation' => null]);
    expect(app(CfbForecastCoverage::class)->report(2026, 8, 6)['issues'][0]['risk_flags'])
        ->toContain('unverified_kickoff', 'missing_forecast');
});

it('flags changed stored cutoff and incomplete forecast markets', function (): void {
    $game = coverageMonitorGame();
    $prediction = coverageMonitorPrediction($game);
    $prediction->markets()->where('market_type', 'total')->delete();
    // Explicit fixture corruption; normal immutable snapshot writes remain protected.
    DB::table('event_input_snapshots')->where('id', $prediction->calculationRun->event_input_snapshot_id)
        ->update(['cutoff_at' => now()->addDays(3)->format('Y-m-d H:i:s')]);
    expect(app(CfbForecastCoverage::class)->report(2026, 8, 6)['issues'][0]['risk_flags'])
        ->toContain('unsafe_publication', 'incomplete_forecast');
});

it('queues admin alerts once per incident with reminders and new issue alerts', function (): void {
    $admin = User::factory()->create(['is_admin' => true]);
    $member = User::factory()->create(['is_admin' => false]);
    coverageMonitorGame();
    $args = ['--season' => 2026, '--notify' => true];
    expect(Artisan::call('cfb:check-forecast-coverage', $args))->toBe(1);
    Notification::assertSentTo($admin, CfbForecastCoverageAlert::class);
    Notification::assertNotSentTo($member, CfbForecastCoverageAlert::class);
    expect(Artisan::call('cfb:check-forecast-coverage', $args))->toBe(1);
    Notification::assertSentToTimes($admin, CfbForecastCoverageAlert::class, 1);
    coverageMonitorGame('2027-01-02 18:00:00');
    Artisan::call('cfb:check-forecast-coverage', $args);
    Notification::assertSentToTimes($admin, CfbForecastCoverageAlert::class, 2);
    $this->travel(7)->hours();
    Artisan::call('cfb:check-forecast-coverage', $args);
    Notification::assertSentToTimes($admin, CfbForecastCoverageAlert::class, 3);
    expect(Healthcheck::where('check_type', 'cfb_forecast_coverage')->count())->toBe(4);
});

it('does not send mail without the notify option and renders actionable admin mail', function (): void {
    $game = coverageMonitorGame();
    $this->artisan('cfb:check-forecast-coverage', ['--season' => 2026])->assertFailed();
    Notification::assertNothingSent();
    $report = app(CfbForecastCoverage::class)->report(2026, 8, 6);
    $mail = (new CfbForecastCoverageAlert($report))->toMail(User::factory()->make());
    expect($mail->subject)->toBe('CFB forecast coverage needs attention')
        ->and(implode(' ', $mail->introLines))->toContain($game->name, 'missing_forecast');
});

it('keeps the January monitor on the preceding football season', function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-01-02 12:00:00', 'America/Chicago'));
    coverageMonitorGame('2027-01-04 18:00:00');
    expect(Artisan::call('cfb:check-forecast-coverage'))->toBe(1)
        ->and(json_decode(Artisan::output(), true)['season'])->toBe(2026);
});

it('schedules coverage checks after the hourly refresh budget with season and overlap guards', function (): void {
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === 'CFB: Monitor Forecast Coverage');
    expect($event)->not->toBeNull()->and($event->expression)->toBe('20 * * * *')
        ->and($event->timezone)->toBe('America/Chicago')->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->onOneServer)->toBeTrue()->and($event->command)->toContain('--season=2026', '--notify');
    expect($event->filtersPass(app()))->toBeTrue();
    $this->travelTo(CarbonImmutable::parse('2027-02-02 12:00:00', 'America/Chicago'));
    expect($event->filtersPass(app()))->toBeFalse();
    $this->travelTo(CarbonImmutable::parse('2026-12-28 12:00:00', 'America/Chicago'));
    config(['prediction_lifecycle.canonical_pipeline.cfb' => false]);
    expect($event->filtersPass(app()))->toBeFalse();

});

it('rearms the same incident after a healthy check', function (): void {
    $admin = User::factory()->create(['is_admin' => true]);
    $game = coverageMonitorGame();
    $args = ['--season' => 2026, '--notify' => true];
    Artisan::call('cfb:check-forecast-coverage', $args);
    $prediction = coverageMonitorPrediction($game);
    expect(Artisan::call('cfb:check-forecast-coverage', $args))->toBe(0);
    DB::table('predictions')->where('id', $prediction->id)->update(['publication_state' => 'withdrawn']);
    expect(Artisan::call('cfb:check-forecast-coverage', $args))->toBe(1);
    Notification::assertSentToTimes($admin, CfbForecastCoverageAlert::class, 2);
});

it('reports absent admin recipients without pretending an alert was queued', function (): void {
    coverageMonitorGame();
    expect(Artisan::call('cfb:check-forecast-coverage', ['--season' => 2026, '--notify' => true]))->toBe(1)
        ->and(json_decode(Artisan::output(), true)['notification'])->toBe('no_admin_recipients');
    Notification::assertNothingSent();
});

it('rejects an unbounded monitor horizon before recording or notifying', function (): void {
    expect(Artisan::call('cfb:check-forecast-coverage', ['--days-forward' => 90, '--notify' => true]))->toBe(2)
        ->and(Healthcheck::count())->toBe(0);
    Notification::assertNothingSent();
});
