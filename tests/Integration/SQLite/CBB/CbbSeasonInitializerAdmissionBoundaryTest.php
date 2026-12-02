<?php

use App\Exceptions\EloAdmissionRefused;
use App\Models\CBB\EloRating;
use App\Models\CBB\Game;
use App\Models\CBB\Team;
use App\Models\ModelRun;
use App\Services\CBB\CbbSeasonInitializer;
use App\Support\BasketballSeason;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

beforeEach(function (): void {
    $this->travelTo('2026-11-02T18:00:00Z');
    config(['elo_integrity.enabled' => false, 'cbb.elo.default' => 1500, 'cbb.elo.offseason_regression_factor' => 0.3]);
    Http::preventStrayRequests();
    Queue::fake();
    expect(BasketballSeason::forDate())->toBe(2027);
    $this->initializationHome = Team::factory()->create(['elo_rating' => 1800]);
    $this->initializationAway = Team::factory()->create(['elo_rating' => 1200]);
    $game = Game::factory()->create([
        'home_team_id' => $this->initializationHome->id, 'away_team_id' => $this->initializationAway->id,
        'season' => 2026, 'season_type' => '2', 'game_date' => '2026-03-01', 'game_time' => '18:00:00',
        'status' => 'STATUS_FINAL', 'home_score' => 75, 'away_score' => 70,
    ]);
    foreach ([[$this->initializationHome, 1700, 12], [$this->initializationAway, 1300, -12]] as [$team, $rating, $change]) {
        EloRating::create(['team_id' => $team->id, 'game_id' => $game->id, 'season' => 2026,
            'week' => 12, 'date' => '2026-03-01', 'elo_rating' => $rating, 'elo_change' => $change]);
    }
    expect(EloRating::where('season', 2027)->exists())->toBeFalse()
        ->and(ModelRun::where('sport', 'cbb')->where('run_type', 'season_initialization')->exists())->toBeFalse()
        ->and(DB::transactionLevel())->toBe(0);
});

function cbbInitializationBoundaryState(): array
{
    $state = [];
    foreach (['cbb_teams', 'cbb_games', 'cbb_elo_ratings', 'model_runs', 'cbb_predictions',
        'prediction_feature_snapshots', 'sport_elo_writer_gates', 'sport_elo_season_initializations'] as $table) {
        $key = $table === 'sport_elo_writer_gates' ? 'sport' : 'id';
        $rows = DB::table($table)->orderBy($key)->limit(2001)->get()->map(fn ($row) => (array) $row)->all();
        if (count($rows) > 2000) {
            throw new RuntimeException('CBB initialization fixture row budget exceeded.');
        }
        $state[$table] = $rows;
    }
    if (strlen(json_encode($state, JSON_THROW_ON_ERROR)) > 4194304) {
        throw new RuntimeException('CBB initialization fixture byte budget exceeded.');
    }

    return $state;
}

function cbbInitializationBoundaryTrace(string $case, array $before, array $after, ?EloAdmissionRefused $error, int $hits, ?int $result): void
{
    $path = getenv('REVIEW_CBB_INITIALIZER_TRACE');
    if (is_string($path) && $path !== '') {
        $json = json_encode(compact('case', 'before', 'after', 'hits', 'result') + ['reason' => $error?->reason], JSON_THROW_ON_ERROR)."\n";
        $directory = dirname($path);
        if (! str_starts_with($path, '/private/tmp/frontend-production-gaps-billing-accessibility-PREP/cbb-season-initializer-before4/')
            || realpath($directory) !== $directory || (fileperms($directory) & 0077) !== 0
            || is_link($path) || (file_exists($path) && ! is_file($path))
            || strlen($json) + (is_file($path) ? filesize($path) : 0) > 4194304
            || file_put_contents($path, $json, FILE_APPEND | LOCK_EX) !== strlen($json)) {
            throw new RuntimeException('CBB initialization trace path, budget or write refused.');
        }
    }
}

it('preserves ordinary legacy CBB season initialization from real prior-season history', function (): void {
    $before = cbbInitializationBoundaryState();
    $result = app(CbbSeasonInitializer::class)->initialize(2027);
    $after = cbbInitializationBoundaryState();
    cbbInitializationBoundaryTrace('legacy-positive', $before, $after, null, 0, $result);
    expect($result)->toBe(2)->and((float) $this->initializationHome->fresh()->elo_rating)->toBe(1640.0)
        ->and((float) $this->initializationAway->fresh()->elo_rating)->toBe(1360.0)
        ->and($after['cbb_elo_ratings'])->toBe($before['cbb_elo_ratings'])
        ->and(ModelRun::where('sport', 'cbb')->where('run_type', 'season_initialization')->where('status', 'completed')->count())->toBe(1)
        ->and(DB::transactionLevel())->toBe(0);
    $run = ModelRun::where('sport', 'cbb')->where('run_type', 'season_initialization')->sole();
    expect($run->parameters['season'])->toBe(2027)->and($run->metadata['teams_initialized'])->toBe(2);
});

