<?php

use App\Actions\CFB\CalculateElo;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Models\CFB\TeamSeasonAffiliation;
use App\Services\CFB\Elo\EloRebuildService;
use App\Services\CFB\Predictions\CfbEloInputCapture;
use App\Services\CFB\Predictions\CfbPointInTimeElo;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;
use Tests\Support\ObservedCfbGameFixture;

uses(StandaloneEloTestCase::class);

it('does not present a later actual observation as available at an earlier UTC capture', function (bool $afterObservation): void {
    $originalZone = date_default_timezone_get();
    $configuredZone = config('app.timezone');
    config(['app.timezone' => 'America/Chicago']);
    date_default_timezone_set('America/Chicago');
    $this->travelTo(CarbonImmutable::parse('2026-09-01T14:00:00Z'));
    $connection = DB::connection();
    $dispatcher = $connection->getEventDispatcher();
    $sql = [];
    try {
        [$home, $away, $futureAway] = Team::factory()->count(3)->create(['elo_rating' => 1500])->all();
        foreach ([$home, $away, $futureAway] as $team) {
            TeamSeasonAffiliation::create(['team_id' => $team->id, 'season' => 2026,
                'subdivision' => 'FBS', 'conference' => 'Synthetic', 'source' => 'synthetic_clock']);
        }
        $make = function (Team $opponent, string $clock) use ($home): Game {
            $game = Game::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $opponent->id,
                'season' => 2026, 'week' => 1, 'season_type' => 'regular', 'game_date' => '2026-09-01',
                'game_time' => $clock, 'status' => 'STATUS_SCHEDULED', 'home_score' => 0, 'away_score' => 3, 'neutral_site' => false]);

            return ObservedCfbGameFixture::observe($game, '2026-09-01T'.$clock.'Z');
        };
        $prior = $make($away, '10:00:00');
        $prior->update(['status' => 'STATUS_FINAL']);
        app(CalculateElo::class)->execute($prior);
        $target = $make($futureAway, '15:00:00');
        $history = $connection->table('cfb_elo_ratings')->where('team_id', $home->id)->sole();
        $initialization = $connection->table('cfb_elo_season_initializations')->where('team_id', $home->id)->sole();
        $capturedAt = CarbonImmutable::parse($afterObservation ? '2026-09-01T14:30:00Z' : '2026-09-01T13:00:00Z');
        $cutoffAt = CarbonImmutable::parse('2026-09-01T15:00:00Z');
        if ($afterObservation) {
            $this->travelTo($capturedAt);
        }
        $connection->setEventDispatcher(clone $dispatcher);
        $connection->getEventDispatcher()->listen(QueryExecuted::class, function (QueryExecuted $event) use ($connection, &$sql): void {
            if ($event->connection === $connection && (str_contains($event->sql, 'cfb_elo_ratings') || str_contains($event->sql, 'cfb_elo_season_initializations'))) {
                $sql[] = ['sql' => $event->sql, 'bindings' => array_map(fn ($value) => $value instanceof DateTimeInterface
                    ? ['utc' => CarbonImmutable::instance($value)->utc()->toIso8601String(), 'sql_wall' => $value->format('Y-m-d H:i:s')]
                    : $value, $event->bindings)];
            }
        });
        $error = null;
        $result = null;
        try {
            $result = app(CfbEloInputCapture::class)->capture($target, fn ($game, $owner) => app(CfbPointInTimeElo::class)
                ->forTeam((int) $home->id, 2026, $capturedAt, $cutoffAt, owner: $owner));
        } catch (EloAdmissionRefused $caught) {
            $error = $caught;
        }
        fwrite(STDERR, json_encode(['case' => $afterObservation ? 'after_observation' : 'before_observation',
            'actual_now_utc' => now()->utc()->toIso8601String(), 'actual_app_wall' => now()->format('Y-m-d H:i:s'),
            'captured_at_utc' => $capturedAt->toIso8601String(), 'history' => (array) $history,
            'initialization' => (array) $initialization, 'result' => $result,
            'exception' => $error === null ? null : $error::class, 'queries' => $sql], JSON_THROW_ON_ERROR).PHP_EOL);
        if ($afterObservation) {
            expect($error)->toBeNull();
            expect($result['evidence']['history_id'])->toBe($history->id);
            expect($result['evidence']['qualified'])->toBeTrue();
            expect($result['rating'])->toBe((float) $history->elo_rating);
        } elseif ($error === null) {
            expect($result['evidence']['history_id'])->toBeNull();
            expect($result['evidence']['season_initialization_id'])->toBeNull();
            expect($result['evidence']['qualified'])->toBeFalse();
            expect($result['rating'])->toBe(1500.0);
        } else {
            expect($error->reason)->not->toBe('');
        }
    } finally {
        $connection->setEventDispatcher($dispatcher);
        config(['app.timezone' => $configuredZone]);
        $this->travelBack();
        date_default_timezone_set($originalZone);
    }
})->with([false, true]);

