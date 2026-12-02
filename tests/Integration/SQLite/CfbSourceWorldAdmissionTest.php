<?php

use App\Actions\CFB\CalculateElo;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Models\CFB\TeamSeasonAffiliation;
use App\Services\CFB\Predictions\CfbEloInputCapture;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;
use Tests\Support\ObservedCfbGameFixture;

uses(StandaloneEloTestCase::class);

function sourceWorldTeams(): array
{
    $teams = Team::factory()->count(4)->create(['elo_rating' => 1500])->all();
    foreach ($teams as $team) {
        TeamSeasonAffiliation::create(['team_id' => $team->id, 'season' => 2026,
            'subdivision' => 'FBS', 'conference' => 'Synthetic', 'source' => 'synthetic_source_world']);
    }

    return $teams;
}

function sourceWorldGame(Team $home, Team $away, string $day, bool $final = true): Game
{
    $game = Game::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
        'season' => 2026, 'season_type' => 'regular', 'week' => 1,
        'game_date' => $day, 'game_time' => '12:00:00', 'status' => 'STATUS_SCHEDULED',
        'home_score' => 0, 'away_score' => 3, 'neutral_site' => false]);
    $game = ObservedCfbGameFixture::observe($game, $day.'T12:00:00Z');
    if ($final) {
        $game->update(['status' => 'STATUS_FINAL']);
    }

    return $game->refresh();
}

function sourceWorldRatings(): array
{
    $rows = [];
    foreach (['cfb_teams', 'cfb_elo_ratings', 'cfb_elo_season_initializations', 'cfb_elo_rebuilds'] as $table) {
        $rows[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    return $rows;
}

it('refuses corrected affiliation anywhere in active opponent ancestry before capture or extension', function (bool $capture): void {
    [$a, $b, $c, $d] = sourceWorldTeams();
    $calculator = app(CalculateElo::class);
    $calculator->execute(sourceWorldGame($b, $c, '2026-09-01'));
    $calculator->execute(sourceWorldGame($a, $b, '2026-09-08'));
    $target = sourceWorldGame($a, $d, '2026-09-15', ! $capture);
    TeamSeasonAffiliation::where('team_id', $c->id)->where('season', 2026)->update(['subdivision' => 'FCS']);
    $before = sourceWorldRatings();
    $called = false;
    $operation = $capture
        ? fn () => app(CfbEloInputCapture::class)->capture($target, function () use (&$called): void {
            $called = true;
        })
        : fn () => $calculator->execute($target);
    expect($operation)->toThrow(EloAdmissionRefused::class, 'cfb_ancestor_affiliation_changed_requires_reviewed_rebuild');
    expect($called)->toBeFalse();
    expect(sourceWorldRatings())->toBe($before);
})->with([true, false]);

it('refuses a newly received unrecorded earlier final before capture or extension', function (bool $capture): void {
    [$a, $b, $c, $d] = sourceWorldTeams();
    $calculator = app(CalculateElo::class);
    $calculator->execute(sourceWorldGame($a, $b, '2026-09-08'));
    sourceWorldGame($b, $c, '2026-09-01');
    $target = sourceWorldGame($a, $d, '2026-09-15', ! $capture);
    $before = sourceWorldRatings();
    $called = false;
    $operation = $capture
        ? fn () => app(CfbEloInputCapture::class)->capture($target, function () use (&$called): void {
            $called = true;
        })
        : fn () => $calculator->execute($target);
    expect($operation)->toThrow(EloAdmissionRefused::class, 'cfb_unrecorded_ancestor_requires_reviewed_rebuild');
    expect($called)->toBeFalse();
    expect(sourceWorldRatings())->toBe($before);
})->with([true, false]);

it('retains unchanged source eligibility for a no-write capture and a complete forward extension', function (): void {
    [$a, $b, $c, $d] = sourceWorldTeams();
    $calculator = app(CalculateElo::class);
    expect($calculator->execute(sourceWorldGame($a, $b, '2026-09-01'))['skipped'])->toBeFalse();
    $target = sourceWorldGame($a, $d, '2026-09-08', false);
    $before = sourceWorldRatings();
    $calls = 0;
    $proof = app(CfbEloInputCapture::class)->capture($target, function ($locked, $owner) use (&$calls, $target): array {
        $calls++;
        expect($locked->id)->toBe($target->id);

        return app(CfbEloInputCapture::class)->metadata($owner);
    });
    expect($calls)->toBe(1);
    expect($proof['game_id'])->toBe($target->id);
    expect(sourceWorldRatings())->toBe($before);
    $target->update(['status' => 'STATUS_FINAL']);
    expect($calculator->execute($target)['skipped'])->toBeFalse();
    expect(DB::table('cfb_elo_ratings')->where('active_slot', 1)->count())->toBe(4);
    $complete = sourceWorldRatings();
    expect($calculator->execute($target)['skipped'])->toBeTrue();
    expect(sourceWorldRatings())->toBe($complete);
});
