<?php

use App\Models\CBB\Game;
use App\Models\CBB\Prediction;
use App\Models\CBB\Team;
use App\Models\LegacyPredictionGradeRevision;
use App\Models\PredictionEvaluation;
use App\Models\SportEvent;
use App\Models\SportEventResult;
use App\Services\CBB\ReviewedScoreReconciliation;
use App\Services\Predictions\CanonicalPayloadHasher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

uses()->group('cbb');

beforeEach(function () {
    Queue::fake();
    DB::table('sport_elo_writer_gates')->where('sport', 'cbb')->update(['mode' => 'active', 'generation' => 4]);
    $targets = [
        2853 => ['401804962', 2049, 1.5, 127.2, 1.39],
        997 => ['401822973', 2068, -10.5, 116.5, -5.84],
        5320 => ['401851489', 2186, 0.6, 126.9, 0.08],
        5409 => ['401851558', 2285, 6.2, 116.3, 4.86],
    ];
    $espn = [89 => 2229, 171 => 2393, 157 => 269, 315 => 41, 184 => 93, 316 => 82, 16 => 2, 174 => 344];
    $rows = file(base_path('tests/Fixtures/CBB/reviewed-score-elo.csv'), FILE_IGNORE_NEW_LINES);
    array_shift($rows);
    $created = [];
    foreach ($rows as $offset => $line) {
        [$id,$type,$h,$a,$hs,$as,$hr,$hc,$ar,$ac] = explode(',', $line);
        foreach ([$h, $a] as $team) {
            if (! isset($created[$team])) {
                $created[$team] = Team::factory()->create(['id' => $team, 'espn_id' => $espn[$team] ?? (90000 + $team)]);
            }
        }
        $date = now()->parse('2026-03-05')->addDays($offset)->toDateString();
        Game::factory()->create(['id' => $id, 'season' => 2026, 'season_type' => $type, 'game_date' => $date,
            'home_team_id' => $h, 'away_team_id' => $a, 'home_score' => $hs, 'away_score' => $as, 'neutral_site' => null,
            'status' => 'STATUS_FINAL', 'espn_event_id' => $targets[$id][0] ?? (900000 + $id)]);
        foreach ([[$h, $hr, $hc], [$a, $ar, $ac]] as [$team,$rating,$change]) {
            DB::table('cbb_elo_ratings')->insert(['team_id' => $team, 'game_id' => $id, 'elo_rating' => $rating, 'elo_change' => $change, 'season' => 2026, 'date' => $date]);
        }
        if (isset($targets[$id])) {
            [,$pid,$margin,$total,$spread] = $targets[$id];
            Prediction::factory()->create(['id' => $pid, 'game_id' => $id, 'vegas_spread' => $spread, 'predicted_spread' => $margin,
                'predicted_total' => $total, 'win_probability' => 0.6, 'confidence_score' => 60, 'graded_at' => now(),
                'winner_correct' => $pid === 2285, 'actual_spread' => $hs - $as, 'actual_total' => $hs + $as,
                'spread_error' => abs($hs - $as - $margin), 'total_error' => abs($hs + $as - $total)]);
        }
    }
    $hasher = app(CanonicalPayloadHasher::class);
    foreach ([97, 157, 315] as $team) {
        $fields = ['sport' => 'cbb', 'entity_type' => 'team', 'entity_id' => $team, 'season' => 2027, 'calculation_version' => 'test',
            'configuration_hash' => str_repeat('a', 64), 'kind' => 'baseline_admission', 'baseline_kind' => 'reviewed_legacy_current',
            'rating_before' => '1500.0000', 'rating_after' => '1500.0000', 'prior_rating' => null, 'regression_factor' => null,
            'prior_effect_id' => null, 'source_history_table' => null, 'source_history_id' => null, 'source_fingerprint' => $hasher->hash([]),
            'evidence' => [], 'review_reference' => 'fixture'];
        DB::table('sport_elo_season_initializations')->insert(['receipt_hash' => $hasher->hash($fields), 'evidence' => '[]', 'observed_at' => now(), 'recorded_at' => now()] + $fields);
    }
    $this->service = app(ReviewedScoreReconciliation::class);
});

