<?php

use App\Http\Resources\Api\V2\CanonicalSportPredictionResource;
use App\Http\Resources\Api\V2\SportPredictionResource;
use App\Models\CanonicalPrediction;
use App\Models\CBB\Game as FieldGatingCbbGame;
use App\Models\CBB\Prediction as FieldGatingCbbPrediction;
use App\Models\CBB\Team as FieldGatingCbbTeam;
use App\Models\CFB\Game as FieldGatingCfbGame;
use App\Models\CFB\Prediction as FieldGatingCfbPrediction;
use App\Models\CFB\Team as FieldGatingCfbTeam;
use App\Models\MLB\Game as FieldGatingMlbGame;
use App\Models\MLB\Prediction as FieldGatingMlbPrediction;
use App\Models\MLB\Team as FieldGatingMlbTeam;
use App\Models\NBA\Game as FieldGatingNbaGame;
use App\Models\NBA\Prediction as FieldGatingNbaPrediction;
use App\Models\NBA\Team as FieldGatingNbaTeam;
use App\Models\NFL\Game as FieldGatingNflGame;
use App\Models\NFL\Prediction as FieldGatingNflPrediction;
use App\Models\NFL\Team as FieldGatingNflTeam;
use App\Models\PredictionMarket;
use App\Models\SportEvent;
use App\Models\SubscriptionTier;
use App\Models\User;
use App\Models\WCBB\Game as FieldGatingWcbbGame;
use App\Models\WCBB\Prediction as FieldGatingWcbbPrediction;
use App\Models\WCBB\Team as FieldGatingWcbbTeam;
use App\Models\WNBA\Game as FieldGatingWnbaGame;
use App\Models\WNBA\Prediction as FieldGatingWnbaPrediction;
use App\Models\WNBA\Team as FieldGatingWnbaTeam;
use App\Services\Admin\TierPermissionSyncService;
use App\Services\Api\V2\CanonicalPredictionPresentationData;
use App\Services\Api\V2\PredictionPayloadFieldAccess;
use App\Services\Api\V2\SportContextResolver;
use App\Services\Api\V2\SportPredictionPresentationData;
use App\Support\PredictionDataPermissions;
use App\Support\PredictionFieldAccess;
use App\Support\SubscriptionTierCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\CanonicalReadFixture;

dataset('v2PredictionFieldGatingSports', [
    'nba' => ['nba', FieldGatingNbaTeam::class, FieldGatingNbaGame::class, FieldGatingNbaPrediction::class],
    'nfl' => ['nfl', FieldGatingNflTeam::class, FieldGatingNflGame::class, FieldGatingNflPrediction::class],
    'mlb' => ['mlb', FieldGatingMlbTeam::class, FieldGatingMlbGame::class, FieldGatingMlbPrediction::class],
    'cbb' => ['cbb', FieldGatingCbbTeam::class, FieldGatingCbbGame::class, FieldGatingCbbPrediction::class],
    'cfb' => ['cfb', FieldGatingCfbTeam::class, FieldGatingCfbGame::class, FieldGatingCfbPrediction::class],
    'wcbb' => ['wcbb', FieldGatingWcbbTeam::class, FieldGatingWcbbGame::class, FieldGatingWcbbPrediction::class],
    'wnba' => ['wnba', FieldGatingWnbaTeam::class, FieldGatingWnbaGame::class, FieldGatingWnbaPrediction::class],
]);

it('omits narrative, ai analysis, betting value, and raw model internals from default v2 prediction payloads', function (
    string $slug,
    string $teamModel,
    string $gameModel,
    string $predictionModel,
) {
    v2PredictionFieldGatingActingAsBypassUser();

    [$game, $prediction] = v2PredictionFieldGatingCreateGamePrediction($teamModel, $gameModel, $predictionModel);

    foreach ([
        "/api/v2/sports/{$slug}/predictions?season=2026",
        "/api/v2/sports/{$slug}/predictions/{$prediction->id}",
        "/api/v2/sports/{$slug}/games/{$game->id}/prediction",
    ] as $uri) {
        $payload = $this->getJson($uri)
            ->assertOk()
            ->json();

        v2PredictionFieldGatingAssertNoSensitivePredictionKeys($payload);
    }
})->with('v2PredictionFieldGatingSports');

