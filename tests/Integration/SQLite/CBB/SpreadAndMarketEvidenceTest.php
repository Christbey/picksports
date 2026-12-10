<?php

use App\Actions\CBB\GenerateCanonicalPrediction;
use App\Actions\CBB\GeneratePrediction;
use App\Models\CBB\Game;
use App\Models\CBB\Team;
use App\Models\GameOddsSnapshot;
use App\Models\SportEvent;
use App\Models\SportEventResult;
use App\Models\User;
use App\Services\CBB\CbbScoreMarginRatings;
use App\Services\CBB\Predictions\CbbCalculationReleaseRegistrar;
use App\Services\CBB\Predictions\CbbPregameMarketSnapshot;
use App\Services\OddsApi\GameOddsSnapshotRecorder;
use App\Services\Predictions\CalculationReleaseManager;
use App\Services\Predictions\CanonicalPredictionEvaluator;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

beforeEach(function (): void {
    $this->travelTo('2026-11-05 12:00:00');
    $this->home = Team::factory()->create(['school' => 'Arkansas', 'mascot' => 'Razorbacks', 'elo_rating' => 1500]);
    $this->away = Team::factory()->create(['school' => 'Arkansas-Pine Bluff', 'mascot' => 'Golden Lions', 'elo_rating' => 1500]);
    $this->event = SportEvent::factory()->create(['sport' => 'cbb', 'season' => 2027, 'season_type' => '2', 'starts_at' => now()->addDay(), 'neutral_site' => true]);
    $tip = $this->event->starts_at->utc();
    $this->game = Game::factory()->create(['sport_event_id' => $this->event->id, 'home_team_id' => $this->home->id,
        'away_team_id' => $this->away->id, 'season' => 2027, 'season_type' => 2, 'status' => 'STATUS_SCHEDULED',
        'game_date' => $tip->toDateString(), 'game_time' => $tip->toTimeString(), 'neutral_site' => true, 'odds_data' => null, 'odds_updated_at' => null]);
});

function cbbMarketPayload(bool $total = true): array
{
    return ['home_team' => 'Arkansas Razorbacks', 'away_team' => 'Arkansas-Pine Bluff Golden Lions', 'bookmakers' => [
        ['key' => 'testbook', 'title' => 'Test Book', 'markets' => array_values(array_filter([
            ['key' => 'spreads', 'outcomes' => [
                ['name' => 'Arkansas-Pine Bluff Golden Lions', 'point' => 5.5, 'price' => -105],
                ['name' => 'Arkansas Razorbacks', 'point' => -5.5, 'price' => -115],
            ]],
            $total ? ['key' => 'totals', 'outcomes' => [['name' => 'Over', 'point' => 200, 'price' => -110], ['name' => 'Under', 'point' => 200, 'price' => -110]]] : null,
        ]))],
    ]];
}

function cbbRecordMarket(Game $game, SportEvent $event, bool $total = true): GameOddsSnapshot
{
    return app(GameOddsSnapshotRecorder::class)->record('cbb', $game,
        ['id' => 'odds-cbb-test', 'commence_time' => $event->starts_at->toIso8601String()], cbbMarketPayload($total));
}

function cbbMarginFinal(Team $home, Team $away, int $margin, string $date = '2026-03-01', int $season = 2026): Game
{
    return Game::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
        'season' => $season, 'season_type' => 2, 'game_date' => $date, 'neutral_site' => true,
        'status' => 'STATUS_FINAL', 'home_score' => 100 + $margin, 'away_score' => 100]);
}

it('never matches a home school substring against the visiting school spread', function (): void {
    $this->game->update(['odds_data' => cbbMarketPayload(), 'odds_updated_at' => now()]);
    $first = app(GeneratePrediction::class)->preview($this->game->fresh());
    $data = cbbMarketPayload();
    $data['bookmakers'][0]['markets'][0]['outcomes'] = array_reverse($data['bookmakers'][0]['markets'][0]['outcomes']);
    $this->game->update(['odds_data' => $data]);
    $second = app(GeneratePrediction::class)->preview($this->game->fresh());
    expect($first['_snapshot']['features']['vegas_spread'])->toBe(-5.5)
        ->and($first['predicted_spread'])->toBe($second['predicted_spread']);
});

