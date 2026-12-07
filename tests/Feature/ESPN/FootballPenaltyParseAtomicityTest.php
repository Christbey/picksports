<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

it('preserves the entire existing play projection and EPA when a later penalty flag is malformed', function (string $sport, mixed $flag) {
    Http::preventStrayRequests();
    $gameClass = 'App\\Models\\'.$sport.'\\Game';
    $teamClass = 'App\\Models\\'.$sport.'\\Team';
    $playClass = 'App\\Models\\'.$sport.'\\Play';
    $actionClass = 'App\\Actions\\ESPN\\'.$sport.'\\SyncPlays';
    $serviceClass = 'App\\Services\\ESPN\\'.$sport.'\\EspnService';
    $game = $gameClass::factory()->create(['home_team_id' => $teamClass::factory(), 'away_team_id' => $teamClass::factory(),
        'espn_event_id' => '401000001', 'status' => 'STATUS_SCHEDULED']);
    $stored = $playClass::factory()->create(['game_id' => $game->id, 'espn_play_id' => 'first',
        'play_text' => 'Retained observation.', 'is_penalty' => false, 'true_epa' => 0.123, 'epa_calculated_at' => now()]);
    $before = $stored->fresh()->getAttributes();
    $payload = ['items' => [
        ['id' => 'first', 'text' => 'Replacement must not persist.', 'type' => ['id' => '24', 'text' => 'Pass Reception'], 'isPenalty' => false],
        ['id' => 'second', 'type' => ['text' => 'Penalty'], 'isPenalty' => $flag],
    ], 'count' => 2];
    $this->mock($serviceClass, fn ($m) => $m->shouldReceive('getPlays')->once()->andReturn($payload));
    if ($sport === 'CFB') {
        Storage::fake('local');
    }
    $businessWrites = [];
    $table = $stored->getTable();
    DB::listen(function ($event) use (&$businessWrites, $table) {
        if (preg_match('/^\s*(?:insert|update|delete)\b/i', $event->sql) && str_contains($event->sql, $table)) {
            $businessWrites[] = $event->sql;
        }
    });
    expect(fn () => app($actionClass)->execute($game->espn_event_id))->toThrow(UnexpectedValueException::class);
    expect($playClass::count())->toBe(1)->and($stored->fresh()->getAttributes())->toBe($before)->and($businessWrites)->toBe([]);
})->with([['NFL', null], ['NFL', 'false'], ['CFB', null], ['CFB', 'false']]);