function v2PredictionFieldGatingActingAsBypassUser(): User
{
    $user = User::factory()->create();

    config()->set('subscriptions.enforce_tiers', true);
    config()->set('subscriptions.tier_bypass_user_ids', [$user->id]);

    Sanctum::actingAs($user);

    return $user;
}

/**
 * @return array{0: Model, 1: Model}
 */
function v2PredictionFieldGatingCreateGamePrediction(
    string $teamModel,
    string $gameModel,
    string $predictionModel,
): array {
    $homeTeam = $teamModel::factory()->create();
    $awayTeam = $teamModel::factory()->create();

    $game = $gameModel::factory()->create([
        'home_team_id' => $homeTeam->id,
        'away_team_id' => $awayTeam->id,
        'season' => 2026,
        'status' => 'STATUS_SCHEDULED',
    ]);

    $prediction = $predictionModel::query()->create(v2PredictionFieldGatingAttributes($predictionModel, $game->id));

    return [$game, $prediction];
}

/**
 * @return array<string, mixed>
 */
function v2PredictionFieldGatingAttributes(string $predictionModel, int $gameId): array
{
    $table = (new $predictionModel)->getTable();
    $columns = array_flip(Schema::getColumnListing($table));

    return array_intersect_key([
        'game_id' => $gameId,
        'season' => 2026,
        'season_type' => '2',
        'home_elo' => 1510.5,
        'away_elo' => 1488.5,
        'home_team_elo' => 1510.5,
        'away_team_elo' => 1488.5,
        'home_pitcher_elo' => 1502.0,
        'away_pitcher_elo' => 1491.0,
        'home_combined_elo' => 1508.0,
        'away_combined_elo' => 1490.0,
        'predicted_spread' => -3.5,
        'predicted_total' => 217.5,
        'win_probability' => 0.642,
        'confidence_score' => 71.25,
        'model_version' => 'v2-field-gating-test',
        'feature_version' => 'v2-field-gating-test',
        'blend_version' => 'v2-field-gating-test',
        'model_metadata' => [
            'raw_inputs' => ['home_form' => [1, 2, 3]],
            'analysis_layer' => ['reason_codes' => ['seeded-sensitive-context']],
        ],
        'narrative_json' => [
            'headline' => 'Seeded narrative should not leak by default.',
            'summary' => 'This verifies V2 default responses keep narrative copy gated.',
        ],
        'narrative_provider' => 'test-provider',
        'narrative_model' => 'test-model',
        'narrative_input_hash' => 'test-hash',
    ], $columns);
}

/**
 * @param  array<string, mixed>  $payload
 */
function v2PredictionFieldGatingAssertNoSensitivePredictionKeys(array $payload): void
{
    $keys = v2PredictionFieldGatingPayloadKeys($payload);
    $exactForbiddenKeys = [
        'narrative',
        'narrative_json',
        'narrative_provider',
        'narrative_model',
        'narrative_input_hash',
        'narrative_latency_ms',
        'narrative_generated_at',
        'ai_analysis',
        'prediction_analysis',
        'betting_value',
        'betting_value_summary',
        'model_metadata',
    ];

    expect(array_intersect($keys, $exactForbiddenKeys))->toBeEmpty();

    $rawKeys = array_filter(
        $keys,
        fn (string $key): bool => $key === 'raw' || str_starts_with($key, 'raw_') || str_contains($key, '_raw')
    );

    expect(array_values($rawKeys))->toBeEmpty();
}

/**
 * @param  array<string, mixed>  $payload
 * @return array<int, string>
 */
function v2PredictionFieldGatingPayloadKeys(array $payload): array
{
    $keys = [];

    foreach ($payload as $key => $value) {
        if (is_string($key)) {
            $keys[] = $key;
        }

        if (is_array($value)) {
            $keys = array_merge($keys, v2PredictionFieldGatingPayloadKeys($value));
        }
    }

    return array_values(array_unique($keys));
}

dataset('v2PredictionRatingProfiles', [
    'pro' => ['pro', null, false, false],
    'premium' => ['premium', null, true, true],
    'home-only' => ['rating-home', ['spread', 'win_probability', 'confidence_score', 'elo_diff', 'home_elo'], true, false],
    'away-only' => ['rating-away', ['spread', 'win_probability', 'confidence_score', 'elo_diff', 'away_elo'], false, true],
]);

