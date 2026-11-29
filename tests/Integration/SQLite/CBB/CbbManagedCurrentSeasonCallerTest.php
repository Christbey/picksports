<?php

use App\Actions\CBB\GeneratePrediction;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CBB\Game;
use App\Models\CBB\Prediction;
use App\Models\CBB\Team;
use App\Models\SportEvent;
use App\Support\BasketballSeason;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\StandaloneEloTestCase;
use Tests\Support\ManagedEloBaselineFixture;

uses(StandaloneEloTestCase::class);

beforeEach(function (): void {
    $this->travelTo('2026-11-02T18:00:00Z');
    Http::preventStrayRequests();
    Queue::fake();
    expect(BasketballSeason::forDate())->toBe(2027)->and(DB::transactionLevel())->toBe(0);
    $this->managedHome = Team::factory()->create(['school' => 'Northbridge', 'mascot' => 'Hawks', 'elo_rating' => 1500]);
    $this->managedAway = Team::factory()->create(['school' => 'Westhaven', 'mascot' => 'Bears', 'elo_rating' => 1500]);
});

function cbbManagedCallerGame($test, string $caller): Game
{
    $final = $caller === 'command';
    $day = $final ? '2026-11-01' : '2026-11-03';
    $event = SportEvent::factory()->create(['sport' => 'cbb', 'season' => 2027, 'season_type' => '2',
        'status' => $final ? 'STATUS_FINAL' : 'STATUS_SCHEDULED', 'starts_at' => $day.'T18:00:00Z', 'neutral_site' => false]);

    return Game::factory()->create(['home_team_id' => $test->managedHome->id, 'away_team_id' => $test->managedAway->id,
        'sport_event_id' => $event->id, 'season' => 2027, 'season_type' => '2', 'week' => 1,
        'game_date' => $day, 'game_time' => '18:00:00', 'neutral_site' => false,
        'status' => $final ? 'STATUS_FINAL' : 'STATUS_SCHEDULED',
        'home_score' => $final ? 75 : null, 'away_score' => $final ? 70 : null]);
}

function cbbManagedCallerState(): array
{
    $state = [];
    foreach (['cbb_teams', 'cbb_games', 'cbb_elo_ratings', 'cbb_predictions', 'model_runs',
        'prediction_feature_snapshots', 'snapshot_metadata_payloads', 'sport_elo_writer_gates',
        'sport_elo_season_initializations', 'sport_elo_applications', 'sport_elo_application_effects', 'sport_elo_entity_heads'] as $table) {
        $rows = DB::table($table)->orderBy($table === 'sport_elo_writer_gates' ? 'sport' : 'id')
            ->limit(2001)->get()->map(fn ($row) => (array) $row)->all();
        if (count($rows) > 2000) {
            throw new RuntimeException('Managed CBB caller fixture row budget exceeded.');
        }
        $state[$table] = $rows;
    }
    if (strlen(json_encode($state, JSON_THROW_ON_ERROR)) > 4194304) {
        throw new RuntimeException('Managed CBB caller fixture byte budget exceeded.');
    }

    return $state;
}

function cbbManagedCallerTrace(string $case, array $before, array $after, ?RuntimeException $error, ?int $code): void
{
    $path = getenv('REVIEW_CBB_MANAGED_CALLER_TRACE');
    if (is_string($path) && $path !== '') {
        $json = json_encode(compact('case', 'before', 'after', 'code') + ['error' => $error?->getMessage()], JSON_THROW_ON_ERROR)."\n";
        $directory = dirname($path);
        if (! str_starts_with($path, '/private/tmp/frontend-production-gaps-billing-accessibility-PREP/cbb-managed-current-season-before4/')
            || realpath($directory) !== $directory || (fileperms($directory) & 0077) !== 0
            || is_link($path) || (file_exists($path) && ! is_file($path))
            || strlen($json) + (is_file($path) ? filesize($path) : 0) > 4194304
            || file_put_contents($path, $json, FILE_APPEND | LOCK_EX) !== strlen($json)) {
            throw new RuntimeException('Managed CBB caller trace refused.');
        }
    }
}