it('refuses a CBB initialization Team save veto without partial ratings or a completed run', function (): void {
    $before = cbbInitializationBoundaryState();
    $dispatcher = Team::getEventDispatcher();
    Team::setEventDispatcher(clone $dispatcher);
    $hits = 0;
    Team::updating(function (Team $team) use (&$hits): ?bool {
        if ($team->id === $this->initializationAway->id) {
            $hits++;

            return false;
        }

        return null;
    });
    $error = null;
    $result = null;
    try {
        try {
            $result = app(CbbSeasonInitializer::class)->initialize(2027);
        } catch (EloAdmissionRefused $caught) {
            $error = $caught;
        }
        $after = cbbInitializationBoundaryState();
        cbbInitializationBoundaryTrace('team-veto', $before, $after, $error, $hits, $result);
        expect($hits)->toBe(1)->and($error)->toBeInstanceOf(EloAdmissionRefused::class)
            ->and($after)->toBe($before)->and(DB::transactionLevel())->toBe(0);
    } finally {
        Team::setEventDispatcher($dispatcher);
    }
});

it('refuses legacy CBB initialization when the managed integrity flag is enabled', function (): void {
    config(['elo_integrity.enabled' => true]);
    $before = cbbInitializationBoundaryState();
    $error = null;
    $result = null;
    try {
        $result = app(CbbSeasonInitializer::class)->initialize(2027);
    } catch (EloAdmissionRefused $caught) {
        $error = $caught;
    }
    $after = cbbInitializationBoundaryState();
    cbbInitializationBoundaryTrace('managed-flag', $before, $after, $error, 0, $result);
    expect($error)->toBeInstanceOf(EloAdmissionRefused::class)->and($after)->toBe($before)
        ->and(DB::transactionLevel())->toBe(0);
});

it('refuses CBB initialization on a nonpristine durable gate even with the process flag disabled', function (): void {
    expect(DB::table('sport_elo_writer_gates')->where('sport', 'cbb')->update(['generation' => 1]))->toBe(1);
    $before = cbbInitializationBoundaryState();
    $error = null;
    $result = null;
    try {
        $result = app(CbbSeasonInitializer::class)->initialize(2027);
    } catch (EloAdmissionRefused $caught) {
        $error = $caught;
    }
    $after = cbbInitializationBoundaryState();
    cbbInitializationBoundaryTrace('durable-generation', $before, $after, $error, 0, $result);
    expect($error)->toBeInstanceOf(EloAdmissionRefused::class)->and($after)->toBe($before)
        ->and(DB::transactionLevel())->toBe(0);
});

it('refuses a completed ModelRun callback that rewrites an earlier initialized CBB Team', function (): void {
    $before = cbbInitializationBoundaryState();
    $dispatcher = ModelRun::getEventDispatcher();
    ModelRun::setEventDispatcher(clone $dispatcher);
    $hits = 0;
    ModelRun::created(function (ModelRun $run) use (&$hits): void {
        if ($run->sport === 'cbb' && $run->run_type === 'season_initialization') {
            $hits++;
            DB::table('cbb_teams')->where('id', $this->initializationHome->id)->update(['elo_rating' => 1999]);
        }
    });
    $error = null;
    $result = null;
    try {
        try {
            $result = app(CbbSeasonInitializer::class)->initialize(2027);
        } catch (EloAdmissionRefused $caught) {
            $error = $caught;
        }
        $after = cbbInitializationBoundaryState();
        cbbInitializationBoundaryTrace('late-run-callback', $before, $after, $error, $hits, $result);
        expect($hits)->toBe(1)->and($error)->toBeInstanceOf(EloAdmissionRefused::class)
            ->and($after)->toBe($before)->and(DB::transactionLevel())->toBe(0);
    } finally {
        ModelRun::setEventDispatcher($dispatcher);
    }
});

it('refuses CBB initialization above the finite Team limit without any rating writes', function (): void {
    Team::factory()->count(999)->create(['elo_rating' => 1550]);
    expect(Team::count())->toBe(1001);
    $before = cbbInitializationBoundaryState();
    $dispatcher = Team::getEventDispatcher();
    Team::setEventDispatcher(clone $dispatcher);
    $hits = 0;
    Team::updating(function () use (&$hits): void {
        $hits++;
    });
    $error = null;
    $result = null;
    try {
        try {
            $result = app(CbbSeasonInitializer::class)->initialize(2027);
        } catch (EloAdmissionRefused $caught) {
            $error = $caught;
        }
        $after = cbbInitializationBoundaryState();
        cbbInitializationBoundaryTrace('team-cap', $before, $after, $error, $hits, $result);
        expect($hits)->toBe(0)->and($error)->toBeInstanceOf(EloAdmissionRefused::class)
            ->and($error?->reason)->toBe('cbb_initialization_team_budget')
            ->and($after)->toBe($before)->and(DB::transactionLevel())->toBe(0);
    } finally {
        Team::setEventDispatcher($dispatcher);
    }
});