it('uses opponent-adjusted score history without requiring box scores or overwriting prior releases', function (): void {
    $middle = Team::factory()->create();
    cbbMarginFinal($this->home, $middle, 20);
    cbbMarginFinal($middle, $this->away, 30);
    cbbMarginFinal($this->home, $this->away, 50);
    $old = app(GeneratePrediction::class)->preview($this->game->fresh());
    config(['cbb.prediction.score_margin.enabled' => true]);
    $new = app(GeneratePrediction::class)->preview($this->game->fresh());
    expect($new['predicted_spread'])->toBe(35.0)
        ->and($new['model_version'])->toBe('cbb-score-margin-v1')
        ->and(data_get($new, 'model_metadata.score_margin_rating.source_games'))->toBe(3)
        ->and($old['model_version'])->toBe('cbb-season-v2')
        ->and($old['predicted_spread'])->toBe(0.0);
});

it('excludes target-day and future scores and reports missing team history explicitly', function (): void {
    cbbMarginFinal($this->home, $this->away, 80, '2026-11-06', 2027);
    cbbMarginFinal($this->home, $this->away, 90, '2026-11-07', 2027);
    $rating = app(CbbScoreMarginRatings::class)->forGame($this->game);
    expect($rating['available'])->toBeFalse()->and($rating['source_games'])->toBe(0)
        ->and($rating['reason'])->toBe('missing_team_score_history');
});

it('captures quote ids prices and independent spread coverage before tipoff', function (): void {
    $snapshot = cbbRecordMarket($this->game, $this->event, false);
    $market = app(CbbPregameMarketSnapshot::class)->capture($this->game, now()->toImmutable(), $this->event->starts_at->toImmutable());
    expect($market['available'])->toBeTrue()->and($market['game_odds_snapshot_id'])->toBe($snapshot->id)
        ->and($market['market_coverage'])->toMatchArray(['spread' => true, 'total' => false])
        ->and($market['consensus']['spread']['line'])->toBe(-5.5)
        ->and($market['consensus']['spread']['price'])->toBe(-115)
        ->and($market['consensus']['spread']['opposite_quote']['line'])->toBe(5.5)
        ->and($market['consensus']['total'])->toBeNull();
});

it('freezes market evidence in the new release and grades ATS and totals without mutable odds', function (): void {
    cbbMarginFinal($this->home, $this->away, 40);
    $snapshot = cbbRecordMarket($this->game, $this->event);
    app(CbbCalculationReleaseRegistrar::class)->register('1.2.1', effectiveAt: now()->subMinute()->toImmutable());
    $prediction = app(GenerateCanonicalPrediction::class)->execute($this->game->fresh());
    $input = $prediction->calculationRun->inputSnapshot;
    expect(data_get($input->inputs, 'pregame_market.game_odds_snapshot_id'))->toBe($snapshot->id)
        ->and(data_get($input->inputs, 'established_model.model_version'))->toBe('cbb-score-margin-v1')
        ->and(data_get($input->inputs, 'established_model.evidence.features.vegas_spread'))->toBe(-5.5);
    $this->travelTo($this->event->starts_at->addHour());
    $this->game->update(['odds_data' => [], 'odds_updated_at' => now()]);
    $result = SportEventResult::factory()->create(['sport_event_id' => $this->event->id, 'metadata' => ['home_team_id' => $this->home->id, 'away_team_id' => $this->away->id], 'home_score' => 90, 'away_score' => 70]);
    $evaluation = app(CanonicalPredictionEvaluator::class)->evaluate($prediction, $result);
    expect($evaluation->scoring_version)->toBe('canonical-cbb-market-v2')
        ->and(data_get($evaluation->market_comparison, 'pregame_market.spread.selection'))->toBe('home')
        ->and(data_get($evaluation->market_comparison, 'pregame_market.spread.selection_price'))->toBe(-115)
        ->and(data_get($evaluation->market_comparison, 'pregame_market.spread.result'))->toBe('win')
        ->and(data_get($evaluation->market_comparison, 'pregame_market.total.selection'))->toBe('under')
        ->and(data_get($evaluation->market_comparison, 'pregame_market.total.result'))->toBe('win')
        ->and($input->fresh()->inputs)->toBe($input->inputs);
    expect(app(CanonicalPredictionEvaluator::class)->evaluate($prediction, $result)->id)->toBe($evaluation->id);
    config(['prediction_lifecycle.canonical_reads.cbb' => true, 'subscriptions.enforce_tiers' => false]);
    Sanctum::actingAs(User::factory()->create());
    $this->getJson('/api/v2/sports/cbb/predictions/'.$prediction->public_id)->assertSuccessful()
        ->assertJsonPath('data.ats_pick_result', 'win')
        ->assertJsonPath('data.total_pick_result', 'win')
        ->assertJsonPath('data.pregame_market.consensus.spread.line', -5.5)
        ->assertJsonPath('data.market_evaluation.status', 'tracking_only');

});