it('permits a current-season CBB caller with actual shipped managed baseline admission', function (string $caller): void {
    // The shipped helper inspects and applies synthetic initial-1500 admission through real production services.
    ManagedEloBaselineFixture::admit('cbb', 2027, [$this->managedHome->id, $this->managedAway->id]);
    $game = cbbManagedCallerGame($this, $caller);
    $before = cbbManagedCallerState();
    expect($before['sport_elo_season_initializations'])->toHaveCount(2);
    $error = null;
    $code = null;
    $prediction = null;
    try {
        if ($caller === 'command') {
            $code = Artisan::call('cbb:calculate-elo', ['--season' => 2027]);
        } else {
            $prediction = app(GeneratePrediction::class)->execute($game, false);
        }
    } catch (EloAdmissionRefused $caught) {
        $error = $caught;
    }
    $after = cbbManagedCallerState();
    cbbManagedCallerTrace('admitted-'.$caller, $before, $after, $error, $code);
    expect($error)->toBeNull()->and(DB::transactionLevel())->toBe(0);
    if ($caller === 'command') {
        expect($code)->toBe(0)->and($after['cbb_elo_ratings'])->toHaveCount(2)
            ->and($after['sport_elo_applications'])->toHaveCount(1)
            ->and($after['sport_elo_application_effects'])->toHaveCount(2);
    } else {
        expect($prediction)->toBeInstanceOf(Prediction::class)
            ->and($after['cbb_predictions'])->toHaveCount(1)
            ->and($after['prediction_feature_snapshots'])->toHaveCount(1)
            ->and($after['cbb_elo_ratings'])->toBe($before['cbb_elo_ratings']);
    }
    expect(collect($after['model_runs'])->where('run_type', 'season_initialization'))->toHaveCount(0);
})->with(['command', 'forecast']);

it('refuses an unadmitted current-season CBB caller when only the process flag is enabled', function (string $caller): void {
    config(['elo_integrity.enabled' => true]);
    $game = cbbManagedCallerGame($this, $caller);
    $before = cbbManagedCallerState();
    $error = null;
    $code = null;
    try {
        if ($caller === 'command') {
            $code = Artisan::call('cbb:calculate-elo', ['--season' => 2027]);
        } else {
            app(GeneratePrediction::class)->execute($game, false);
        }
    } catch (RuntimeException $caught) {
        // Database and unexpected runtime faults remain failures, not admission evidence.
        if (! $caught instanceof EloAdmissionRefused
            && $caught->getMessage() !== 'Elo writer gate, version, configuration, drain or physical target is not active and coherent.') {
            throw $caught;
        }
        $error = $caught;
    }
    $after = cbbManagedCallerState();
    cbbManagedCallerTrace('unadmitted-'.$caller, $before, $after, $error, $code);
    expect($code === 1 || $error !== null)->toBeTrue()->and($after)->toBe($before)
        ->and(DB::transactionLevel())->toBe(0);
})->with(['command', 'forecast']);

it('refuses a foreign CBB command transaction before mode or source SQL without consuming its owner', function (): void {
    config(['elo_integrity.enabled' => false]);
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $before = cbbManagedCallerState();
    $connection->beginTransaction();
    $dispatcher = $connection->getEventDispatcher();
    $owned = clone $dispatcher;
    $gateQueries = [];
    $owned->listen(QueryExecuted::class, function (QueryExecuted $query) use (&$gateQueries): void {
        if (str_contains($query->sql, 'sport_elo_') || str_contains($query->sql, 'cbb_')
            || in_array('sport_elo_writer_gates', $query->bindings, true)) {
            $gateQueries[] = $query->sql;
        }
    });
    $connection->setEventDispatcher($owned);
    $error = null;
    try {
        try {
            Artisan::call('cbb:calculate-elo', ['--season' => 2027]);
        } catch (EloAdmissionRefused $caught) {
            $error = $caught;
        }
        $queriesDuringCall = $gateQueries;
        $connection->setEventDispatcher($dispatcher);
        $after = cbbManagedCallerState();
        cbbManagedCallerTrace('foreign-command', ['rows' => $before, 'depth' => 1, 'active' => true],
            ['rows' => $after, 'depth' => $connection->transactionLevel(), 'active' => $pdo->inTransaction(),
                'same_pdo' => $connection->getRawPdo() === $pdo, 'gate_queries' => $queriesDuringCall], $error, null);
        expect($error?->reason)->toBe('elo_command_requires_standalone_entry')
            ->and($queriesDuringCall)->toBe([])->and($after)->toBe($before)
            ->and($connection->transactionLevel())->toBe(1)->and($connection->getRawPdo())->toBe($pdo)
            ->and($pdo->inTransaction())->toBeTrue();
    } finally {
        $connection->setEventDispatcher($dispatcher);
        $connection->rollBack();
    }
});
