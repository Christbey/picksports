<?php

use App\Actions\CFB\CalculateElo;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\EloRating;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Models\CFB\TeamSeasonAffiliation;
use App\Services\CFB\Elo\EloRebuildService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\StandaloneEloTestCase;
use Tests\Support\ObservedCfbGameFixture;

uses(StandaloneEloTestCase::class);

function recovery139Rows(): array
{
    $rows = [];
    foreach (['cfb_teams', 'cfb_elo_ratings', 'cfb_elo_season_initializations', 'cfb_elo_rebuilds'] as $table) {
        $rows[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    return $rows;
}

it('preserves the active CFB lineage on a recovery history save veto and retains successful recovery', function (bool $cancel): void {
    Http::preventStrayRequests();
    Queue::fake();
    $home = Team::factory()->create(['elo_rating' => 1500]);
    $away = Team::factory()->create(['elo_rating' => 1500]);
    foreach ([$home, $away] as $team) {
        TeamSeasonAffiliation::create(['team_id' => $team->id, 'season' => 2026,
            'subdivision' => 'FBS', 'conference' => 'Test', 'source' => 'synthetic_recovery_control']);
    }
    $attributes = ['home_team_id' => $home->id, 'away_team_id' => $away->id, 'season' => 2026,
        'season_type' => 'regular', 'week' => 1, 'game_time' => '12:00:00', 'neutral_site' => false,
        'status' => 'STATUS_SCHEDULED', 'home_score' => 0, 'away_score' => 3];
    $first = ObservedCfbGameFixture::observe(Game::factory()->create([...$attributes, 'game_date' => '2026-09-01']), '2026-09-01T12:00:00Z');
    $first->update(['status' => 'STATUS_FINAL']);
    (new CalculateElo)->execute($first);
    $second = ObservedCfbGameFixture::observe(Game::factory()->create([...$attributes, 'game_date' => '2026-09-08']), '2026-09-08T12:00:00Z');
    $second->update(['status' => 'STATUS_FINAL']);
    $service = app(EloRebuildService::class);
    $candidate = $service->build();
    $before = recovery139Rows();
    $original = Model::getEventDispatcher();
    Model::setEventDispatcher(clone $original);
    $hits = 0;
    $refusal = null;
    try {
        if ($cancel) {
            EloRating::creating(function () use (&$hits): bool {
                $hits++;

                return false;
            });
        }
        try {
            $result = $service->activate($candidate['id']);
        } catch (EloAdmissionRefused $exception) {
            $refusal = $exception->reason;
        }
    } finally {
        Model::setEventDispatcher($original);
    }
    $after = recovery139Rows();
    fwrite(STDERR, 'CFB_RECOVERY_CONTROL '.json_encode(['cancel' => $cancel, 'hits' => $hits,
        'refusal' => $refusal, 'before' => $before, 'after' => $after], JSON_THROW_ON_ERROR).PHP_EOL);
    if ($cancel) {
        expect($hits)->toBeGreaterThan(0);
        expect($refusal)->toBe('legacy_persistence_refused');
        expect($after)->toBe($before);
    } else {
        expect($refusal)->toBeNull();
        expect($result['status'])->toBe('active');
        expect(EloRating::count())->toBe(4);
        expect(DB::table('cfb_elo_ratings')->whereNull('active_slot')->count())->toBe(2);
    }
})->with([true, false]);
