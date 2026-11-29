<?php

use App\Actions\NFL\CalculateElo;
use App\Exceptions\EloAdmissionRefused;
use App\Models\NFL\EloRating;
use App\Models\NFL\Game;
use App\Models\NFL\Team;
use App\Models\SportEloApplicationEffect;
use App\Models\SportEloEntityHead;
use App\Models\SportEloWriterGate;
use App\Services\Sports\Elo\EloBaselineAdmission;
use App\Services\Sports\Elo\EloSportRegistry;
use App\Services\Sports\Elo\EloWriteTargetIdentity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\StandaloneEloTestCase;
use Tests\Support\EloClockFixture;

uses(StandaloneEloTestCase::class);

beforeEach(function (): void {
    $this->assertContains(DB::connection()->getDriverName(), ['sqlite', 'mysql']);
    EloClockFixture::prepare();
    Http::preventStrayRequests();
});

function managedPersistenceFixture(): array
{
    config(['elo_integrity.enabled' => true]);
    $home = Team::factory()->create(['elo_rating' => 1500]);
    $away = Team::factory()->create(['elo_rating' => 1500]);
    $definition = app(EloSportRegistry::class)->resolve('nfl', 'team');
    SportEloWriterGate::whereKey('nfl')->update([
        'mode' => 'admitting', 'protocol_version' => 1,
        'calculation_version' => $definition['version'], 'configuration_hash' => $definition['configuration_hash'],
        'drain_reference' => 'synthetic-managed-persistence', 'drain_verified_at' => now()->subMinute(),
    ]);
    $admission = app(EloBaselineAdmission::class);
    $ids = [$home->id, $away->id];
    $plan = $admission->inspect('nfl', 2026, 'team', $ids);
    $admission->apply('nfl', 2026, 'team', $ids, $plan['fingerprint'], 'synthetic-initial-baseline');
    config(['elo_integrity.write_target_fingerprints.nfl' => app(EloWriteTargetIdentity::class)->describe(DB::connection())['fingerprint']]);
    SportEloWriterGate::whereKey('nfl')->update(['mode' => 'active']);
    $game = Game::factory()->create([
        'home_team_id' => $home->id, 'away_team_id' => $away->id, 'season' => 2026,
        'season_type' => 2, 'game_date' => '2026-09-13', 'game_time' => '12:00:00',
        'neutral_site' => false, 'status' => 'STATUS_FINAL', 'home_score' => 0, 'away_score' => 3,
    ]);

    return [$home, $away, $game];
}