function cfbClockReceiptScope($test, Closure $callback): void
{
    $zone = date_default_timezone_get();
    $configured = config('app.timezone');
    config(['app.timezone' => 'America/Chicago']);
    date_default_timezone_set('America/Chicago');
    try {
        $callback();
    } finally {
        $test->travelBack();
        config(['app.timezone' => $configured]);
        date_default_timezone_set($zone);
    }
}

function cfbClockReceiptTeams(int $count = 3): array
{
    $teams = Team::factory()->count($count)->create(['elo_rating' => 1500])->all();
    foreach ($teams as $team) {
        TeamSeasonAffiliation::create(['team_id' => $team->id, 'season' => 2026,
            'subdivision' => 'FBS', 'conference' => 'Synthetic', 'source' => 'synthetic_clock']);
    }

    return $teams;
}

function cfbClockReceiptGame(Team $home, Team $away, string $kickoff, bool $final = false): Game
{
    $instant = CarbonImmutable::parse($kickoff)->utc();
    $game = Game::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
        'season' => 2026, 'week' => 1, 'season_type' => 'regular', 'game_date' => $instant->format('Y-m-d'),
        'game_time' => $instant->format('H:i:s'), 'status' => 'STATUS_SCHEDULED',
        'home_score' => 0, 'away_score' => 3, 'neutral_site' => false]);
    $game = ObservedCfbGameFixture::observe($game, $instant);
    if ($final) {
        $game->update(['status' => 'STATUS_FINAL']);
    }

    return $game->refresh();
}

it('distinguishes both observations in the Chicago fall fold using their actual UTC receipts', function (): void {
    cfbClockReceiptScope($this, function (): void {
        $this->travelTo(CarbonImmutable::parse('2026-11-01T06:30:00Z'));
        [$home, $away, $laterAway, $futureAway] = cfbClockReceiptTeams(4);
        $first = cfbClockReceiptGame($home, $away, '2026-11-01T05:00:00Z', true);
        app(CalculateElo::class)->execute($first);
        $later = cfbClockReceiptGame($home, $laterAway, '2026-11-01T06:45:00Z');
        $this->travelTo(CarbonImmutable::parse('2026-11-01T07:30:00Z'));
        $later->update(['status' => 'STATUS_FINAL']);
        app(CalculateElo::class)->execute($later);
        $rows = DB::table('cfb_elo_ratings')->where('team_id', $home->id)->orderBy('id')->get();
        expect($rows)->toHaveCount(2);
        expect($rows[0]->created_at)->toBe('2026-11-01 01:30:00');
        expect($rows[1]->created_at)->toBe($rows[0]->created_at);
        expect($rows[0]->recorded_at_utc)->toBe('2026-11-01 06:30:00.000000');
        expect($rows[1]->recorded_at_utc)->toBe('2026-11-01 07:30:00.000000');
        $target = cfbClockReceiptGame($home, $futureAway, '2026-11-01T09:00:00Z');
        $capture = fn (string $time) => app(CfbEloInputCapture::class)->capture($target, fn ($game, $owner) => app(CfbPointInTimeElo::class)
            ->forTeam((int) $home->id, 2026, CarbonImmutable::parse($time), CarbonImmutable::parse('2026-11-01T09:00:00Z'), owner: $owner));
        $between = $capture('2026-11-01T07:00:00Z');
        expect($between['evidence']['history_id'])->toBe($rows[0]->id);
        expect($between['rating'])->toBe((float) $rows[0]->elo_rating);
        $this->travelTo(CarbonImmutable::parse('2026-11-01T08:00:00Z'));
        // Changing the application's wall zone cannot reinterpret the explicit UTC receipt.
        config(['app.timezone' => 'Pacific/Auckland']);
        date_default_timezone_set('Pacific/Auckland');
        $after = $capture('2026-11-01T08:00:00Z');
        expect($after['evidence']['history_id'])->toBe($rows[1]->id);
        expect($after['rating'])->toBe((float) $rows[1]->elo_rating);
    });
});

