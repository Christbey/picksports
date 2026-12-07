<?php

use App\Jobs\ESPN\CFB\FetchGameDetails;
use App\Models\CFB\Game;
use App\Models\CFB\GameDataCheck;
use App\Models\CFB\Play;
use App\Models\CFB\Player;
use App\Models\CFB\PlayerStat;
use App\Models\CFB\Team;
use App\Models\CFB\TeamStat;
use App\Services\CFB\Data\CfbDataReadiness;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../../../Support/CfbAssessmentFixtures.php';

/** Synthetic current accepted receipts exercise selection, never a provider or producer. */
function cfbSelectionGame(string $date, bool $accepted = true, array $changes = []): Game
{
    $home = test()->home;
    $away = test()->away;
    $game = Game::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
        'espn_event_id' => (string) fake()->unique()->numberBetween(400000000, 499999999),
        'game_date' => $date, 'status' => 'STATUS_FINAL', 'season' => 2026, 'home_score' => 24, 'away_score' => 17, ...$changes]);
    PlayerStat::factory()->create(['game_id' => $game->id, 'team_id' => $home->id, 'player_id' => test()->player->id]);
    TeamStat::factory()->create(['game_id' => $game->id, 'team_id' => $home->id, 'team_type' => 'home']);
    TeamStat::factory()->create(['game_id' => $game->id, 'team_id' => $away->id, 'team_type' => 'away']);
    Play::factory()->create(['game_id' => $game->id, 'possession_team_id' => $home->id]);
    if ($accepted) {
        foreach (['boxscore', 'plays'] as $component) {
            cfbObservedAcceptedFixture(['game_id' => $game->id, 'component' => $component,
                'source_hash' => hash('sha256', 'synthetic-selection-'.$game->id.'-'.$component),
                'validator_version' => '3', 'state' => 'complete', 'discrepancies' => [], 'evidence' => [],
                'source_path' => 'synthetic-selection.json', 'accepted_at' => now()]);
        }
    }

    return $game;
}

function cfbQueuedSelectionIds(): array
{
    return Queue::pushed(FetchGameDetails::class)->map(fn (FetchGameDetails $job) => $job->uniqueId())->all();
}

beforeEach(function (): void {
    $this->travelTo('2026-12-07 12:00:00');
    Http::preventStrayRequests();
    Queue::fake();
    $this->home = Team::factory()->create();
    $this->away = Team::factory()->create();
    $this->player = Player::factory()->create(['team_id' => $this->home->id, 'espn_id' => 'synthetic-selection-player', 'full_name' => 'Synthetic Selection Player']);
});

afterEach(function (): void {
    $this->travelBack();
});

it('selects an older final whose accepted live context is stale despite all cohorts existing', function (): void {
    $game = cfbSelectionGame('2026-12-02', changes: ['status' => 'STATUS_IN_PROGRESS', 'home_score' => 0, 'away_score' => 0]);
    $game->update(['status' => 'STATUS_FINAL', 'home_score' => 24, 'away_score' => 17]);
    expect(GameDataCheck::whereNotNull('accepted_at')->count())->toBe(2)
        ->and(app(CfbDataReadiness::class)->acceptedCheck($game->fresh(), 'plays'))->toBeNull();
    $this->artisan('espn:sync-cfb-game-details', ['--lookback-days' => 7, '--days-forward' => 0, '--limit' => 1])->assertSuccessful();
    expect(cfbQueuedSelectionIds())->toBe([$game->espn_event_id]);
    Http::assertNothingSent();
});

it('skips healthy games before applying the existing positive budget to a later pending game', function (): void {
    $healthy = cfbSelectionGame('2026-12-01');
    $pending = cfbSelectionGame('2026-12-02', false);
    cfbSelectionGame('2026-12-03', false);
    expect(app(CfbDataReadiness::class)->forGame($healthy)['ready'])->toBeTrue();
    $this->artisan('espn:sync-cfb-game-details', ['--limit' => 1])->assertSuccessful();
    expect(cfbQueuedSelectionIds())->toBe([$pending->espn_event_id]);
});