function managedPersistenceRows(): array
{
    $rows = [];
    foreach (['nfl_teams', 'nfl_elo_ratings', 'sport_elo_season_initializations', 'sport_elo_applications', 'sport_elo_application_effects', 'sport_elo_entity_heads'] as $table) {
        $rows[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    return $rows;
}

it('refuses a canceled managed write without acknowledging or retaining a partial Elo effect', function (string $fault): void {
    [$home, $away, $game] = managedPersistenceFixture();
    [$model, $event] = match ($fault) {
        'history' => [EloRating::class, 'creating'],
        'effect' => [SportEloApplicationEffect::class, 'creating'],
        'team' => [Team::class, 'updating'],
        'head' => [SportEloEntityHead::class, 'updating'],
    };
    $dispatcher = $model::getEventDispatcher();
    $model::setEventDispatcher(clone $dispatcher);
    $hits = 0;
    $model::{$event}(function () use (&$hits): bool {
        $hits++;

        return false;
    });
    $before = managedPersistenceRows();
    $caught = null;
    $result = null;
    try {
        try {
            $result = (new CalculateElo)->execute($game);
        } catch (Throwable $error) {
            $caught = $error;
        }
    } finally {
        $model::setEventDispatcher($dispatcher);
    }
    $after = managedPersistenceRows();
    fwrite(STDERR, json_encode(['fault' => $fault, 'callback_hits' => $hits, 'returned_result' => $result,
        'exception_class' => $caught === null ? null : get_class($caught),
        'exception_file' => $caught?->getFile(), 'exception_line' => $caught?->getLine(),
        'exception_message' => $caught === null ? null : substr($caught->getMessage(), 0, 512),
    ], JSON_THROW_ON_ERROR)."\n");
    expect($hits)->toBeGreaterThan(0);
    expect($caught)->toBeInstanceOf(EloAdmissionRefused::class)->and($after)->toBe($before);
})->with(['history', 'effect', 'team', 'head']);

it('publishes a complete managed effect when ordinary persistence is admitted', function (): void {
    [$home, $away, $game] = managedPersistenceFixture();
    expect((new CalculateElo)->execute($game)['skipped'])->toBeFalse()
        ->and(EloRating::where('game_id', $game->id)->count())->toBe(2)
        ->and(SportEloApplicationEffect::count())->toBe(2)
        ->and(SportEloEntityHead::where('last_game_id', $game->id)->count())->toBe(2)
        ->and($home->fresh()->elo_rating)->toBeLessThan(1500)
        ->and($away->fresh()->elo_rating)->toBeGreaterThan(1500);
});

it('unwinds a callback leaked savepoint before returning a managed refusal', function (): void {
    [, , $game] = managedPersistenceFixture();
    $dispatcher = SportEloEntityHead::getEventDispatcher();
    SportEloEntityHead::setEventDispatcher(clone $dispatcher);
    $hits = 0;
    SportEloEntityHead::updating(function () use (&$hits): void {
        if ($hits++ === 0) {
            DB::beginTransaction();
        }
    });
    $before = managedPersistenceRows();
    $caught = null;
    $result = null;
    try {
        $result = (new CalculateElo)->execute($game);
    } catch (Throwable $error) {
        $caught = $error;
    } finally {
        SportEloEntityHead::setEventDispatcher($dispatcher);
    }
    fwrite(STDERR, json_encode(['fault' => 'leaked_savepoint', 'hits' => $hits, 'returned_result' => $result,
        'exception_class' => $caught === null ? null : get_class($caught),
        'transaction_level' => DB::transactionLevel(), 'pdo_in_transaction' => DB::connection()->getPdo()->inTransaction(),
    ], JSON_THROW_ON_ERROR)."\n");
    expect($hits)->toBeGreaterThan(0)->and($caught)->toBeInstanceOf(EloAdmissionRefused::class);
    expect(DB::transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
    expect(managedPersistenceRows())->toBe($before);
});

it('refuses a later callback oversized receipt before materializing its JSON postimage', function (): void {
    [, , $game] = managedPersistenceFixture();
    $connection = DB::connection();
    $dispatcher = SportEloEntityHead::getEventDispatcher();
    SportEloEntityHead::setEventDispatcher(clone $dispatcher);
    $corrupted = false;
    $bodyReads = [];
    $connection->listen(function ($event) use (&$corrupted, &$bodyReads, $connection): void {
        if (! $corrupted || $event->connection !== $connection
            || preg_match('/\Aselect\b.*\bfrom\s+["`]?sport_elo_applications\b/i', $event->sql) !== 1) {
            return;
        }
        $withoutLengths = preg_replace('/(?:length|octet_length)\(\s*(?:cast\(\s*)?["`]?source_snapshot["`]?(?:\s+as\s+blob\))?\s*\)/i', '0', $event->sql);
        if (str_contains($withoutLengths, '*') || str_contains($withoutLengths, 'source_snapshot')) {
            $bodyReads[] = $event->sql;
        }
    });
    SportEloEntityHead::updating(function () use (&$corrupted, $game): void {
        if (! $corrupted) {
            DB::table('sport_elo_applications')->where('game_id', $game->id)->update([
                'source_snapshot' => json_encode(['unexpected' => str_repeat('x', 2 * 1024 * 1024 + 1)], JSON_THROW_ON_ERROR),
            ]);
            $corrupted = true;
        }
    });
    $before = managedPersistenceRows();
    $caught = null;
    $result = null;
    try {
        $result = (new CalculateElo)->execute($game);
    } catch (Throwable $error) {
        $caught = $error;
    } finally {
        SportEloEntityHead::setEventDispatcher($dispatcher);
    }
    fwrite(STDERR, json_encode(['fault' => 'later_oversized_receipt', 'callback_executed' => $corrupted, 'returned_result' => $result,
        'exception_class' => $caught === null ? null : get_class($caught), 'postimage_body_queries' => $bodyReads,
    ], JSON_THROW_ON_ERROR)."\n");
    expect($corrupted)->toBeTrue()->and($caught)->toBeInstanceOf(EloAdmissionRefused::class)->and($bodyReads)->toBe([]);
    expect(managedPersistenceRows())->toBe($before);
});
