<?php

require dirname(__DIR__, 2).'/vendor/autoload.php';
require __DIR__.'/previous-calculator.php';
use App\Services\Epa\StateBaselineService;
use App\Services\NFL\PlayEpaDataService;
use App\Services\NFL\PreviousTrueEpaCalculator;
use App\Services\NFL\TrueEpaCalculator;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Support\Collection;
use Pdo\Mysql;

$container = new Container;
Container::setInstance($container);
$config = new Repository(['epa' => ['state_baseline' => ['enabled' => false]]]);
$container->instance('config', $config);
$p = new PDO(getenv('EPA_PREVIEW_DSN'), getenv('EPA_PREVIEW_USER'), getenv('EPA_PREVIEW_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, Mysql::ATTR_SSL_CA => getenv('EPA_PREVIEW_CA') ?: '/etc/ssl/cert.pem', Mysql::ATTR_SSL_VERIFY_SERVER_CERT => true]);
$p->exec('START TRANSACTION READ ONLY');
$games = $p->query("SELECT id,home_team_id,away_team_id,home_score,away_score FROM nfl_games WHERE season=2026 AND season_type=2 AND status='STATUS_FINAL' ORDER BY id")->fetchAll(PDO::FETCH_OBJ);
$metrics = $p->query('SELECT t.abbreviation,m.* FROM nfl_team_metrics m JOIN nfl_teams t ON t.id=m.team_id WHERE season=2026 AND season_type=2 ORDER BY t.abbreviation')->fetchAll(PDO::FETCH_ASSOC);
$baseline = $p->query("SELECT state_key,expected_points FROM epa_state_baselines WHERE sport='nfl' AND season=2026")->fetchAll(PDO::FETCH_KEY_PAIR);
$service = new class($baseline) extends StateBaselineService
{
    public function __construct(private array $map) {}

    public function getMap(string $sport, int $season): array
    {
        return $this->map;
    }
};
$old = new PreviousTrueEpaCalculator(new PlayEpaDataService, $service);
$new = new TrueEpaCalculator(new PlayEpaDataService, $service);
$rows = [];
foreach ($games as $g) {
    $q = $p->prepare('SELECT * FROM nfl_plays WHERE game_id=? ORDER BY sequence_number,id');
    $q->execute([$g->id]);
    $rows[$g->id] = $q->fetchAll(PDO::FETCH_OBJ);
}
$p->exec('ROLLBACK');
$summary = ['games' => count($games), 'checked_at_utc' => gmdate('c'), 'game_ids' => array_map(fn ($g) => (int) $g->id, $games), 'source' => 'PickSports production database; read-only transaction; 2026 regular season, STATUS_FINAL'];
foreach ([false, true] as $enabled) {
    $config->set('epa.state_baseline.enabled', $enabled);
    $key = $enabled ? 'baseline_enabled' : 'baseline_disabled';
    $stats = ['eligible' => 0, 'old_mismatches' => 0, 'old_max_error' => 0, 'changed' => 0, 'scoring_eligible' => 0, 'scoring_zero_credit' => 0, 'preview_scoring_zero_credit' => 0, 'stored_sum' => 0, 'preview_sum' => 0];
    $teams = [];
    $examples = [];
    foreach ($games as $g) {
        $plays = $rows[$g->id];
        $col = new Collection($plays);
        $before = $old->calculateForGame($col, (int) $g->home_team_id, (int) $g->away_team_id, 2026);
        $after = $new->calculateForGame($col, (int) $g->home_team_id, (int) $g->away_team_id, 2026);
        foreach ($plays as $play) {
            $a = $after[$play->id];
            $b = $before[$play->id];
            if (! $a['eligible'] || $play->true_epa === null) {
                continue;
            }$stats['eligible']++;
            $error = abs($b['epa'] - (float) $play->true_epa);
            $stats['old_max_error'] = max($stats['old_max_error'], $error);
            if ($error > 0.0011) {
                $stats['old_mismatches']++;
            }if (abs($a['epa'] - (float) $play->true_epa) > 0.0011) {
                $stats['changed']++;
            }$stats['stored_sum'] += (float) $play->true_epa;
            $stats['preview_sum'] += $a['epa'];
            if ($play->is_scoring_play) {
                $stats['scoring_eligible']++;
                if (abs((float) $play->true_epa - ((float) $play->expected_points_after - (float) $play->expected_points_before)) < 0.002) {
                    $stats['scoring_zero_credit']++;
                }if (abs($a['epa'] - ($a['ep_after'] - $a['ep_before'])) < 0.002) {
                    $stats['preview_scoring_zero_credit']++;
                }
            }
            if ((int) $play->possession_team_id !== (int) $g->home_team_id && (int) $play->possession_team_id !== (int) $g->away_team_id) {
                continue;
            }
            $off = (int) $play->possession_team_id;
            $def = $off === (int) $g->home_team_id ? (int) $g->away_team_id : (int) $g->home_team_id;
            foreach ([[$off, 'off'], [$def, 'def']] as [$team,$side]) {
                $teams[$team][$side]['sum'] = ($teams[$team][$side]['sum'] ?? 0) + $a['epa'];
                $teams[$team][$side]['n'] = ($teams[$team][$side]['n'] ?? 0) + 1;
            }
            if ((int) $play->id === 361861) {
                $examples[] = ['game_id' => $g->id, 'play_id' => $play->id, 'stored' => (float) $play->true_epa, 'preview' => $a];
            }
        }
    }
    $out = [];
    foreach ($metrics as $m) {
        $t = $teams[$m['team_id']];
        $off = $t['off']['sum'] / $t['off']['n'];
        $def = $t['def']['sum'] / $t['def']['n'];
        $out[] = ['team' => $m['abbreviation'], 'metric_id' => (int) $m['id'], 'calculation_date' => $m['calculation_date'], 'stored_games' => (int) $m['games_played'], 'stored_off_plays' => json_decode($m['sample_sizes'], true)['offensive_epa_plays'] ?? null, 'stored_def_plays' => json_decode($m['sample_sizes'], true)['defensive_epa_plays'] ?? null, 'stored_off' => (float) $m['offensive_true_epa_per_play'], 'preview_off' => round($off, 3), 'stored_def' => (float) $m['defensive_true_epa_per_play'], 'preview_def' => round($def, 3), 'stored_net' => (float) $m['net_true_epa_per_play'], 'preview_net' => round($off - $def, 3), 'off_plays' => $t['off']['n'], 'def_plays' => $t['def']['n']];
    }
    $stats['stored_avg'] = $stats['stored_sum'] / $stats['eligible'];
    $stats['preview_avg'] = $stats['preview_sum'] / $stats['eligible'];
    $summary[$key] = ['stats' => $stats, 'example' => $examples, 'teams' => $out];
}
$path = __DIR__.'/preview.json';
file_put_contents($path, json_encode($summary, JSON_PRETTY_PRINT)."\n");
foreach ($summary as $k => $v) {
    echo json_encode([$k => is_array($v) ? (isset($v['stats']) ? ['stats' => $v['stats'], 'example' => $v['example']] : $v) : $v])."\n";
}
