<?php

use App\Models\CFB\Game;
use App\Models\CFB\Player;
use App\Models\CFB\PlayerStat;
use App\Models\CFB\Team;
use App\Models\CFB\TeamStat;
use App\Models\ProviderSourceFile;
use App\Services\CFB\Data\CfbSourceRevision;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\TestDatabaseSafety;

function creditInspectionFixture(string $case): array
{
    TestDatabaseSafety::assertSafe(config()->all(), app()->configurationIsCached(),
        Env::get('PICKSPORTS_TEST_MYSQL_DATABASE'), Env::get('PICKSPORTS_TEST_MYSQL_SOCKET'));
    if (DB::getDriverName() === 'mysql') {
        $connection = DB::connection();
        $physical = (array) $connection->selectOne('SELECT @@server_uuid AS uuid,DATABASE() AS db,CURRENT_USER() AS account');
        if ($physical['db'] !== 'picksports_test_readiness' && preg_match('/\Apicksports_test_cfb_credit_[a-z0-9_]+\z/', $physical['db']) !== 1) {
            throw new RuntimeException('Only explicitly owned CFB/CI native fixture allowed.');
        }
        config(['cfb_player_credit_corrections.synthetic_native_target' => ['database' => $physical['db'], 'uuid' => $physical['uuid'], 'account' => $physical['account'], 'port' => $connection->getConfig('port')]]);
    }

    Storage::fake('credit-inspection');
    config(['cfb.data.source_disk' => 'credit-inspection', 'cfb_player_credit_source_admission.review_status' => 'synthetic_unadmitted_fixture']);
    Http::preventStrayRequests();
    [$id, $event, $home, $away, $athlete, $provider] = $case === 'cfb856' ? [856, '401858315', 16, 145, 543, '5075390'] : [7045, '401874049', 114, 547, 12842, '5146726'];
    Team::factory()->create(['id' => $home, 'espn_id' => $case === 'cfb856' ? '25' : '167']);
    Team::factory()->create(['id' => $away, 'espn_id' => $case === 'cfb856' ? '221' : '2449']);
    $game = Game::factory()->create(['id' => $id, 'espn_event_id' => $event, 'season' => 2026, 'home_team_id' => $home, 'away_team_id' => $away, 'status' => 'STATUS_FINAL', 'home_score' => $case === 'cfb856' ? 41 : 30, 'away_score' => $case === 'cfb856' ? 17 : 27]);
    TeamStat::factory()->create(['game_id' => $id, 'team_id' => $home, 'team_type' => 'home']);
    TeamStat::factory()->create(['game_id' => $id, 'team_id' => $away, 'team_type' => 'away']);
    Player::factory()->create(['id' => $athlete, 'espn_id' => $provider, 'team_id' => $home]);
    $fields = $case === 'cfb856' ? ['receptions' => 1, 'receiving_yards' => 1, 'receiving_touchdowns' => 0] : ['passing_completions' => 1, 'passing_attempts' => 1, 'passing_yards' => 3, 'passing_touchdowns' => 0, 'interceptions_thrown' => 0];
    PlayerStat::create(['game_id' => $id, 'team_id' => $home, 'player_id' => $athlete, ...$fields]);
    $category = fn ($name, $labels, $player, $stats) => ['name' => $name, 'labels' => $labels, 'athletes' => [['athlete' => ['id' => $player], 'stats' => $stats]]];
    $oldCategories = [$case === 'cfb856' ? $category('receiving', ['REC', 'YDS', 'TD'], $provider, ['1', '1', '0']) : $category('passing', ['C/ATT', 'YDS', 'TD', 'INT'], $provider, ['1/1', '3', '0', '0'])];
    if ($case === 'cfb856') {
        Player::factory()->create(['id' => 528, 'espn_id' => '5147861', 'team_id' => $home]);
        PlayerStat::create(['game_id' => $id, 'team_id' => $home, 'player_id' => 528, 'receptions' => 5, 'receiving_yards' => 51]);
        $oldCategories[] = $category('receiving-mohammed', ['REC', 'YDS', 'TD'], '5147861', ['5', '51', '0']);
        // One source category with two athletes; do not invent parser category aliases.
        $oldCategories[0]['athletes'][] = $oldCategories[1]['athletes'][0];
        array_pop($oldCategories);
    }
    $payload = ['header' => ['id' => $event, 'season' => ['year' => 2026], 'competitions' => [['status' => ['type' => ['name' => 'STATUS_FINAL']], 'competitors' => [['homeAway' => 'home', 'team' => ['id' => $case === 'cfb856' ? '25' : '167'], 'score' => (string) $game->home_score], ['homeAway' => 'away', 'team' => ['id' => $case === 'cfb856' ? '221' : '2449'], 'score' => (string) $game->away_score]]]]], 'boxscore' => ['players' => [['team' => ['id' => $case === 'cfb856' ? '25' : '167'], 'statistics' => $oldCategories]]]];
    $validation = ['state' => 'complete', 'discrepancies' => [], 'evidence' => ['synthetic' => true]];
    $old = app(CfbSourceRevision::class)->record($game, 'boxscore', $payload, $validation);
    $payload['boxscore']['players'][0]['statistics'] = $case === 'cfb856' ? [$category('receiving', ['REC', 'YDS', 'TD'], '5147861', ['6', '52', '0'])] : [];
    $raw = app(CfbSourceRevision::class)->record($game, 'boxscore', $payload, $validation);
    $pdf = "%PDF-1.7\nsynthetic retained final source";
    $hash = hash('sha256', $pdf);
    Storage::disk('credit-inspection')->put('primary.pdf', $pdf);
    $primary = ProviderSourceFile::create(['provider' => 'school_official', 'dataset' => 'cfb_gamebook', 'sha256' => $hash, 'disk' => 'credit-inspection', 'object_key' => 'primary.pdf', 'uri' => 'credit-inspection:primary.pdf', 'original_filename' => 'primary.pdf', 'content_type' => 'application/pdf', 'size_bytes' => strlen($pdf), 'metadata' => ['game_id' => $id]]);
    $operations = [];
    foreach (array_replace([$athlete => $fields], $case === 'cfb856' ? [528 => ['receptions' => 5, 'receiving_yards' => 51]] : []) as $player => $values) {
        foreach ($values as $field => $value) {
            $operations[] = ['player_id' => $player, 'provider_athlete_id' => $player === 528 ? '5147861' : $provider, 'field' => $field, 'before' => $value, 'after' => $player === 528 ? ($field === 'receptions' ? 6 : 52) : null, 'operation' => $player === 528 ? 'replace' : 'retire', 'superseded_check_id' => $old->id, 'primary_reference' => ['page' => 3, 'section' => 'Synthetic final positive credit', 'credited_player_id' => $case === 'cfb856' ? 528 : 12832]];
        }
    }
    $proposal = ['schema' => 'cfb-player-credit-inspection-v1', 'case' => $case, 'raw_check_id' => $raw->id, 'official_source_file_id' => $primary->id, 'official_sha256' => $hash, 'packet_sha256' => str_repeat('a', 64), 'operations' => $operations, 'source_gaps' => ['event_association', 'clock_correspondence', 'retirement_precedence', 'aggregate_source_binding']];

    return [$game->fresh(), $proposal];
}
