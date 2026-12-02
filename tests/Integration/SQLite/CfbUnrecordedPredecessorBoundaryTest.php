<?php

use App\Actions\CFB\CalculateElo;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Models\CFB\TeamSeasonAffiliation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;
use Tests\Support\ObservedCfbGameFixture;

uses(StandaloneEloTestCase::class);

it('requires an earlier eligible unrecorded participant result before a later forward write', function (bool $laterFirst): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-03T00:00:00Z'));
    [$home, $firstAway, $laterAway] = Team::factory()->count(3)->create(['elo_rating' => 1500])->all();
    foreach ([$home, $firstAway, $laterAway] as $team) {
        TeamSeasonAffiliation::create(['team_id' => $team->id, 'season' => 2026, 'subdivision' => 'FBS',
            'conference' => 'Synthetic', 'source' => 'synthetic_predecessor_control']);
    }
    $make = function (Team $away, string $date, int $week) use ($home): Game {
        $game = Game::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
            'season' => 2026, 'season_type' => 'regular', 'week' => $week, 'game_date' => $date,
            'game_time' => '12:00:00', 'status' => 'STATUS_SCHEDULED', 'home_score' => 0, 'away_score' => 3,
            'neutral_site' => false]);
        $game = ObservedCfbGameFixture::observe($game, $date.'T12:00:00Z');
        $game->update(['status' => 'STATUS_FINAL']);

        return $game->refresh();
    };
    $earlier = $make($firstAway, '2026-09-01', 1);
    $later = $make($laterAway, '2026-09-02', 2);
    $snapshot = fn () => collect(['cfb_teams', 'cfb_elo_ratings', 'cfb_elo_season_initializations'])
        ->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()])->all();
    $before = $snapshot();
    $error = null;
    $result = null;
    try {
        $result = app(CalculateElo::class)->execute($laterFirst ? $later : $earlier);
    } catch (EloAdmissionRefused $caught) {
        $error = $caught;
    }
    $after = $snapshot();
    fwrite(STDERR, json_encode(['case' => $laterFirst ? 'later_before_unrecorded_predecessor' : 'earliest_supported_forward_write',
        'earlier_id' => $earlier->id, 'later_id' => $later->id, 'before' => $before, 'after' => $after,
        'result' => $result, 'exception' => $error?->reason, 'depth' => DB::transactionLevel(),
        'physical_transaction' => DB::connection()->getPdo()->inTransaction()], JSON_THROW_ON_ERROR).PHP_EOL);
    if ($laterFirst) {
        expect($error)->toBeInstanceOf(EloAdmissionRefused::class)->and($after)->toBe($before);
    } else {
        expect($error)->toBeNull()->and($result['skipped'])->toBeFalse()
            ->and(DB::table('cfb_elo_ratings')->where('game_id', $earlier->id)->count())->toBe(2);
        $next = app(CalculateElo::class)->execute($later);
        fwrite(STDERR, json_encode(['case' => 'supported_earliest_then_later', 'result' => $next, 'rows' => $snapshot(),
            'depth' => DB::transactionLevel(), 'physical_transaction' => DB::connection()->getPdo()->inTransaction()], JSON_THROW_ON_ERROR).PHP_EOL);
        expect($next['skipped'])->toBeFalse()
            ->and(DB::table('cfb_elo_ratings')->count())->toBe(4)
            ->and(DB::table('cfb_elo_ratings')->where('game_id', $later->id)->count())->toBe(2);
    }
    expect(DB::transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
})->with([true, false]);
