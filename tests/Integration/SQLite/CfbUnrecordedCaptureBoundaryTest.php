<?php

use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Models\CFB\TeamSeasonAffiliation;
use App\Services\CFB\Predictions\CfbEloInputCapture;
use App\Services\CFB\Predictions\CfbPointInTimeElo;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;
use Tests\Support\ObservedCfbGameFixture;

uses(StandaloneEloTestCase::class);

it('distinguishes unrecorded earlier finals from a supported unrated owned preview', function (bool $earlierFinal): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-02T00:00:00Z'));
    [$home, $priorAway, $targetAway] = Team::factory()->count(3)->create(['elo_rating' => 1500])->all();
    foreach ([$home, $priorAway, $targetAway] as $team) {
        TeamSeasonAffiliation::create(['team_id' => $team->id, 'season' => 2026, 'subdivision' => 'FBS',
            'conference' => 'Synthetic', 'source' => 'synthetic_capture_predecessor']);
    }
    $make = function (Team $away, string $date, int $week) use ($home): Game {
        $game = Game::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
            'season' => 2026, 'season_type' => 'regular', 'week' => $week, 'game_date' => $date,
            'game_time' => '12:00:00', 'status' => 'STATUS_SCHEDULED', 'home_score' => 0, 'away_score' => 3,
            'neutral_site' => false]);

        return ObservedCfbGameFixture::observe($game, $date.'T12:00:00Z');
    };
    $prior = $make($priorAway, '2026-09-01', 1);
    if ($earlierFinal) {
        $prior->update(['status' => 'STATUS_FINAL']);
    }
    $target = $make($targetAway, '2026-09-03', 2);
    $snapshot = fn () => collect(['cfb_games', 'cfb_teams', 'cfb_elo_ratings', 'cfb_elo_season_initializations'])
        ->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()])->all();
    $before = $snapshot();
    $result = null;
    $error = null;
    $hits = 0;
    try {
        $result = app(CfbEloInputCapture::class)->capture($target, function ($game, $owner) use ($home, &$hits) {
            $hits++;

            return app(CfbPointInTimeElo::class)->forTeam((int) $home->id, 2026,
                CarbonImmutable::now('UTC'), CarbonImmutable::parse('2026-09-03T12:00:00Z'), owner: $owner);
        });
    } catch (EloAdmissionRefused $caught) {
        $error = $caught;
    }
    $after = $snapshot();
    fwrite(STDERR, json_encode(['case' => $earlierFinal ? 'unapplied_predecessor' : 'supported_unrated_preview',
        'callback_hits' => $hits, 'result' => $result, 'exception' => $error?->reason,
        'before' => $before, 'after' => $after, 'depth' => DB::transactionLevel(),
        'physical_transaction' => DB::connection()->getPdo()->inTransaction()], JSON_THROW_ON_ERROR).PHP_EOL);
    if ($earlierFinal) {
        expect($error)->toBeInstanceOf(EloAdmissionRefused::class)->and($hits)->toBe(0);
    } else {
        expect($error)->toBeNull()->and($hits)->toBe(1)->and($result['evidence']['qualified'])->toBeFalse()
            ->and($result['rating'])->toBe(1500.0);
    }
    expect($after)->toBe($before)->and(DB::transactionLevel())->toBe(0)
        ->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
})->with([true, false]);
