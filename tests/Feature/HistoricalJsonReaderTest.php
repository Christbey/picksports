<?php

use App\Models\CalculationRun;
use App\Models\CFB\Play;
use App\Services\ProviderData\HistoricalJsonReader;
use Illuminate\Support\Facades\Storage;

function historicalFixture(string $table = 'cfb_plays', string $field = 'source_state'): array
{
    $disk = Storage::fake('s3');
    $root = 'providers/historical-staging/20261225-v1';
    $put = function (string $path, array $doc) use ($disk, $root): string {
        $gz = gzencode(json_encode($doc, JSON_THROW_ON_ERROR));
        $h = hash('sha256', $gz);
        $disk->put("$root/$path/$h.json.gz", $gz);

        return $h;
    };
    $body = ['participants' => [['type' => 'passer', 'id' => '0123']], 'end' => ['distance' => 3], 'test' => '/ö'];
    $doc = [$field => json_encode($body, JSON_THROW_ON_ERROR)];
    $digest = hash('sha256', json_encode($doc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    $entries = [];
    foreach ([0, 1] as $i) {
        $row = ['id' => 10 + $i, 'owner' => 0, 'digest' => $digest, 'game_id' => 78, 'espn_play_id' => '111', 'event_input_snapshot_id' => 9];
        $pack = ['table' => $table, 'fields' => [$field], 'sequence' => $i, 'rows' => [$row], 'payloads' => $i === 0 ? [$digest => $doc] : []];
        $entries[] = [$put("$table/packs", $pack), 0, '', 1, 1 - $i];
    }
    $idx = $put("$table/index", ['table' => $table, 'schema' => 1, 'done' => true, 'fields' => [$field], 'packs' => $entries]);
    $catalog = $put('catalog', ['version' => 1, 'indexes' => [$table => $idx]]);
    app()->instance(HistoricalJsonReader::class, new HistoricalJsonReader($catalog));

    return [$body, [HistoricalJsonReader::MARKER => ['pack' => 1, 'sha256' => hash('sha256', $doc[$field])]], "$root/$table/packs/".$entries[0][0].'.json.gz'];
}

it('reads shared play state and retains the stored marker', function () {
    [$body,$ref] = historicalFixture();
    $p = new Play(['game_id' => 78, 'espn_play_id' => '111', 'source_state' => $ref]);
    $p->id = 11;
    expect($p->source_state)->toBe($body)->and($p->toArray()['source_state'])->toBe($body)
        ->and(json_decode($p->getAttributes()['source_state'], true))->toBe($ref);
    $p->game_id = 2;
    expect(fn () => $p->source_state)->toThrow(RuntimeException::class);
});
it('reads immutable calculation diagnostics through the cache', function () {
    [$body,$ref] = historicalFixture('calculation_runs', 'diagnostics');
    $r = new CalculationRun(['id' => '11', 'event_input_snapshot_id' => 9, 'diagnostics' => $ref]);
    expect($r->withCachedJsonArrays(fn () => $r->diagnostics))->toBe($body);
});
it('refuses a changed checksum, missing row or corrupted owner', function () {
    [$body,$ref,$path] = historicalFixture();
    $a = app(HistoricalJsonReader::class);
    expect(fn () => $a->payload('cfb_plays', 22, 1))->toThrow(RuntimeException::class);
    $ref[HistoricalJsonReader::MARKER]['sha256'] = str_repeat('0', 64);
    Storage::disk('s3')->put($path, 'corrupt');
    expect(fn () => $a->payload('cfb_plays', 11, 1))->toThrow(RuntimeException::class, 'integrity');
    historicalFixture();
    expect(fn () => app(HistoricalJsonReader::class)->resolve('cfb_plays', 'source_state', 11, $ref))->toThrow(RuntimeException::class, 'checksum');
});
it('preserves null and inline states without S3 access', function () {
    Storage::fake('s3');
    $p = new Play;
    expect($p->source_state)->toBeNull();
    $p->source_state = ['a' => 1];
    expect($p->source_state)->toBe(['a' => 1]);
});