it('refuses a later CBB Team callback rewriting an already consumed prior-season history source', function (): void {
    $before = cbbInitializationBoundaryState();
    $dispatcher = Team::getEventDispatcher();
    Team::setEventDispatcher(clone $dispatcher);
    $hits = 0;
    Team::updating(function (Team $team) use (&$hits): void {
        if ($team->id === $this->initializationAway->id) {
            $hits++;
            $changed = DB::table('cbb_elo_ratings')->where('team_id', $this->initializationHome->id)
                ->where('season', 2026)->update(['elo_rating' => 1800]);
            expect($changed)->toBe(1);
        }
    });
    $error = null;
    $result = null;
    try {
        try {
            $result = app(CbbSeasonInitializer::class)->initialize(2027);
        } catch (EloAdmissionRefused $caught) {
            $error = $caught;
        }
        $after = cbbInitializationBoundaryState();
        cbbInitializationBoundaryTrace('prior-source-rewrite', $before, $after, $error, $hits, $result);
        expect($hits)->toBe(1)->and($error)->toBeInstanceOf(EloAdmissionRefused::class)
            ->and($after)->toBe($before)->and(DB::transactionLevel())->toBe(0);
    } finally {
        Team::setEventDispatcher($dispatcher);
    }
});

it('refuses a CBB callback expanding an absent prior-season source after default initialization', function (): void {
    EloRating::where('team_id', $this->initializationHome->id)->delete();
    $game = Game::where('season', 2026)->sole();
    $before = cbbInitializationBoundaryState();
    $dispatcher = Team::getEventDispatcher();
    Team::setEventDispatcher(clone $dispatcher);
    $hits = 0;
    Team::updating(function (Team $team) use (&$hits, $game): void {
        if ($team->id === $this->initializationAway->id) {
            $hits++;
            EloRating::create(['team_id' => $this->initializationHome->id, 'game_id' => $game->id,
                'season' => 2026, 'week' => 12, 'date' => '2026-03-01', 'elo_rating' => 1800, 'elo_change' => 12]);
        }
    });
    $error = null;
    $result = null;
    try {
        try {
            $result = app(CbbSeasonInitializer::class)->initialize(2027);
        } catch (EloAdmissionRefused $caught) {
            $error = $caught;
        }
        $after = cbbInitializationBoundaryState();
        cbbInitializationBoundaryTrace('absent-source-expansion', $before, $after, $error, $hits, $result);
        expect($hits)->toBe(1)->and($error?->reason)->toBe('cbb_initialization_prior_source_changed')
            ->and($after)->toBe($before)->and(DB::transactionLevel())->toBe(0);
    } finally {
        Team::setEventDispatcher($dispatcher);
    }
});

it('refuses a CBB callback changing the selected prior history identity or latest order', function (string $variant): void {
    $prior = EloRating::where('team_id', $this->initializationHome->id)->sole();
    $game = Game::factory()->create([
        'home_team_id' => $this->initializationHome->id, 'away_team_id' => $this->initializationAway->id,
        'season' => 2026, 'season_type' => '2', 'game_date' => '2026-03-02', 'game_time' => '18:00:00',
        'status' => 'STATUS_FINAL', 'home_score' => 76, 'away_score' => 71,
    ]);
    $before = cbbInitializationBoundaryState();
    $dispatcher = Team::getEventDispatcher();
    Team::setEventDispatcher(clone $dispatcher);
    $hits = 0;
    Team::updating(function (Team $team) use (&$hits, $prior, $game, $variant): void {
        if ($team->id === $this->initializationAway->id) {
            $hits++;
            if ($variant === 'replacement') {
                expect(DB::table('cbb_elo_ratings')->where('id', $prior->id)->delete())->toBe(1);
            }
            EloRating::create(['team_id' => $this->initializationHome->id,
                'game_id' => $variant === 'replacement' ? $prior->game_id : $game->id,
                'season' => 2026, 'week' => 12, 'date' => $variant === 'replacement' ? '2026-03-01' : '2026-03-02',
                'elo_rating' => 1700, 'elo_change' => 12]);
        }
    });
    $error = null;
    $result = null;
    try {
        try {
            $result = app(CbbSeasonInitializer::class)->initialize(2027);
        } catch (EloAdmissionRefused $caught) {
            $error = $caught;
        }
        $after = cbbInitializationBoundaryState();
        cbbInitializationBoundaryTrace('source-'.$variant, $before, $after, $error, $hits, $result);
        expect($hits)->toBe(1)->and($error?->reason)->toBe('cbb_initialization_prior_source_changed')
            ->and($after)->toBe($before)->and(DB::transactionLevel())->toBe(0);
    } finally {
        Team::setEventDispatcher($dispatcher);
    }
})->with(['replacement', 'later']);
