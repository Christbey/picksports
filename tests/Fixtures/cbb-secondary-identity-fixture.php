<?php

use App\Models\CalculationRun;
use App\Models\CanonicalPrediction;
use App\Models\CBB\Game;
use App\Models\CBB\Team;
use App\Models\EventInputSnapshot;
use App\Models\GameOddsSnapshot;
use App\Models\MarketQuote;
use App\Models\SportEvent;
use App\Models\SportEventProviderMapping;
use App\Services\CBB\Data\CbbSecondaryIdentityRepair;
use App\Support\SportsViewCache;
use Illuminate\Support\Facades\DB;

function cbbSecondaryFixture(): CbbSecondaryIdentityRepair
{
    foreach ([135, 31, 72, 98] as $id) {
        Team::factory()->create(['id' => $id, 'espn_id' => [135 => '96', 31 => '2803', 72 => '150', 98 => '61'][$id]]);
    }
    foreach ([[16372, 8363, '401921806', 135, 31, '00:30:00'], [16383, 8374, '401906786', 72, 98, '02:00:00']] as [$event, $id, $espn, $home, $away, $time]) {
        SportEvent::factory()->create(['id' => $event, 'sport' => 'cbb', 'season' => 2027, 'starts_at' => '2026-12-08 '.($id === 8363 ? '18:30:00' : '20:00:00')]);
        Game::factory()->create(['id' => $id, 'sport_event_id' => $event, 'season' => 2027, 'espn_event_id' => $espn, 'home_team_id' => $home, 'away_team_id' => $away,
            'espn_uid' => 's:40~l:41~e:'.$espn, 'game_date' => '2026-12-09', 'game_time' => $time, 'odds_api_event_id' => config('cbb_secondary_identity_repair.provider_event_id')]);
        SportEventProviderMapping::create(['sport_event_id' => $event, 'provider' => 'espn', 'provider_event_id' => $espn, 'provider_uid' => 's:40~l:41~e:'.$espn]);
    }
    SportEventProviderMapping::forceCreate(['id' => 32073, 'sport_event_id' => 16372, 'provider' => 'odds_api', 'provider_event_id' => config('cbb_secondary_identity_repair.provider_event_id')]);
    $data = ['event_id' => config('cbb_secondary_identity_repair.provider_event_id'), 'home_team' => 'Synthetic Home', 'away_team' => 'Synthetic Away', 'commence_time' => '2026-12-09T02:00:00Z', 'bookmakers' => [['markets' => [['line' => 0]]]]];
    foreach ([[104043, 8363, '2026-12-08 16:25:24', '2026-12-09T02:00:00Z', 'restore'], [104125, 8374, '2026-12-08 20:25:19', '2026-12-09T02:17:00Z', 'latest']] as [$id, $game, $captured, $clock, $prefix]) {
        $data['commence_time'] = $clock;
        $snapshot = GameOddsSnapshot::forceCreate(['id' => $id, 'sport' => 'cbb', 'game_table' => 'cbb_games', 'game_id' => $game,
            'odds_api_event_id' => config('cbb_secondary_identity_repair.provider_event_id'), 'source' => 'odds_api', 'captured_at' => $captured,
            'payload_hash' => config('cbb_secondary_identity_repair.'.$prefix.'_payload_hash'), 'odds_data' => $data]);
        $raw = DB::table('game_odds_snapshots')->where('id', $snapshot->id)->first();
        $hash = DB::getDriverName() === 'mysql'
            ? DB::selectOne('SELECT SHA2(CAST(odds_data AS CHAR CHARACTER SET utf8mb4),256) h FROM game_odds_snapshots WHERE id=?', [$snapshot->id])->h
            : hash('sha256', $raw->odds_data);
        config()->set('cbb_secondary_identity_repair.'.$prefix.'_native_json_sha256', $hash);
        if ($game === 8363) {
            DB::table('cbb_games')->where('id', 8363)->update(['odds_data' => $raw->odds_data, 'odds_updated_at' => $raw->captured_at]);
        }
    }
    foreach ([[104043, 8363], [104125, 8374]] as [$snapshot, $game]) {
        MarketQuote::create(['game_odds_snapshot_id' => $snapshot, 'sport' => 'cbb', 'game_table' => 'cbb_games', 'game_id' => $game,
            'source' => 'odds_api', 'market_key' => 'spreads', 'side' => 'home', 'line' => 0, 'price' => -110,
            'captured_at' => '2026-12-08 16:25:24', 'quote_hash' => hash('sha256', 'synthetic-quote-'.$snapshot)]);
    }
    foreach ([[16372, 8363], [16383, 8374]] as [$event, $game]) {
        foreach ([1, 2] as $revision) {
            $input = EventInputSnapshot::factory()->create(['sport' => 'cbb', 'sport_event_id' => $event, 'inputs' => ['revision' => $revision], 'content_hash' => hash('sha256', json_encode(['revision' => $revision]))]);
            $run = CalculationRun::factory()->create(['sport_event_id' => $event, 'event_input_snapshot_id' => $input->id, 'status' => 'succeeded']);
            CanonicalPrediction::factory()->create(['sport' => 'cbb', 'sport_event_id' => $event, 'calculation_run_id' => $run->id, 'revision' => $revision, 'publication_state' => $revision === 1 ? 'superseded' : 'published']);
        }
    }
    $cache = Mockery::mock(SportsViewCache::class);
    $cache->shouldReceive('bustSegments')->andReturnNull()->byDefault();

    return new CbbSecondaryIdentityRepair($cache);
}
