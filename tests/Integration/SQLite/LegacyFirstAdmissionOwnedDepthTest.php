<?php

use App\Exceptions\EloAdmissionRefused;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

function legacySourceDepthRows(string $sport): array
{
    $rows = [];
    foreach ([$sport.'_teams', $sport.'_games', $sport.'_elo_ratings'] as $table) {
        $rows[$table] = DB::table($table)->orderBy('id')->limit(101)->get()->map(fn ($row) => (array) $row)->all();
        if (count($rows[$table]) > 100) {
            throw new RuntimeException('Owned-depth fixture row budget exceeded.');
        }
    }

    return $rows;
}

it('refuses and fully unwinds a leaked savepoint in its owned initial legacy publication', function (string $sport): void {
    config(['elo_integrity.enabled' => false]);
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    expect($connection->transactionLevel())->toBe(0)->and($pdo->inTransaction())->toBeFalse();
    $teamClass = 'App\\Models\\'.strtoupper($sport).'\\Team';
    $gameClass = 'App\\Models\\'.strtoupper($sport).'\\Game';
    $actionClass = 'App\\Actions\\'.strtoupper($sport).'\\CalculateElo';
    $teamClass::factory()->create(['elo_rating' => 1500]);
    $home = $teamClass::factory()->create(['elo_rating' => 1500]);
    $away = $teamClass::factory()->create(['elo_rating' => 1500]);
    $target = $gameClass::factory()->create(['season' => 2026, 'season_type' => '2', 'week' => 1,
        'game_date' => '2026-09-05', 'game_time' => '12:00:00', 'home_team_id' => $home->id, 'away_team_id' => $away->id,
        'neutral_site' => false, 'status' => 'STATUS_FINAL', 'home_score' => 0, 'away_score' => 3]);
    $before = legacySourceDepthRows($sport);
    $dispatcher = Model::getEventDispatcher();
    Model::setEventDispatcher(clone $dispatcher);
    $hits = 0;
    $caught = null;
    $result = null;
    try {
        $teamClass::updating(function ($team) use ($home, $connection, &$hits): void {
            if ((int) $team->id === (int) $home->id && $team->isDirty('elo_rating') && $hits === 0) {
                $hits++;
                $connection->beginTransaction();
            }
        });
        try {
            $result = (new $actionClass)->execute($target);
        } catch (EloAdmissionRefused $exception) {
            $caught = $exception;
        } finally {
            // Capture the real service return boundary before any test-owned cleanup.
            $trace = ['sport' => $sport, 'hits' => $hits, 'result' => $result, 'refusal' => $caught?->getMessage(),
                'before' => $before, 'after' => legacySourceDepthRows($sport),
                'depth' => $connection->transactionLevel(), 'pdo_active' => $pdo->inTransaction(),
                'same_pdo' => $connection->getRawPdo() === $pdo];
            $path = getenv('REVIEW_LEGACY_SOURCE_DEPTH_TRACE');
            if ($path !== false && $path !== '') {
                $line = json_encode($trace, JSON_THROW_ON_ERROR)."\n";
                if (! str_starts_with($path, '/private/tmp/') || is_link($path)
                    || strlen($line) + (is_file($path) ? filesize($path) : 0) > 4194304
                    || file_put_contents($path, $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
                    throw new RuntimeException('Owned-depth trace refused.');
                }
            }
        }
    } finally {
        Model::setEventDispatcher($dispatcher);
        // This standalone fixture entered at depth zero; clean only its original owned transaction.
        if ($connection->getRawPdo() === $pdo && $connection->transactionLevel() > 0) {
            $connection->rollBack(0);
        } elseif ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
    expect($hits)->toBe(1)->and($caught)->toBeInstanceOf(EloAdmissionRefused::class)
        ->and($trace['same_pdo'])->toBeTrue()->and($trace['depth'])->toBe(0)
        ->and($trace['pdo_active'])->toBeFalse()->and($trace['after'])->toBe($trace['before']);
})->with(['NBA owned transaction' => ['nba'], 'WNBA owned transaction' => ['wnba']]);