it('applies field permissions to every rating alias without changing stored predictions', function (
    string $slug,
    string $teamModel,
    string $gameModel,
    string $predictionModel,
    string $profile,
    ?array $dataPermissions,
    bool $homeAllowed,
    bool $awayAllowed,
) {
    $user = v2PredictionFieldGatingActingAsProfile($profile, $dataPermissions);
    config()->set("prediction_lifecycle.canonical_reads.{$slug}", false);
    expect(app(PredictionFieldAccess::class)->canViewField($user, 'home_elo'))->toBe($homeAllowed)
        ->and(app(PredictionFieldAccess::class)->canViewField($user, 'away_elo'))->toBe($awayAllowed);
    [$game, $prediction] = v2PredictionFieldGatingCreateGamePrediction($teamModel, $gameModel, $predictionModel);
    $before = $prediction->fresh()->getRawOriginal();
    $attributes = v2PredictionFieldGatingAttributes($predictionModel, $game->id);
    foreach ([
        "/api/v2/sports/{$slug}/predictions?season=2026",
        "/api/v2/sports/{$slug}/predictions/{$prediction->id}",
        "/api/v2/sports/{$slug}/games/{$game->id}/prediction",
    ] as $uri) {
        $payload = $this->getJson($uri)->assertOk()->json('data');
        if (array_is_list($payload)) {
            expect($payload)->toHaveCount(1);
            $payload = $payload[0];
        }
        foreach (['home' => $homeAllowed, 'away' => $awayAllowed] as $side => $allowed) {
            foreach (['_elo', '_team_elo', '_pitcher_elo', '_combined_elo'] as $suffix) {
                $field = $side.$suffix;
                expect($payload)->toHaveKey($field);
                if (! $allowed || ! array_key_exists($field, $attributes)) {
                    expect($payload[$field])->toBeNull();
                } else {
                    expect((float) $payload[$field])->toBe((float) $attributes[$field]);
                }
            }
        }
    }
    expect($prediction->fresh()->getRawOriginal())->toBe($before);
})->with('v2PredictionFieldGatingSports')->with('v2PredictionRatingProfiles');

function v2PredictionFieldGatingActingAsProfile(string $profile, ?array $dataPermissions): User
{
    config()->set('subscriptions.enforce_tiers', true);
    config()->set('subscriptions.tier_bypass_user_ids', []);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    app(SubscriptionTierCache::class)->bust();
    foreach (PredictionDataPermissions::allPermissionNames() as $name) {
        Permission::findOrCreate($name, 'web');
    }
    $config = config('subscriptions.tiers.'.(in_array($profile, ['pro', 'premium'], true) ? $profile : 'pro'));
    $tier = SubscriptionTier::query()->create([
        'name' => $profile,
        'slug' => $profile,
        'description' => 'Synthetic API field permission profile',
        'features' => $config['features'],
        'permissions' => $config['permissions'],
        'data_permissions' => $dataPermissions ?? $config['data_permissions'],
        'is_default' => false,
        'is_active' => true,
        'sort_order' => 1,
    ]);
    $role = app(TierPermissionSyncService::class)->syncTierRolePermissions($tier);
    $user = User::factory()->create();
    $user->assignRole($role);
    Sanctum::actingAs($user);

    return $user;
}