it('removes the high total boost in the new CBB release while preserving the forecast inputs', function (): void {
    config(['cbb.prediction.total_calibration.high_total_slope' => 0.8]);
    cbbMarginFinal($this->home, $this->away, 20);
    cbbRecordMarket($this->game, $this->event);
    $registrar = app(CbbCalculationReleaseRegistrar::class);
    $incumbent = $registrar->register('1.5.0', effectiveAt: now()->subMinute()->toImmutable());
    $generator = app(GenerateCanonicalPrediction::class);
    $before = $generator->execute($this->game->fresh());
    $originalInputs = $before->calculationRun->inputSnapshot->inputs;

    app(CalculationReleaseManager::class)->retire($incumbent);
    $registrar->register('1.6.0');
    $after = $generator->execute($this->game->fresh());
    $newInputs = $after->calculationRun->inputSnapshot->inputs;
    $oldTotal = data_get($originalInputs, 'established_model.model_metadata.total_model');
    $newTotal = data_get($newInputs, 'established_model.model_metadata.total_model');
    $expected = round($oldTotal['post_epa_total'] + $oldTotal['total_base_adjustment'] + $oldTotal['tournament_adjustment'], 1);

    expect($oldTotal['high_total_boost'])->toBeGreaterThan(0)
        ->and($after->publication_state)->toBe('published')
        ->and($after->model_version)->toBe('1.6.0')
        ->and((float) $newTotal['high_total_boost'])->toBe(0.0)
        ->and($newTotal['post_epa_total'])->toBe($oldTotal['post_epa_total'])
        ->and((float) $after->markets()->where('market_type', 'total')->firstOrFail()->projected_line)->toBe($expected)
        ->and((float) $before->markets()->where('market_type', 'total')->firstOrFail()->projected_line)->toBeGreaterThan($expected)
        ->and(data_get($newInputs, 'established_model.outputs.predicted_spread'))->toBe(data_get($originalInputs, 'established_model.outputs.predicted_spread'))
        ->and(data_get($newInputs, 'established_model.outputs.win_probability'))->toBe(data_get($originalInputs, 'established_model.outputs.win_probability'))
        ->and($newInputs['pregame_market'])->toBe($originalInputs['pregame_market'])
        ->and($before->calculationRun->inputSnapshot->fresh()->inputs)->toBe($originalInputs);
});

it('recovers only archived quotes actually known before an older forecast without rewriting its input', function (): void {
    $snapshot = cbbRecordMarket($this->game, $this->event);
    app(CbbCalculationReleaseRegistrar::class)->register('1.1.0', effectiveAt: now()->subMinute()->toImmutable());
    $prediction = app(GenerateCanonicalPrediction::class)->execute($this->game->fresh());
    $input = $prediction->calculationRun->inputSnapshot;
    $legacyInputs = $input->inputs;
    unset($legacyInputs['pregame_market']);
    DB::table('event_input_snapshots')->where('id', $input->id)->update(['inputs' => json_encode($legacyInputs)]);
    $prediction->unsetRelation('calculationRun');
    $this->travelTo($this->event->starts_at->addHour());
    $result = SportEventResult::factory()->create(['sport_event_id' => $this->event->id, 'metadata' => ['home_team_id' => $this->home->id, 'away_team_id' => $this->away->id], 'home_score' => 90, 'away_score' => 70]);
    $evaluation = app(CanonicalPredictionEvaluator::class)->evaluate($prediction, $result);
    expect(data_get($evaluation->market_comparison, 'pregame_market.evidence_origin'))->toBe('archived_quotes_known_at_forecast')
        ->and(data_get($evaluation->market_comparison, 'pregame_market.game_odds_snapshot_id'))->toBe($snapshot->id)
        ->and(data_get($evaluation->market_comparison, 'pregame_market.spread.market_home_line'))->toBe(-5.5)
        ->and($input->fresh()->inputs)->toBe($legacyInputs);
});