it('selects a newer unaccepted source rather than trusting a historical accepted check', function (): void {
    $game = cfbSelectionGame('2026-12-02');
    cfbObservedAcceptedFixture(['game_id' => $game->id, 'component' => 'plays', 'source_hash' => hash('sha256', 'newer-partial'),
        'validator_version' => '3', 'state' => 'partial', 'discrepancies' => ['incomplete'], 'evidence' => [], 'source_path' => 'synthetic-newer.json']);
    expect(app(CfbDataReadiness::class)->acceptedCheck($game->fresh(), 'plays'))->toBeNull();
    $this->artisan('espn:sync-cfb-game-details')->assertSuccessful();
    expect(cfbQueuedSelectionIds())->toBe([$game->espn_event_id]);
});

it('retains recent-final correction and missing-cohort eligibility', function (): void {
    cfbSelectionGame('2026-12-02');
    $recent = cfbSelectionGame('2026-12-06');
    $missing = cfbSelectionGame('2026-12-03');
    PlayerStat::where('game_id', $missing->id)->delete();
    $this->artisan('espn:sync-cfb-game-details')->assertSuccessful();
    expect(cfbQueuedSelectionIds())->toBe([$missing->espn_event_id, $recent->espn_event_id]);
});

it('preserves date bounds and stable newest-first ordering within the same dispatch budget', function (): void {
    cfbSelectionGame('2026-11-28', false);
    cfbSelectionGame('2026-12-09', false);
    $old = cfbSelectionGame('2026-12-03', false);
    $first = cfbSelectionGame('2026-12-04', false);
    $second = cfbSelectionGame('2026-12-04', false);
    $this->artisan('espn:sync-cfb-game-details', ['--lookback-days' => 7, '--days-forward' => 0, '--latest' => true, '--limit' => 2])->assertSuccessful();
    expect(cfbQueuedSelectionIds())->toBe([$second->espn_event_id, $first->espn_event_id])->not->toContain($old->espn_event_id);
});

it('preserves explicit refresh and unlimited dispatch semantics', function (int $limit): void {
    $healthy = cfbSelectionGame('2026-12-01');
    $pending = cfbSelectionGame('2026-12-02', false);
    $this->artisan('espn:sync-cfb-game-details', ['--refresh-existing' => true, '--limit' => $limit])->assertSuccessful();
    expect(cfbQueuedSelectionIds())->toBe($limit === 0 ? [$healthy->espn_event_id, $pending->espn_event_id] : [$healthy->espn_event_id]);
})->with([0, 1]);

it('leaves the explicit event path outside sweep readiness and window filtering', function (): void {
    $game = cfbSelectionGame('2026-11-01');
    $this->artisan('espn:sync-cfb-game-details', ['eventId' => $game->espn_event_id, '--lookback-days' => 1, '--limit' => 1])->assertSuccessful();
    expect(cfbQueuedSelectionIds())->toBe([$game->espn_event_id]);
});

it('iterates past a healthy hundred-row page without extra dispatches or selection writes', function (): void {
    for ($i = 0; $i < 100; $i++) {
        cfbSelectionGame('2026-12-01');
    }
    $pending = cfbSelectionGame('2026-12-02', false);
    $writes = [];
    $pages = [];
    DB::listen(function ($query) use (&$writes, &$pages): void {
        if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql)) {
            $writes[] = $query->sql;
        }
        if (str_contains($query->sql, 'player_stats_exists') && str_contains($query->sql, 'team_stats_exists')) {
            $pages[] = $query->sql;
        }
    });
    $this->artisan('espn:sync-cfb-game-details', ['--limit' => 1])->assertSuccessful();
    expect(cfbQueuedSelectionIds())->toBe([$pending->espn_event_id])->and($writes)->toBe([])->and($pages)->toHaveCount(2);
    foreach ($pages as $sql) {
        expect(strtolower($sql))->toContain('limit 100');
    }
    Http::assertNothingSent();
});
