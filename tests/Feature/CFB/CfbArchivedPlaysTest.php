<?php

use App\Actions\ESPN\CFB\SyncPlays;
use App\Models\CFB\Game;
use App\Models\CFB\Play;
use App\Models\CFB\Team;
use App\Services\CFB\Data\CfbAdmissionGuard;
use App\Services\CFB\Data\CfbArchivedPlays;
use App\Services\ESPN\CFB\EspnService;
use Illuminate\Support\Facades\Storage;

it('admits source references only for verified S3 revisions and rereads in a fresh scope', function () {
    config()->set('cfb.data.source_disk', 's3');
    $disk = Storage::fake('s3');
    $game = Game::factory()->create(['home_team_id' => Team::factory()->create()->id, 'away_team_id' => Team::factory()->create()->id, 'status' => 'STATUS_FINAL', 'home_score' => 7, 'away_score' => 0]);
    $payload = ['count' => 2, 'items' => [
        ['id' => 'td', 'homeScore' => 7, 'awayScore' => 0, 'type' => ['text' => 'Rushing Touchdown'], 'text' => 'Touchdown', 'period' => ['number' => 1], 'clock' => ['displayValue' => '10:00']],
        ['id' => 'end', 'homeScore' => 7, 'awayScore' => 0, 'type' => ['text' => 'End of Game'], 'text' => 'End of Game', 'period' => ['number' => 4], 'clock' => ['displayValue' => '0:00']],
    ]];
    $source = Mockery::mock(EspnService::class);
    $source->shouldReceive('getPlays')->andReturn($payload);
    $sync = new SyncPlays($source);
    $obs = $sync->observe((string) $game->espn_event_id);
    $key = "cfb/sources/$game->id/plays/$obs->sourceHash.json";
    $raw = $disk->get($key);
    $disk->put($key, 'bad');
    expect(fn () => $sync->applyArchived($obs))->toThrow(RuntimeException::class, 'integrity');
    expect($game->plays()->count())->toBe(0);
    $disk->put($key, $raw);
    expect($sync->applyArchived($obs))->toBe(2);
    app()->forgetInstance(CfbArchivedPlays::class);
    $row = Play::where('game_id', $game->id)->where('espn_play_id', 'td')->firstOrFail();
    expect(json_decode($row->getRawOriginal('source_state'), true))->toBe(CfbArchivedPlays::POINTER)
        ->and($row->source_state)->toBe($payload['items'][0])->and($row->toArray()['source_state'])->toBe($payload['items'][0]);
    $row->espn_play_id = 'absent';
    expect(fn () => $row->source_state)->toThrow(RuntimeException::class);
    app()->forgetInstance(CfbArchivedPlays::class);
    $disk->delete($key);
    expect(fn () => $row->fresh()->source_state)->toThrow(RuntimeException::class);
});
it('stops when storage telemetry is unsafe', function () {
    $g = new CfbAdmissionGuard;
    $g->checkSample(27200000000, 980, 27199999999, 1000);
    foreach ([[0, 980, 27000000000], [27200000000, 600, 27200000000], [27550000000, 980, 27540000000], [27200000000, 980, 27100000000]] as $v) {
        expect(fn () => $g->checkSample(...[...$v, 1000]))->toThrow(RuntimeException::class);
    }
});