it('refuses changed history or initialization facts that retain their original record time and hash', function (string $table): void {
    cfbClockReceiptScope($this, function () use ($table): void {
        $this->travelTo(CarbonImmutable::parse('2026-09-01T14:00:00Z'));
        [$home, $away, $futureAway] = cfbClockReceiptTeams();
        app(CalculateElo::class)->execute(cfbClockReceiptGame($home, $away, '2026-09-01T10:00:00Z', true));
        $target = cfbClockReceiptGame($home, $futureAway, '2026-09-01T15:00:00Z');
        $row = DB::table($table)->where('team_id', $home->id)->sole();
        $field = $table === 'cfb_elo_ratings' ? 'elo_rating' : 'initial_rating';
        DB::table($table)->where('id', $row->id)->update([$field => (float) $row->{$field} + 100]);
        $changed = DB::table($table)->where('id', $row->id)->sole();
        expect($changed->recorded_at_utc)->toBe($row->recorded_at_utc);
        expect($changed->receipt_hash)->toBe($row->receipt_hash);
        expect(fn () => app(CfbEloInputCapture::class)->capture($target, fn ($game, $owner) => app(CfbPointInTimeElo::class)
            ->forTeam((int) $home->id, 2026, CarbonImmutable::parse('2026-09-01T14:00:00Z'), CarbonImmutable::parse('2026-09-01T15:00:00Z'), owner: $owner)))
            ->toThrow(EloAdmissionRefused::class, 'cfb_receipt_missing_or_changed_requires_review');
    });
})->with(['cfb_elo_ratings', 'cfb_elo_season_initializations']);

it('never manufactures receipt evidence for legacy or null receipt rows during capture', function (bool $legacy): void {
    cfbClockReceiptScope($this, function () use ($legacy): void {
        $this->travelTo(CarbonImmutable::parse('2026-09-01T14:00:00Z'));
        [$home, $away, $futureAway] = cfbClockReceiptTeams();
        app(CalculateElo::class)->execute(cfbClockReceiptGame($home, $away, '2026-09-01T10:00:00Z', true));
        $target = cfbClockReceiptGame($home, $futureAway, '2026-09-01T15:00:00Z');
        foreach (['cfb_elo_ratings', 'cfb_elo_season_initializations'] as $table) {
            DB::table($table)->update(['recorded_at_utc' => null, 'receipt_hash' => null,
                'model_version' => $legacy ? 'cfb-elo-2.0.1' : CalculateElo::MODEL_VERSION]);
        }
        $before = [DB::table('cfb_elo_ratings')->orderBy('id')->get()->all(), DB::table('cfb_elo_season_initializations')->orderBy('id')->get()->all()];
        expect(fn () => app(CfbEloInputCapture::class)->capture($target, fn ($game, $owner) => app(CfbPointInTimeElo::class)
            ->forTeam((int) $home->id, 2026, CarbonImmutable::parse('2026-09-01T14:00:00Z'), CarbonImmutable::parse('2026-09-01T15:00:00Z'), owner: $owner)))
            ->toThrow(EloAdmissionRefused::class);
        expect([DB::table('cfb_elo_ratings')->orderBy('id')->get()->all(), DB::table('cfb_elo_season_initializations')->orderBy('id')->get()->all()])->toEqual($before);
    });
})->with([true, false]);

it('records historical reconstruction only at actual activation time rather than kickoff or candidate creation', function (): void {
    cfbClockReceiptScope($this, function (): void {
        $this->travelTo(CarbonImmutable::parse('2026-11-01T14:00:00Z'));
        [$home, $away, $futureAway] = cfbClockReceiptTeams();
        cfbClockReceiptGame($home, $away, '2026-09-01T10:00:00Z', true);
        $service = app(EloRebuildService::class);
        $candidate = $service->build();
        $this->travelTo(CarbonImmutable::parse('2026-11-01T16:00:00Z'));
        $service->activate($candidate['id']);
        $history = DB::table('cfb_elo_ratings')->where('team_id', $home->id)->sole();
        expect($history->recorded_at_utc)->toBe('2026-11-01 16:00:00.000000');
        $target = cfbClockReceiptGame($home, $futureAway, '2026-11-01T18:00:00Z');
        $capture = fn (string $time) => app(CfbEloInputCapture::class)->capture($target, fn ($game, $owner) => app(CfbPointInTimeElo::class)
            ->forTeam((int) $home->id, 2026, CarbonImmutable::parse($time), CarbonImmutable::parse('2026-11-01T18:00:00Z'), owner: $owner));
        $beforePublication = $capture('2026-11-01T15:00:00Z');
        expect($beforePublication['evidence']['history_id'])->toBeNull();
        expect($beforePublication['evidence']['qualified'])->toBeFalse();
        $this->travelTo(CarbonImmutable::parse('2026-11-01T16:30:00Z'));
        $after = $capture('2026-11-01T16:30:00Z');
        expect($after['evidence']['history_id'])->toBe($history->id);
        expect($after['evidence']['observed_at'])->toBe('2026-11-01T16:00:00.000000Z');
        expect($after['evidence']['rebuilt_at'])->toBe('2026-11-01T16:00:00.000000Z');
    });
});