it('applies rating permissions to canonical NFL snapshot ratings on every read shape', function (
    string $profile,
    ?array $dataPermissions,
    bool $homeAllowed,
    bool $awayAllowed,
) {
    v2PredictionFieldGatingActingAsProfile($profile, $dataPermissions);
    config([
        'prediction_lifecycle.canonical_reads.nfl' => true,
        'prediction_lifecycle.canonical_pipeline.nfl' => true,
    ]);
    $event = SportEvent::factory()->create(['sport' => 'nfl', 'season' => 2026, 'starts_at' => now()->addDay()]);
    $game = FieldGatingNflGame::factory()->create([
        'sport_event_id' => $event->id,
        'season' => 2026,
        'home_team_id' => FieldGatingNflTeam::factory(),
        'away_team_id' => FieldGatingNflTeam::factory(),
        'status' => 'STATUS_SCHEDULED',
        'game_date' => now()->addDay()->utc()->toDateString(),
        'game_time' => now()->addDay()->utc()->toTimeString(),
    ]);
    $run = CanonicalReadFixture::run($event->fresh(), [
        'home' => ['team_id' => $game->home_team_id, 'elo' => 1625],
        'away' => ['team_id' => $game->away_team_id, 'elo' => 1590],
    ]);
    $prediction = CanonicalPrediction::factory()->create([
        'sport' => 'nfl', 'sport_event_id' => $event->id,
        'calculation_run_id' => $run->id, 'output_hash' => $run->output_hash,
        'generated_at' => $run->inputSnapshot->captured_at,
        'phase' => 'pregame', 'publication_state' => 'draft', 'published_at' => null,
        'detail_source' => null, 'detail_sport' => null, 'detail_id' => null,
    ]);
    PredictionMarket::factory()->create(['prediction_id' => $prediction->id, 'selection' => 'home', 'probability' => 0.65]);
    PredictionMarket::factory()->create(['prediction_id' => $prediction->id, 'market_type' => 'spread', 'selection' => 'home', 'projected_line' => -3.5]);
    PredictionMarket::factory()->create(['prediction_id' => $prediction->id, 'market_type' => 'total', 'selection' => 'combined', 'projected_line' => 45.5]);
    $prediction->update(['publication_state' => 'published', 'published_at' => now()]);
    $before = $prediction->fresh()->getRawOriginal();
    $snapshotBefore = $run->inputSnapshot->fresh()->getRawOriginal();
    foreach ([
        ['/api/v2/sports/nfl/predictions?season=2026', 'data.0'],
        ["/api/v2/sports/nfl/predictions/{$prediction->public_id}", 'data'],
        ["/api/v2/sports/nfl/games/{$game->id}/prediction", 'data'],
        ["/api/v2/sports/nfl/games/{$game->id}/page", 'data.prediction'],
    ] as [$uri, $path]) {
        $payload = $this->getJson($uri)->assertOk()->json($path);
        expect($payload['id'])->toBe($prediction->public_id);
        foreach (['home' => [$homeAllowed, 1625], 'away' => [$awayAllowed, 1590]] as $side => [$allowed, $rating]) {
            foreach (['_elo', '_team_elo'] as $suffix) {
                expect($payload)->toHaveKey($side.$suffix);
                if ($allowed) {
                    expect((float) $payload[$side.$suffix])->toBe((float) $rating);
                } else {
                    expect($payload[$side.$suffix])->toBeNull();
                }
            }
        }
    }
    expect($prediction->fresh()->getRawOriginal())->toBe($before)
        ->and($run->inputSnapshot->fresh()->getRawOriginal())->toBe($snapshotBefore);
})->with('v2PredictionRatingProfiles');

it('filters prepared MLB starter rating aliases per request without mutating shared presentation data', function (
    string $profile,
    ?array $dataPermissions,
    bool $homeAllowed,
    bool $awayAllowed,
) {
    $user = v2PredictionFieldGatingActingAsProfile($profile, $dataPermissions);
    [$game, $prediction] = v2PredictionFieldGatingCreateGamePrediction(FieldGatingMlbTeam::class, FieldGatingMlbGame::class, FieldGatingMlbPrediction::class);
    $prediction->setRelation('game', $game->load(['homeTeam', 'awayTeam']));
    $insights = array_map(fn (string $period): array => [
        'period' => $period,
        'starter_context' => ['known' => true, 'home_rating' => 1502.0, 'away_rating' => 1491.0, 'rating_difference' => 11.0],
        'lean' => ['period_elo_difference' => 22.0],
        'risk_flags' => ['synthetic-context'],
    ], ['f3', 'f5']);
    $presentation = new SportPredictionPresentationData(periodInsights: $insights);
    $resource = new SportPredictionResource($prediction,
        app(SportContextResolver::class)->resolve('mlb'), $presentation);
    $request = Request::create('/api/v2/sports/mlb/predictions');
    $request->setUserResolver(fn () => $user);
    $payload = $resource->resolve($request);
    foreach ($payload['period_insights'] as $insight) {
        expect($insight['starter_context']['home_rating'])->toBe($homeAllowed ? 1502.0 : null)
            ->and($insight['starter_context']['away_rating'])->toBe($awayAllowed ? 1491.0 : null)
            ->and($insight['starter_context']['rating_difference'])->toBe(11.0)
            ->and($insight['lean']['period_elo_difference'])->toBe(22.0)
            ->and($insight['risk_flags'])->toBe(['synthetic-context']);
    }
    expect($presentation->periodInsights)->toBe($insights);
    $bypass = User::factory()->create();
    config()->set('subscriptions.tier_bypass_user_ids', [$bypass->id]);
    $request->setUserResolver(fn () => $bypass);
    expect($resource->resolve($request)['period_insights'])->toBe($insights);
    $request->setUserResolver(fn () => null);
    foreach ($resource->resolve($request)['period_insights'] as $insight) {
        expect($insight['starter_context']['home_rating'])->toBeNull()
            ->and($insight['starter_context']['away_rating'])->toBeNull();
    }
    expect($presentation->periodInsights)->toBe($insights);
})->with('v2PredictionRatingProfiles');