it('rejects late-ingested backdated quotes and quotes for another kickoff', function (): void {
    $asOf = now()->toImmutable();
    $this->travel(10)->minutes();
    $snapshot = cbbRecordMarket($this->game, $this->event);
    DB::table('game_odds_snapshots')->where('id', $snapshot->id)->update(['captured_at' => $asOf]);
    DB::table('market_quotes')->where('game_odds_snapshot_id', $snapshot->id)->update(['captured_at' => $asOf]);
    $market = app(CbbPregameMarketSnapshot::class)->capture($this->game, $asOf, $this->event->starts_at->toImmutable());
    expect($market['available'])->toBeFalse();
    $market = app(CbbPregameMarketSnapshot::class)->capture($this->game, now()->toImmutable(), $this->event->starts_at->addDay()->toImmutable());
    expect($market['available'])->toBeFalse();
});

it('keeps large score-history favorites evaluable without perfect-certainty probabilities', function (): void {
    cbbMarginFinal($this->home, $this->away, 100);
    config(['cbb.prediction.score_margin.enabled' => true]);
    $preview = app(GeneratePrediction::class)->preview($this->game->fresh());
    expect($preview['predicted_spread'])->toBe(70.0)
        ->and($preview['win_probability'])->toBe(0.999);
});

it('grades pushes and leaves an absent total ungraded', function (): void {
    cbbMarginFinal($this->home, $this->away, 40);
    $payload = cbbMarketPayload(false);
    $payload['bookmakers'][0]['markets'][0]['outcomes'][0]['point'] = 6;
    $payload['bookmakers'][0]['markets'][0]['outcomes'][1]['point'] = -6;
    app(GameOddsSnapshotRecorder::class)->record('cbb', $this->game,
        ['id' => 'push-odds', 'commence_time' => $this->event->starts_at->toIso8601String()], $payload);
    app(CbbCalculationReleaseRegistrar::class)->register('1.2.1', effectiveAt: now()->subMinute()->toImmutable());
    $prediction = app(GenerateCanonicalPrediction::class)->execute($this->game->fresh());
    $this->travelTo($this->event->starts_at->addHour());
    $result = SportEventResult::factory()->create(['sport_event_id' => $this->event->id, 'metadata' => ['home_team_id' => $this->home->id, 'away_team_id' => $this->away->id], 'home_score' => 86, 'away_score' => 80]);
    $evaluation = app(CanonicalPredictionEvaluator::class)->evaluate($prediction, $result);
    expect(data_get($evaluation->market_comparison, 'pregame_market.spread.result'))->toBe('push')
        ->and(data_get($evaluation->market_comparison, 'pregame_market.total.result'))->toBeNull();
});

it('updates prior score strength gradually from completed current-season games only', function (): void {
    cbbMarginFinal($this->home, $this->away, 100);
    cbbMarginFinal($this->home, $this->away, 20, '2026-11-04', 2027);
    cbbMarginFinal($this->home, $this->away, 100, '2026-11-07', 2027);
    $rating = app(CbbScoreMarginRatings::class)->forGame($this->game);
    expect(round($rating['home_margin'], 1))->toBe(60.0)
        ->and($rating['source_games'])->toBe(2)
        ->and($rating['home']['current_games'])->toBe(1)
        ->and($rating['away']['prior_games'])->toBe(1);
});

it('persists a fresh confirmation of an unchanged CBB market after thirty minutes', function (): void {
    $first = cbbRecordMarket($this->game, $this->event);
    $this->travel(31)->minutes();
    $second = cbbRecordMarket($this->game, $this->event);
    expect($second->id)->not->toBe($first->id);
    $market = app(CbbPregameMarketSnapshot::class)->capture($this->game, now()->toImmutable(), $this->event->starts_at->toImmutable());
    expect($market['game_odds_snapshot_id'])->toBe($second->id)->and($market['available'])->toBeTrue();
});