it('previews without writes and commits the four corrections once with protected Elo and grades', function () {
    $protected = fn () => collect(['cbb_teams', 'cbb_elo_ratings', 'sport_elo_season_initializations'])->map(fn ($table) => DB::table($table)->orderBy('id')->get()->toJson())->all();
    $before = $protected();
    DB::enableQueryLog();
    $this->artisan('cbb:reconcile-reviewed-scores --dry-run')->assertSuccessful();
    $plan = $this->service->run();
    expect(collect(DB::getQueryLog())->pluck('query')->filter(fn ($q) => preg_match('/^\s*(insert|update|delete|replace)/i', $q)))->toBeEmpty();
    DB::disableQueryLog();
    expect($plan['closing'])->toBe([97 => [1469, 1468], 157 => [1372, 1373], 315 => [1747, 1746]])
        ->and($plan['trace'][997]['projected']['home_change'])->toBe(11.6)
        ->and($plan['trace'][997]['projected']['away_change'])->toBe(-11.6);
    $this->artisan('cbb:reconcile-reviewed-scores --apply --review=test --fingerprint='.$plan['fingerprint'])->assertSuccessful();
    foreach ([[2853, 67, 73, 7.5, 12.8], [997, 68, 62, 16.5, 13.5], [5320, 79, 92, 13.6, 44.1], [5409, 79, 61, 11.8, 23.7]] as [$id,$h,$a,$spread,$total]) {
        $game = Game::findOrFail($id);
        $p = Prediction::whereGameId($id)->sole();
        expect([$game->home_score, $game->away_score])->toBe([$h, $a])
            ->and(array_sum(array_column($game->home_linescores, 'displayValue')))->toBe($h)
            ->and([$p->ats_pick_edge, $p->ats_pick_result, $p->ats_pick_side])->toBe([null, null, null])
            ->and($p->winner_correct)->toBe($id === 5409)
            ->and([(float) $p->spread_error, (float) $p->total_error])->toBe([$spread, $total]);
    }
    expect($this->service->run($plan['fingerprint'], 'test')['status'])->toBe('already_applied')
        ->and($protected())->toBe($before)->and(LegacyPredictionGradeRevision::count())->toBe(8)
        ->and(PredictionEvaluation::count())->toBe(4)->and(DB::table('cbb_score_corrections')->count())->toBe(4);
    Queue::assertNothingPushed();
});

it('refuses drift before writing any part of the batch', function ($table, $id, $changes) {
    $hash = $this->service->run()['fingerprint'];
    DB::table($table)->where('id', $id)->update($changes);
    expect(fn () => $this->service->run($hash, 'review'))->toThrow(DomainException::class);
    expect(DB::table('cbb_score_corrections')->count())->toBe(0);
})->with([
    ['cbb_games', 997, ['home_score' => 67]],
    ['cbb_predictions', 2049, ['winner_correct' => true]],
    ['cbb_predictions', 2186, ['ats_pick_side' => 'away']],
    ['cbb_games', 5624, ['home_score' => 60]],
    ['cbb_predictions', 2285, ['confidence_score' => 61]],
]);

it('rolls back the first three corrections and receipts if the last grade fails', function () {
    $plan = $this->service->run();
    Prediction::updating(fn (Prediction $prediction) => $prediction->id !== 2285);
    expect(fn () => $this->service->run($plan['fingerprint'], 'review'))->toThrow(DomainException::class, 'Grade verification failed');
    expect(Game::find(997)->home_score)->toBe(66)->and(DB::table('cbb_score_corrections')->count())->toBe(0)
        ->and(DB::table('cbb_elo_reconciliations')->count())->toBe(0)->and(LegacyPredictionGradeRevision::count())->toBe(0);
});

it('supersedes linked official results without overwriting the original', function () {
    $event = SportEvent::factory()->create(['sport' => 'cbb', 'season' => 2026, 'status' => 'STATUS_FINAL']);
    Game::whereKey(997)->update(['sport_event_id' => $event->id]);
    $old = SportEventResult::factory()->create(['sport_event_id' => $event->id, 'home_score' => 66, 'away_score' => 62]);
    $this->service->run($this->service->run()['fingerprint'], 'test');
    $current = $event->results()->latest('revision')->first();
    expect($current->home_score)->toBe(68)->and($current->supersedes_sport_event_result_id)->toBe($old->id)
        ->and($old->fresh()->home_score)->toBe(66);
});

it('requires explicit review and intact baseline receipts', function () {
    $this->artisan('cbb:reconcile-reviewed-scores --apply')->assertExitCode(2);
    $this->artisan('cbb:reconcile-reviewed-scores --apply --dry-run --review=test --fingerprint=abc')->assertExitCode(2);
    $plan = $this->service->run();
    DB::table('sport_elo_season_initializations')->where('entity_id', 157)->update(['rating_after' => 1501]);
    expect(fn () => $this->service->run($plan['fingerprint'], 'test'))->toThrow(DomainException::class, 'Invalid 2027 baseline');
});

it('rejects a missing opponent history row', function () {
    DB::table('cbb_elo_ratings')->where('game_id', 5538)->where('team_id', 97)->delete();
    expect(fn () => $this->service->run())->toThrow(DomainException::class, 'Incomplete game or Elo pair');
});

it('requires the managed gate and rejects a generation change after preview', function () {
    $hash = $this->service->run()['fingerprint'];
    $gate = DB::table('sport_elo_writer_gates')->where('sport', 'cbb');
    $gate->update(['generation' => 5]);
    expect(fn () => $this->service->run($hash, 'test'))->toThrow(DomainException::class, 'Stale fingerprint');
    $gate->update(['mode' => 'disabled']);
    expect(fn () => $this->service->run())->toThrow(DomainException::class, 'must remain active');
});
