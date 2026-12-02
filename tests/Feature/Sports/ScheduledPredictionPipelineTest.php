<?php

use App\Models\MLB\Game;
use App\Models\MLB\Team;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;

uses()->group('sports');

it('registers every configured sport prediction pipeline stage', function () {
    $commands = collect(app(Schedule::class)->events())
        ->pluck('command')
        ->filter()
        ->values();

    foreach (['nba', 'nfl', 'mlb', 'cbb', 'wcbb', 'wnba', 'cfb'] as $sport) {
        foreach (['grade-predictions', 'calculate-elo', 'calculate-team-metrics', 'generate-predictions'] as $stage) {
            $scheduledStage = $sport === 'nfl' && $stage === 'generate-predictions' ? 'run-pregame-pipeline' : $stage;
            expect($commands->contains(
                fn (string $command): bool => str_contains($command, "{$sport}:{$scheduledStage} --season=")
            ))->toBeTrue("Missing scheduled command for {$sport}:{$stage}");
        }
    }
});

it('schedules shadow decisions and settlement feedback after nba nfl and mlb predictions', function () {
    $events = collect(app(Schedule::class)->events());
    $commands = $events->pluck('command')->filter()->values();

    foreach (['nba', 'nfl', 'mlb'] as $sport) {
        expect($commands->contains(
            fn (string $command): bool => str_contains($command, "sports:record-shadow-bet-decisions --sport={$sport}")
        ))->toBeTrue("Missing shadow decision schedule for {$sport}");
        expect($commands->contains(
            fn (string $command): bool => str_contains($command, "sports:settle-bet-decisions --sport={$sport}")
        ))->toBeTrue("Missing settlement feedback schedule for {$sport}");
    }

    expect($commands->contains(
        fn (string $command): bool => str_contains($command, 'mlb:backtest-pick-candidates --season=')
    ))->toBeTrue('Missing MLB pick-candidate grading schedule');

    $mlbPickGrading = $events->first(
        fn ($event): bool => str_contains((string) $event->command, 'mlb:backtest-pick-candidates --season=')
    );
    $mlbSettlement = $events->first(
        fn ($event): bool => str_contains((string) $event->command, 'sports:settle-bet-decisions --sport=mlb')
    );
    $mlbInference = $events->first(
        fn ($event): bool => str_contains((string) $event->command, 'mlb:run-tabular-shadow --skip-decisions')
    );
    $mlbPeriodInference = $events->first(
        fn ($event): bool => str_contains((string) $event->command, 'mlb:run-period-shadow --skip-decisions')
    );
    $mlbShadow = $events->first(
        fn ($event): bool => str_contains((string) $event->command, 'sports:record-shadow-bet-decisions --sport=mlb')
    );

    expect($mlbPickGrading?->expression)->toBe('40 4 * * *')
        ->and($mlbSettlement?->expression)->toBe('50 4 * * *')
        ->and($mlbInference?->expression)->toBe('10 6 * * *')
        ->and($mlbInference?->withoutOverlapping)->toBeTrue()
        ->and($mlbInference?->runInBackground)->toBeFalse()
        ->and($mlbPeriodInference?->expression)->toBe('12 6 * * *')
        ->and($mlbPeriodInference?->withoutOverlapping)->toBeTrue()
        ->and($mlbPeriodInference?->runInBackground)->toBeFalse()
        ->and($mlbShadow?->expression)->toBe('15 6 * * *');

    $reflection = new ReflectionObject($mlbInference);
    $filters = $reflection->getProperty('filters');
    $afterCallbacks = $reflection->getProperty('afterCallbacks');

    expect($filters->getValue($mlbInference))->not->toBeEmpty()
        ->and($afterCallbacks->getValue($mlbInference))->toHaveCount(1);
});