it('normalizes score-rating evidence before JSON hashing and SQL persistence', function (): void {
    $middle = Team::factory()->create();
    cbbMarginFinal($this->home, $middle, 7);
    cbbMarginFinal($middle, $this->away, 11);
    cbbMarginFinal($this->home, $this->away, 19);
    $ratings = app(CbbScoreMarginRatings::class)->forGame($this->game);
    foreach ([$ratings['home']['rating'], $ratings['away']['rating'], $ratings['home_margin']] as $value) {
        expect($value)->toBe(round($value, 6));
    }
    app(CbbCalculationReleaseRegistrar::class)->register('1.2.1', effectiveAt: now()->subMinute()->toImmutable());
    $prediction = app(GenerateCanonicalPrediction::class)->execute($this->game->fresh());
    expect($prediction->publication_state)->toBe('published')
        ->and(data_get($prediction->output_metadata, 'model_metadata.score_margin_rating.home_margin'))->toBe($ratings['home_margin']);
});

it('grades historical CBB markets independently of stored boundary probabilities', function (float $probability): void {
    cbbRecordMarket($this->game, $this->event);
    $preview = app(GeneratePrediction::class)->preview($this->game->fresh());
    $preview['win_probability'] = $probability;
    $this->mock(GeneratePrediction::class)->shouldReceive('preview')->once()->andReturn($preview);
    app(CbbCalculationReleaseRegistrar::class)->register('1.1.0', effectiveAt: now()->subMinute()->toImmutable());
    $prediction = app(GenerateCanonicalPrediction::class)->execute($this->game->fresh());
    $this->travelTo($this->event->starts_at->addHour());
    $result = SportEventResult::factory()->create(['sport_event_id' => $this->event->id, 'metadata' => ['home_team_id' => $this->home->id, 'away_team_id' => $this->away->id], 'home_score' => 90, 'away_score' => 70]);
    $evaluation = app(CanonicalPredictionEvaluator::class)->evaluate($prediction, $result);
    expect($evaluation->errors['log_loss'])->toBeNull()
        ->and($evaluation->errors['probability_metric_status'])->toBe('boundary_probability_log_loss_unavailable')
        ->and(data_get($evaluation->market_comparison, 'pregame_market.spread.result'))->toBe('loss')
        ->and(data_get($evaluation->market_comparison, 'pregame_market.total.result'))->toBe('win')
        ->and((float) $prediction->markets->first(fn ($market) => $market->market_type === 'moneyline' && $market->selection === 'home')->probability)->toBe($probability);
})->with([0.0, 1.0]);

it('uses archived regular season labels while excluding preseason scores', function (string $seasonType): void {
    cbbMarginFinal($this->home, $this->away, 40)->update(['season_type' => $seasonType]);
    cbbMarginFinal($this->home, $this->away, 100)->update(['season_type' => 'Preseason']);
    $rating = app(CbbScoreMarginRatings::class)->forGame($this->game);
    expect($rating['source_games'])->toBe(1)
        ->and($rating['prior_season_games'])->toBe(1)
        ->and($rating['home_margin'])->toBe(28.0);
})->with(['Regular Season', 'regular_season', 'regular', '2', '3', 'Postseason', 'Post Season']);

function cbbPeerHistory(int $pairs = 8): void
{
    for ($index = 0; $index < $pairs; $index++) {
        $home = Team::factory()->create(['division' => 'NCAA Division I', 'conference' => 'Test D1']);
        $away = Team::factory()->create(['division' => 'NCAA Basketball', 'conference' => 'Non-NCAA Division I']);
        cbbMarginFinal($home, $away, 40)->update(['season_type' => 'Regular Season']);
    }
}

it('learns missing-team priors from supported prior-season peer groups without assuming unknown classifications', function (): void {
    cbbPeerHistory();
    $this->home->update(['division' => 'NCAA Basketball', 'conference' => 'NCAA Division I']);
    $this->away->update(['division' => 'Non-NCAA Division I', 'conference' => null]);
    $service = app(CbbScoreMarginRatings::class);
    expect($service->forGame($this->game)['available'])->toBeFalse();
    config(['cbb.prediction.score_margin.peer_prior.enabled' => true]);
    $rating = $service->forGame($this->game);
    expect($rating['available'])->toBeTrue()
        ->and($rating['home_margin'])->toBe(40.0)
        ->and($rating['home']['prior_games'])->toBe(0)
        ->and($rating['home']['prior_source'])->toBe('peer_group')
        ->and($rating['home']['peer_group'])->toBe('division_i')
        ->and($rating['away']['peer_group'])->toBe('non_division_i')
        ->and($rating['peer_prior']['groups']['non_division_i'])->toMatchArray(['rating' => -20.0, 'teams' => 8]);
    $unknown = Team::factory()->create(['division' => null, 'conference' => null]);
    $target = clone $this->game;
    $target->away_team_id = $unknown->id;
    $missing = $service->forGame($target);
    expect($missing['available'])->toBeFalse()->and($missing['away']['prior_source'])->toBe('none');
});