dataset('v2PredictionCoreProfiles', [
    'no-core-fields' => ['core-none', [], false, false, false],
    'spread-only' => ['core-spread', ['spread'], true, false, false],
    'probability-only' => ['core-probability', ['win_probability'], false, true, false],
    'confidence-only' => ['core-confidence', ['confidence_score'], false, false, true],
    'all-core-fields' => ['core-all', ['spread', 'win_probability', 'confidence_score'], true, true, true],
]);

it('enforces custom tier core field grants across legacy prediction reads', function (
    string $slug, string $teamModel, string $gameModel, string $predictionModel,
    string $profile, array $dataPermissions, bool $spreadAllowed, bool $probabilityAllowed, bool $confidenceAllowed,
) {
    v2PredictionFieldGatingActingAsProfile($profile, $dataPermissions);
    config()->set("prediction_lifecycle.canonical_reads.{$slug}", false);
    [$game, $prediction] = v2PredictionFieldGatingCreateGamePrediction($teamModel, $gameModel, $predictionModel);
    $before = $prediction->fresh()->getRawOriginal();
    foreach ([
        "/api/v2/sports/{$slug}/predictions?season=2026",
        "/api/v2/sports/{$slug}/predictions/{$prediction->id}",
        "/api/v2/sports/{$slug}/games/{$game->id}/prediction",
    ] as $uri) {
        $payload = $this->getJson($uri)->assertOk()->json('data');
        if (array_is_list($payload)) {
            expect($payload)->toHaveCount(1);
            $payload = $payload[0];
        }
        v2PredictionFieldGatingAssertCore($payload, $spreadAllowed, $probabilityAllowed, $confidenceAllowed,
            ['predicted_spread' => -3.5, 'predicted_total' => 217.5, 'home_win_probability' => 0.642, 'away_win_probability' => 0.358, 'win_probability' => 0.642, 'confidence_score' => 71.25]);
    }
    expect($prediction->fresh()->getRawOriginal())->toBe($before);
})->with('v2PredictionFieldGatingSports')->with('v2PredictionCoreProfiles');

function v2PredictionFieldGatingAssertCore(array $payload, bool $spread, bool $probability, bool $confidence, array $expected): void
{
    foreach (['predicted_spread' => $spread, 'predicted_total' => $spread,
        'home_win_probability' => $probability, 'away_win_probability' => $probability,
        'win_probability' => $probability, 'confidence_score' => $confidence] as $key => $allowed) {
        expect($payload)->toHaveKey($key);
        if ($allowed) {
            expect((float) $payload[$key])->toBe((float) $expected[$key]);
        } else {
            expect($payload[$key])->toBeNull();
        }
        if ($key !== 'win_probability') {
            expect($payload['projection'])->toHaveKey($key)
                ->and($payload['projection'][$key])->toBe($payload[$key]);
        }
    }
}