it('refreshes MLB snapshots shadow inference and decisions after every odds sync window', function () {
    $events = collect(app(Schedule::class)->events());

    $predictionRefresh = $events->first(
        fn ($event): bool => $event->description === 'MLB: Refresh Predictions After Odds Sync'
    );
    $dailyPicksRefresh = $events->first(
        fn ($event): bool => $event->description === 'MLB: Refresh Daily Picks After Odds Sync'
    );
    $shadowRefresh = $events->first(
        fn ($event): bool => $event->description === 'MLB: Refresh Tabular Shadow After Odds Sync'
    );
    $periodRefresh = $events->first(
        fn ($event): bool => $event->description === 'MLB: Refresh F3/F5 Shadow After Odds Sync'
    );
    $decisionRefresh = $events->first(
        fn ($event): bool => $event->description === 'MLB: Record Refreshed Shadow Decisions'
    );

    expect((string) $predictionRefresh?->command)
        ->toContain('mlb:generate-predictions --season=')
        ->and($predictionRefresh?->expression)->toBe('30 8,12,16,20 * * *')
        ->and((string) $dailyPicksRefresh?->command)->toContain('mlb:generate-daily-picks --today --season=')
        ->and($dailyPicksRefresh?->expression)->toBe('35 8,12,16,20 * * *')
        ->and((string) $shadowRefresh?->command)->toContain('mlb:run-tabular-shadow --skip-decisions')
        ->and($shadowRefresh?->expression)->toBe('50 8,12,16,20 * * *')
        ->and((string) $periodRefresh?->command)->toContain('mlb:run-period-shadow --skip-decisions')
        ->and($periodRefresh?->expression)->toBe('55 8,12,16,20 * * *')
        ->and((string) $decisionRefresh?->command)->toContain('sports:record-shadow-bet-decisions --sport=mlb')
        ->and($decisionRefresh?->expression)->toBe('58 8,12,16,20 * * *');

    foreach ([$predictionRefresh, $dailyPicksRefresh, $shadowRefresh, $periodRefresh, $decisionRefresh] as $event) {
        expect($event)->not->toBeNull()
            ->and($event->withoutOverlapping)->toBeTrue()
            ->and($event->runInBackground)->toBeFalse();

        $reflection = new ReflectionObject($event);
        $filters = $reflection->getProperty('filters');
        $afterCallbacks = $reflection->getProperty('afterCallbacks');

        expect($filters->getValue($event))->not->toBeEmpty()
            ->and($afterCallbacks->getValue($event))->toHaveCount(1);
    }
});

it('reconciles the previous MLB scoreboard before nightly grading', function () {
    $events = collect(app(Schedule::class)->events());
    $scoreboard = $events->first(
        fn ($event): bool => $event->description === 'MLB: Reconcile Previous Day Scoreboard'
    );
    $lineScores = $events->first(
        fn ($event): bool => $event->description === 'MLB: Repair Missing Line Scores'
    );
    $grading = $events->first(
        fn ($event): bool => str_contains((string) $event->command, 'mlb:grade-predictions --season=')
    );

    expect($scoreboard)->not->toBeNull()
        ->and((string) $scoreboard?->command)->toContain('espn:sync-mlb-games-scoreboard')
        ->and((string) $scoreboard?->command)->toContain('--sync')
        ->and($scoreboard?->expression)->toBe('5 4 * * *')
        ->and($lineScores?->expression)->toBe('10 4 * * *')
        ->and($grading?->expression)->toBe('30 4 * * *');
});