it('retains between-group strength when regressing known teams and freezes the new release configuration', function (): void {
    cbbPeerHistory(7);
    $this->home->update(['division' => 'NCAA Division I', 'conference' => 'Test D1']);
    $this->away->update(['division' => 'NCAA Division II', 'conference' => 'Non-NCAA Division I']);
    cbbMarginFinal($this->home, $this->away, 40);
    app(CbbCalculationReleaseRegistrar::class)->register('1.3.0', effectiveAt: now()->subMinute()->toImmutable());
    $prediction = app(GenerateCanonicalPrediction::class)->execute($this->game->fresh());
    $inputs = $prediction->calculationRun->inputSnapshot->inputs;
    expect($prediction->model_version)->toBe('1.3.0')
        ->and(data_get($inputs, 'established_model.model_version'))->toBe('cbb-score-margin-v2')
        ->and((float) data_get($inputs, 'established_model.outputs.predicted_spread'))->toBe(40.0)
        ->and(data_get($inputs, 'established_model.model_metadata.score_margin_rating.home.prior_source'))->toBe('team_score_history')
        ->and(data_get($inputs, 'established_model.model_metadata.score_margin_rating.peer_prior.enabled'))->toBeTrue();
});

it('does not invent a peer prior from an insufficient pool or target-day outcomes', function (): void {
    cbbPeerHistory(7);
    $this->home->update(['division' => 'NCAA Division I']);
    $this->away->update(['division' => 'NCAA Division III', 'conference' => 'Non-NCAA Division I']);
    cbbMarginFinal($this->home, $this->away, 100, '2026-11-06', 2027);
    config(['cbb.prediction.score_margin.peer_prior.enabled' => true]);
    $rating = app(CbbScoreMarginRatings::class)->forGame($this->game);
    expect($rating['available'])->toBeFalse()->and($rating['peer_prior']['groups'])->toBe([])
        ->and($rating['current_season_games'])->toBe(0);
});

function cbbColdStartHistory(Team $anchor): void
{
    $anchor->update(['division' => 'NCAA Division I', 'conference' => 'Test D1']);
    for ($index = 0; $index < 8; $index++) {
        $opponent = Team::factory()->create(['division' => 'NCAA Division II', 'conference' => 'Non-NCAA Division I']);
        cbbMarginFinal($anchor, $opponent, 40);
    }
}

it('uses a supported sparse-history prior for unclassified newcomers without assigning a division', function (): void {
    cbbColdStartHistory($this->home);
    $this->away->update(['division' => null, 'conference' => null]);
    config(['cbb.prediction.score_margin.peer_prior.enabled' => true]);
    $service = app(CbbScoreMarginRatings::class);
    expect($service->forGame($this->game)['available'])->toBeFalse();
    config(['cbb.prediction.score_margin.cold_start_prior.enabled' => true]);
    $rating = $service->forGame($this->game);
    expect($rating['available'])->toBeTrue()->and($rating['version'])->toBe('score-margin-v3')
        ->and($rating['home_margin'])->toBe(34.0)
        ->and($rating['away'])->toMatchArray(['rating' => -20.0, 'prior_games' => 0, 'prior_source' => 'sparse_history_peer', 'peer_group' => null])
        ->and($rating['cold_start_prior'])->toMatchArray(['teams' => 8, 'minimum_teams' => 8, 'history_games_below' => 8, 'rating' => -20.0])
        ->and($this->away->fresh()->division)->toBeNull()
        ->and($this->away->fresh()->conference)->toBeNull();
});