it('enforces custom tier core grants on every canonical prediction read shape', function (
    string $profile,
    array $dataPermissions,
    bool $spreadAllowed,
    bool $probabilityAllowed,
    bool $confidenceAllowed,
) {
    v2PredictionFieldGatingActingAsProfile($profile, $dataPermissions);
    config([
        'prediction_lifecycle.canonical_reads.nfl' => true,
        'prediction_lifecycle.canonical_pipeline.nfl' => true,
    ]);
    $event = SportEvent::factory()->create(['sport' => 'nfl', 'season' => 2026, 'starts_at' => now()->addDay()]);
    $game = FieldGatingNflGame::factory()->create([
        'sport_event_id' => $event->id,
        'season' => 2026,
        'home_team_id' => FieldGatingNflTeam::factory(),
        'away_team_id' => FieldGatingNflTeam::factory(),
        'status' => 'STATUS_SCHEDULED',
        'game_date' => now()->addDay()->utc()->toDateString(),
        'game_time' => now()->addDay()->utc()->toTimeString(),
    ]);
    $run = CanonicalReadFixture::run($event->fresh(), [
        'home' => ['team_id' => $game->home_team_id, 'elo' => 1625],
        'away' => ['team_id' => $game->away_team_id, 'elo' => 1590],
    ]);
    $prediction = CanonicalPrediction::factory()->create([
        'sport' => 'nfl', 'sport_event_id' => $event->id,
        'calculation_run_id' => $run->id, 'output_hash' => $run->output_hash,
        'generated_at' => $run->inputSnapshot->captured_at,
        'phase' => 'pregame', 'publication_state' => 'draft', 'published_at' => null,
        'detail_source' => null, 'detail_sport' => null, 'detail_id' => null,
    ]);
    PredictionMarket::factory()->create(['prediction_id' => $prediction->id, 'selection' => 'home', 'probability' => 0.65, 'confidence_score' => 72.5]);
    PredictionMarket::factory()->create(['prediction_id' => $prediction->id, 'market_type' => 'spread', 'selection' => 'home', 'projected_line' => -3.5]);
    PredictionMarket::factory()->create(['prediction_id' => $prediction->id, 'market_type' => 'total', 'selection' => 'combined', 'projected_line' => 45.5]);
    $prediction->update(['publication_state' => 'published', 'published_at' => now()]);
    $before = $prediction->fresh()->getRawOriginal();
    $snapshotBefore = $run->inputSnapshot->fresh()->getRawOriginal();
    foreach ([
        ['/api/v2/sports/nfl/predictions?season=2026', 'data.0'],
        ["/api/v2/sports/nfl/predictions/{$prediction->public_id}", 'data'],
        ["/api/v2/sports/nfl/games/{$game->id}/prediction", 'data'],
        ["/api/v2/sports/nfl/games/{$game->id}/page", 'data.prediction'],
    ] as [$uri, $path]) {
        $payload = $this->getJson($uri)->assertOk()->json($path);
        expect($payload['id'])->toBe($prediction->public_id);
        v2PredictionFieldGatingAssertCore($payload, $spreadAllowed, $probabilityAllowed, $confidenceAllowed,
            ['predicted_spread' => -3.5, 'predicted_total' => 45.5, 'home_win_probability' => 0.65, 'away_win_probability' => null, 'win_probability' => 0.65, 'confidence_score' => 72.5]);
        expect($payload['model_bet_context']['model_home_spread'])->toBe($spreadAllowed ? -3.5 : null);
    }
    expect($prediction->fresh()->getRawOriginal())->toBe($before)
        ->and($run->inputSnapshot->fresh()->getRawOriginal())->toBe($snapshotBefore);
})->with('v2PredictionCoreProfiles');