it('schedules bounded single-server weekly model training for MLB and NFL', function () {
    $events = collect(app(Schedule::class)->events());
    $mlb = $events->first(
        fn ($event): bool => $event->description === 'MLB: Weekly Model Challenger Training'
    );
    $nfl = $events->first(
        fn ($event): bool => $event->description === 'NFL: Weekly Model Challenger Training'
    );
    $mlbPeriod = $events->first(
        fn ($event): bool => $event->description === 'MLB: Weekly F3/F5 Model Training'
    );

    expect($mlb)->not->toBeNull()
        ->and((string) $mlb?->command)->toContain('sports:train-weekly-model-challenger mlb')
        ->and($mlb?->expression)->toBe('40 6 * * 1')
        ->and($mlb?->timezone)->toBe('America/Chicago')
        ->and($mlb?->withoutOverlapping)->toBeTrue()
        ->and($mlb?->expiresAt)->toBe(360)
        ->and($mlb?->onOneServer)->toBeTrue()
        ->and($mlb?->runInBackground)->toBeFalse()
        ->and($mlbPeriod)->toBeNull()
        ->and($nfl)->not->toBeNull()
        ->and((string) $nfl?->command)->toContain('sports:train-weekly-model-challenger nfl')
        ->and($nfl?->expression)->toBe('40 12 * * 2')
        ->and($nfl?->timezone)->toBe('America/Chicago')
        ->and($nfl?->withoutOverlapping)->toBeTrue()
        ->and($nfl?->expiresAt)->toBe(360)
        ->and($nfl?->onOneServer)->toBeTrue()
        ->and($nfl?->runInBackground)->toBeFalse();
});

it('audits NFL frozen spread validation daily after grading without fetching odds', function () {
    $event = collect(app(Schedule::class)->events())->first(
        fn ($event) => $event->description === 'NFL: Validate Frozen Spread History'
    );
    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('50 8 * * *')
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->command)->toContain('nfl:validate-spread-models')->not->toContain('sync-odds');
});

it('gates scheduled MLB backtests and scoreboard sync during the November offseason', function (?string $gameDate, string $status, bool $expected) {
    $this->travelTo(CarbonImmutable::parse('2026-11-10 16:00', 'America/Chicago'));
    // Laravel evaluates between() when the event is registered.
    Illuminate\Support\Facades\Schedule::swap(new Schedule(config('app.timezone')));
    require base_path('routes/console.php');

    if ($gameDate !== null) {
        Game::factory()->postseason()->create([
            'season' => 2026,
            'game_date' => $gameDate,
            'status' => $status,
            'home_team_id' => Team::factory(),
            'away_team_id' => Team::factory(),
        ]);
    }

    $events = collect(app(Schedule::class)->events())->keyBy('description');
    expect($events['MLB: Grade Pick Candidates']->filtersPass(app()))->toBe($expected)
        ->and($events['MLB: Live Scoreboard Sync']->filtersPass(app()))->toBe($expected);
})->with([
    'empty offseason' => [null, 'STATUS_FINAL', false],
    'older postseason final' => ['2026-11-04', 'STATUS_FINAL', false],
    'recent postseason final' => ['2026-11-09', 'STATUS_FINAL', true],
    'upcoming postseason game' => ['2026-11-12', 'STATUS_SCHEDULED', true],
    'canceled postseason game' => ['2026-11-10', 'STATUS_CANCELED', false],
]);

it('keeps sport pipelines closed in their offseason', function (string $sport, string $date) {
    $this->travelTo(CarbonImmutable::parse($date.' 16:00', 'America/Chicago'));
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_starts_with($event->description ?? '', $sport.':'));

    expect($events)->not->toBeEmpty();
    expect($events->filter(fn ($event) => $event->filtersPass(app()))->pluck('description')->all())->toBe([]);
})->with([
    ['NBA', '2026-07-15'],
    ['CBB', '2026-06-15'],
    ['WCBB', '2026-06-15'],
    ['MLB', '2026-12-15'],
    ['WNBA', '2026-11-10'],
    ['NFL', '2026-04-15'],
    ['CFB', '2026-05-15'],
]);

it('dispatches private NFL collection to existing workers only behind its separate disabled flag', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains($event->command ?? '', 'nfl:collect-private-shadow --limit=3'));
    expect($event)->not->toBeNull()->and($event->expression)->toBe('*/5 * * * *')
        ->and($event->command)->toContain('ops:dispatch-scheduled')->and($event->runInBackground)->toBeFalse()->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->onOneServer)->toBeTrue();
    config(['nfl_ml.private_shadow.enabled' => false]);
    expect($event->filtersPass(app()))->toBeFalse();
    config(['nfl_ml.private_shadow.enabled' => true]);
    expect($event->filtersPass(app()))->toBeTrue();
});