it('retains an unavailable cold-start rating when its historical pool is too small', function (): void {
    cbbColdStartHistory($this->home);
    $this->away->update(['division' => null, 'conference' => null]);
    config(['cbb.prediction.score_margin.peer_prior.enabled' => true,
        'cbb.prediction.score_margin.cold_start_prior.enabled' => true,
        'cbb.prediction.score_margin.peer_prior.minimum_teams' => 9]);
    $rating = app(CbbScoreMarginRatings::class)->forGame($this->game);
    expect($rating['available'])->toBeFalse()->and($rating['away']['prior_source'])->toBe('none')
        ->and($rating['cold_start_prior']['rating'])->toBeNull()->and($rating['cold_start_prior']['teams'])->toBe(8);
});

it('preserves supported division priors and existing score history when cold-start support is enabled', function (bool $withHistory): void {
    cbbColdStartHistory($this->home);
    $this->away->update(['division' => $withHistory ? null : 'NCAA Division II', 'conference' => $withHistory ? null : 'Non-NCAA Division I']);
    if ($withHistory) {
        cbbMarginFinal($this->home, $this->away, 40);
    }
    config(['cbb.prediction.score_margin.peer_prior.enabled' => true]);
    $service = app(CbbScoreMarginRatings::class);
    $old = $service->forGame($this->game);
    config(['cbb.prediction.score_margin.cold_start_prior.enabled' => true]);
    $new = $service->forGame($this->game);
    expect($new['home_margin'])->toBe($old['home_margin'])
        ->and($new['away']['prior_source'])->toBe($withHistory ? 'team_score_history' : 'peer_group');
})->with([true, false]);

it('does not substitute a sparse prior for an explicitly classified but unsupported division', function (): void {
    cbbColdStartHistory($this->home);
    $this->away->update(['division' => 'NCAA Division I', 'conference' => 'Test D1']);
    config(['cbb.prediction.score_margin.peer_prior.enabled' => true, 'cbb.prediction.score_margin.cold_start_prior.enabled' => true]);
    $rating = app(CbbScoreMarginRatings::class)->forGame($this->game);
    expect($rating['available'])->toBeFalse()->and($rating['cold_start_prior']['rating'])->toBe(-20.0)
        ->and($rating['away']['prior_source'])->toBe('none');
});

it('learns cold-start support only from prior-season games before the cutoff', function (): void {
    cbbColdStartHistory($this->home);
    $this->away->update(['division' => null, 'conference' => null]);
    cbbMarginFinal($this->home, $this->away, 100, '2026-11-06', 2026);
    cbbMarginFinal($this->home, $this->away, 100, '2026-11-07', 2027);
    cbbMarginFinal($this->home, $this->away, 20, '2026-11-04', 2027);
    config(['cbb.prediction.score_margin.peer_prior.enabled' => true, 'cbb.prediction.score_margin.cold_start_prior.enabled' => true]);
    $rating = app(CbbScoreMarginRatings::class)->forGame($this->game);
    expect($rating['cold_start_prior'])->toMatchArray(['rating' => -20.0, 'teams' => 8])
        ->and($rating['away']['prior_games'])->toBe(0)->and($rating['away']['current_games'])->toBe(1)
        ->and($rating['source_games'])->toBe(9)->and(round($rating['home_margin'], 1))->toBe(31.2);
});

it('freezes cold-start provenance and pregame quote evidence under release 1.4.0', function (): void {
    cbbColdStartHistory($this->home);
    $this->away->update(['division' => null, 'conference' => null]);
    $quote = cbbRecordMarket($this->game, $this->event);
    app(CbbCalculationReleaseRegistrar::class)->register('1.4.0', effectiveAt: now()->subMinute()->toImmutable());
    $prediction = app(GenerateCanonicalPrediction::class)->execute($this->game->fresh());
    $inputs = $prediction->calculationRun->inputSnapshot->inputs;
    expect($prediction->publication_state)->toBe('published')->and($prediction->model_version)->toBe('1.4.0')
        ->and(data_get($inputs, 'established_model.model_version'))->toBe('cbb-score-margin-v3')
        ->and((float) data_get($inputs, 'established_model.outputs.predicted_spread'))->toBe(29.7)
        ->and(data_get($inputs, 'established_model.model_metadata.score_margin_rating.away.prior_source'))->toBe('sparse_history_peer')
        ->and(data_get($inputs, 'pregame_market.game_odds_snapshot_id'))->toBe($quote->id)
        ->and(data_get($inputs, 'pregame_market.consensus.spread.line'))->toBe(-5.5);
});