it('withholds prepared legacy aliases per request while preserving independent market data', function (
    string $profile, array $dataPermissions, bool $spreadAllowed, bool $probabilityAllowed, bool $confidenceAllowed,
) {
    $user = v2PredictionFieldGatingActingAsProfile($profile, $dataPermissions);
    [$game, $prediction] = v2PredictionFieldGatingCreateGamePrediction(FieldGatingMlbTeam::class, FieldGatingMlbGame::class, FieldGatingMlbPrediction::class);
    $game->status = 'STATUS_IN_PROGRESS';
    $prediction->setRelation('game', $game->load(['homeTeam', 'awayTeam']));
    $prediction->total_pick_side = 'over';
    $candidate = ['market_type' => 'moneyline', 'model_probability' => 0.642, 'market_implied_probability' => 0.52];
    $presentation = new SportPredictionPresentationData(
        recommendation: [...$candidate, 'public' => $candidate, 'candidate' => $candidate,
            'candidate_recommendation' => $candidate, 'pregame_recommendation' => $candidate,
            'all_candidates' => [$candidate, ['market_type' => 'total', 'model_probability' => 0.58]]],
        marketAwareProjection: ['home_model_probability' => 0.642, 'away_model_probability' => 0.358,
            'model_probability' => 0.642, 'market_probability' => 0.52, 'blended_probability' => 0.6],
        liveFields: ['live_predicted_spread' => -2.5, 'live_predicted_total' => 8.5, 'live_win_probability' => 0.68],
    );
    $resource = new SportPredictionResource($prediction, app(SportContextResolver::class)->resolve('mlb'), $presentation);
    $request = Request::create('/api/v2/sports/mlb/predictions');
    $request->setUserResolver(fn () => $user);
    $payload = $resource->resolve($request);
    expect($payload['total_result']['predicted_total'])->toBe($spreadAllowed ? 217.5 : null)
        ->and($payload['live_predicted_spread'])->toBe($spreadAllowed ? -2.5 : null)
        ->and($payload['live_predicted_total'])->toBe($spreadAllowed ? 8.5 : null)
        ->and($payload['live_win_probability'])->toBe($probabilityAllowed ? 0.68 : null);
    foreach (['', 'public.', 'candidate.', 'candidate_recommendation.', 'pregame_recommendation.', 'all_candidates.0.'] as $path) {
        expect(data_get($payload, 'recommendation.'.$path.'model_probability'))->toBe($probabilityAllowed ? 0.642 : null);
    }
    expect($payload['recommendation']['all_candidates'][1]['model_probability'])->toBe(0.58)
        ->and($payload['recommendation']['public']['market_implied_probability'])->toBe(0.52);
    foreach (['home_model_probability' => 0.642, 'away_model_probability' => 0.358, 'model_probability' => 0.642] as $key => $value) {
        expect($payload['market_aware_projection'][$key])->toBe($probabilityAllowed ? $value : null);
    }
    expect($payload['market_aware_projection']['market_probability'])->toBe(0.52)
        ->and($payload['market_aware_projection']['blended_probability'])->toBe(0.6)
        ->and($presentation->recommendation['public']['model_probability'])->toBe(0.642);
    config()->set('subscriptions.tier_bypass_user_ids', [$user->id]);
    $unrestricted = $resource->resolve($request);
    expect($unrestricted['recommendation']['public']['model_probability'])->toBe(0.642)
        ->and($unrestricted['predicted_spread'])->toBe(-3.5);
    $request->setUserResolver(fn () => null);
    expect($resource->resolve($request)['recommendation']['public']['model_probability'])->toBeNull();
})->with('v2PredictionCoreProfiles');

it('filters final canonical overlays without changing distinct approval probabilities or null objects', function () {
    $user = v2PredictionFieldGatingActingAsProfile('core-overlay', []);
    $request = Request::create('/api/v2/sports/cfb/predictions');
    $request->setUserResolver(fn () => $user);
    $prediction = CanonicalPrediction::factory()->make(['sport' => 'cfb']);
    $prediction->setRelations(['calculationRun' => null, 'sportEvent' => null, 'markets' => collect(), 'latestEvaluation' => null]);
    $presentation = new CanonicalPredictionPresentationData(
        confidenceContext: ['tier' => 'unavailable'], valueSignal: null,
        recommendation: ['market_type' => 'moneyline', 'model_probability' => 0.73],
        liveBoard: ['live_predicted_spread' => 4.5, 'live_predicted_total' => 52.5, 'live_win_probability' => 0.71],
    );
    // The real CFB game relation enables its late live-board overlay.
    $game = FieldGatingCfbGame::factory()->make(['status' => 'STATUS_IN_PROGRESS']);
    $event = SportEvent::factory()->make(['sport' => 'cfb']);
    $event->setRelation('cfbGame', $game);
    $prediction->setRelation('sportEvent', $event);
    $resource = new CanonicalSportPredictionResource($prediction,
        app(SportContextResolver::class)->resolve('cfb'), $presentation);
    $payload = $resource->resolve($request);
    expect($payload['live_predicted_spread'])->toBeNull()
        ->and($payload['live_predicted_total'])->toBeNull()
        ->and($payload['live_win_probability'])->toBeNull()
        ->and($payload['raw_home_win_probability'])->toBeNull()
        ->and($payload['recommendation']['model_probability'])->toBe(0.73)
        ->and($payload['total_result'])->toBeNull();
    config()->set('subscriptions.enforce_tiers', false);
    $unrestricted = $resource->resolve($request);
    expect($unrestricted['live_predicted_spread'])->toBe(4.5)
        ->and($unrestricted['live_predicted_total'])->toBe(52.5)
        ->and($unrestricted['live_win_probability'])->toBe(0.71)
        ->and($presentation->liveBoard['live_win_probability'])->toBe(0.71);
});

