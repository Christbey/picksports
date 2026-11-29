<?php

use App\Exceptions\EloAdmissionRefused;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);

function legacyFirstCallbackState(string $sport): array
{
    $state = [];
    foreach ([$sport.'_teams', $sport.'_games', $sport.'_elo_ratings'] as $table) {
        $rows = DB::table($table)->orderBy('id')->limit(101)->get()->map(fn ($row) => (array) $row)->all();
        if (count($rows) > 100) {
            throw new RuntimeException('Callback fixture state budget exceeded.');
        }
        $state[$table] = $rows;
    }

    return $state;
}

it('rechecks the admitted legacy source cohort after later entity callbacks', function (string $sport, bool $rewrite): void {
    config(['elo_integrity.enabled' => false]);
    $teamClass = 'App\\Models\\'.strtoupper($sport).'\\Team';
    $gameClass = 'App\\Models\\'.strtoupper($sport).'\\Game';
    $actionClass = 'App\\Actions\\'.strtoupper($sport).'\\CalculateElo';
    // Keep WNBA's publication anchor distinct from the actual participating entities.
    $teamClass::factory()->create(['elo_rating' => 1500]);
    $home = $teamClass::factory()->create(['elo_rating' => 1500]);
    $away = $teamClass::factory()->create(['elo_rating' => 1500]);
    $other = $teamClass::factory()->create(['elo_rating' => 1500]);
    $facts = ['season' => 2026, 'season_type' => '2', 'week' => 1, 'game_time' => '12:00:00',
        'neutral_site' => false, 'status' => 'STATUS_FINAL', 'home_score' => 0, 'away_score' => 3];
    $target = $gameClass::factory()->create([...$facts, 'game_date' => '2026-09-05', 'home_team_id' => $home->id, 'away_team_id' => $away->id]);
    $later = $gameClass::factory()->create([...$facts, 'game_date' => '2026-09-06', 'home_team_id' => $home->id, 'away_team_id' => $other->id]);
    $before = legacyFirstCallbackState($sport);
    $original = Model::getEventDispatcher();
    Model::setEventDispatcher(clone $original);
    $hits = 0;
    $caught = null;
    $result = null;
    try {
        $teamClass::updating(function ($team) use (&$hits, $rewrite, $home, $later, $sport): void {
            if ((int) $team->id !== (int) $home->id || ! $team->isDirty('elo_rating')) {
                return;
            }
            $hits++;
            if ($rewrite) {
                // A same-PDO callback can write through its own range/row locks.
                DB::table($sport.'_games')->where('id', $later->id)->update(['game_date' => '2026-09-04']);
            }
        });
        try {
            $result = (new $actionClass)->execute($target);
        } catch (EloAdmissionRefused $exception) {
            $caught = $exception;
        } finally {
            $after = legacyFirstCallbackState($sport);
            $trace = ['sport' => $sport, 'rewrite' => $rewrite, 'hits' => $hits, 'before' => $before, 'after' => $after,
                'result' => $result, 'refusal' => $caught?->getMessage(), 'depth' => DB::connection()->transactionLevel(),
                'pdo_active' => DB::connection()->getPdo()->inTransaction()];
            $path = getenv('REVIEW_LEGACY_SOURCE_CALLBACK_TRACE');
            if ($path !== false && $path !== '') {
                $line = json_encode($trace, JSON_THROW_ON_ERROR)."\n";
                if (! str_starts_with($path, '/private/tmp/') || is_link($path)
                    || strlen($line) + (is_file($path) ? filesize($path) : 0) > 4194304
                    || file_put_contents($path, $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
                    throw new RuntimeException('Source callback trace refused.');
                }
            }
        }
        expect($hits)->toBe(1)->and($trace['depth'])->toBe(0)->and($trace['pdo_active'])->toBeFalse();
        if ($rewrite) {
            expect($caught)->toBeInstanceOf(EloAdmissionRefused::class)->and($after)->toBe($before);
        } else {
            expect($caught)->toBeNull()->and($result['skipped'])->toBeFalse()
                ->and(DB::table($sport.'_elo_ratings')->where('game_id', $target->id)->count())->toBe(2)
                ->and($later->fresh()->getRawOriginal('game_date'))->toBe($later->getRawOriginal('game_date'));
        }
    } finally {
        Model::setEventDispatcher($original);
    }
})->with([
    'NBA later callback backdates a known final' => ['nba', true],
    'WNBA later callback backdates a known final' => ['wnba', true],
    'NBA untouched source remains admitted' => ['nba', false],
    'WNBA untouched source remains admitted' => ['wnba', false],
]);