it('filters prepared signal copies while retaining distinct approvals and shadow forecasts', function () {
    $user = v2PredictionFieldGatingActingAsProfile('core-signals', []);
    $request = Request::create('/api/v2/sports/mlb/predictions');
    $request->setUserResolver(fn () => $user);
    $filter = app(PredictionPayloadFieldAccess::class);
    $payload = ['sport' => 'mlb',
        'recommendation' => ['market_type' => 'moneyline', 'model_probability' => 0.72,
            'public' => ['market_type' => 'live', 'model_probability' => 0.68],
            'candidate' => ['market_type' => null, 'model_probability' => 0.64]],
        'market_aware_projection' => ['home_model_probability' => 0.64, 'away_model_probability' => 0.36,
            'model_probability' => 0.64, 'blended_probability' => 0.59],
        'value_signal' => ['best' => ['type' => 'spread', 'model_line' => -3.5, 'model_home_line' => -3.5,
            'side_confidence' => 75.0, 'market_line' => -2.5, 'cover_probability' => 0.55, 'confidence' => 68.0]],
        'pro_signal_layer' => ['market_context' => ['model_spread' => -3.5, 'model_total' => 45.5, 'win_probability' => 0.64, 'market_spread' => -2.5]],
        'scoring_model' => ['promoted' => true, 'total' => 45.5, 'home_margin' => 3.5, 'home_points' => 24.5, 'away_points' => 21.0],
        'total_result' => ['predicted' => 45.5, 'actual' => 44.0],
    ];
    $filtered = $filter->filter($payload, $request);
    expect($filtered['recommendation']['model_probability'])->toBe(0.72)
        ->and($filtered['recommendation']['public']['model_probability'])->toBeNull()
        ->and($filtered['recommendation']['candidate']['model_probability'])->toBeNull()
        ->and($filtered['market_aware_projection']['home_model_probability'])->toBeNull()
        ->and($filtered['market_aware_projection']['away_model_probability'])->toBeNull()
        ->and($filtered['market_aware_projection']['model_probability'])->toBeNull()
        ->and($filtered['market_aware_projection']['blended_probability'])->toBe(0.59)
        ->and($filtered['value_signal']['best']['model_line'])->toBeNull()
        ->and($filtered['value_signal']['best']['model_home_line'])->toBeNull()
        ->and($filtered['value_signal']['best']['side_confidence'])->toBeNull()
        ->and($filtered['value_signal']['best']['market_line'])->toBe(-2.5)
        ->and($filtered['value_signal']['best']['cover_probability'])->toBe(0.55)
        ->and($filtered['value_signal']['best']['confidence'])->toBe(68.0)
        ->and($filtered['pro_signal_layer']['market_context']['model_spread'])->toBeNull()
        ->and($filtered['pro_signal_layer']['market_context']['model_total'])->toBeNull()
        ->and($filtered['pro_signal_layer']['market_context']['win_probability'])->toBeNull()
        ->and($filtered['pro_signal_layer']['market_context']['market_spread'])->toBe(-2.5)
        ->and($filtered['total_result']['predicted'])->toBeNull()
        ->and($filtered['total_result']['actual'])->toBe(44.0);
    foreach (['total', 'home_margin', 'home_points', 'away_points'] as $key) {
        expect($filtered['scoring_model'][$key])->toBeNull();
    }
    $payload['scoring_model']['promoted'] = false;
    $payload['value_signal']['best'] = ['type' => 'moneyline', 'model_probability' => 64.0, 'implied_probability' => 52.0, 'reason' => 'Model gives 64% chance', 'reasoning' => 'Model gives 64% chance'];
    $filtered = $filter->filter($payload, $request);
    expect($filtered['scoring_model']['total'])->toBe(45.5)
        ->and($filtered['value_signal']['best']['model_probability'])->toBeNull()
        ->and($filtered['value_signal']['best']['reason'])->toBeNull()
        ->and($filtered['value_signal']['best']['reasoning'])->toBeNull()
        ->and($filtered['value_signal']['best']['implied_probability'])->toBe(52.0)
        ->and($payload['recommendation']['public']['model_probability'])->toBe(0.68);
    config()->set('subscriptions.enforce_tiers', false);
    expect($filter->filter($payload, $request))->toBe($payload);
});
