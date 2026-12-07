<?php

use App\Services\Infrastructure\OwnedMlRuntimeRelease;
use App\Services\NFL\Predictions\NflPrivateShadowCollector;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

it('retains failure status and emits only an allowlisted private shadow refusal code', function (string $message, string $code) {
    Http::preventStrayRequests();
    config(['nfl_ml.private_shadow.enabled' => true, 'nfl_ml.private_shadow.artifact_id' => (string) Str::uuid(),
        'nfl_ml.private_shadow.producer_sha256' => NflPrivateShadowCollector::producerHash(),
        'nfl_ml.process.command' => ['/synthetic/no-execution/python', '-m', 'picksports_nfl_ml']]);
    // Admission is upstream of capacity/inference; fake throws before either is reached.
    $this->mock(OwnedMlRuntimeRelease::class, fn ($mock) => $mock->shouldReceive('admission')->once()->andThrow(new RuntimeException($message)));
    expect(Artisan::call('nfl:collect-private-shadow', ['--game' => 1898]))->toBe(1);
    $output = Artisan::output();
    $result = json_decode(trim($output), true, flags: JSON_THROW_ON_ERROR);
    expect($result['refused_game_ids'])->toBe([1898])
        ->and($result['refusals'])->toBe([['game_id' => 1898, 'code' => $code]])
        ->and($result['recorded'])->toBe(0)->and($result['retained'])->toBe(0)
        ->and(strlen($output))->toBeLessThan(512)
        ->and($output)->not->toContain('https://', 'PRIVATE_TOKEN', 'PRIVATE_PATH', $message);
})->with([
    ['Private NFL canonical baseline input integrity refused.', 'canonical_input_integrity'],
    ['Private NFL canonical baseline source, current context or clock refused.', 'canonical_source_context_clock'],
    ['Private NFL canonical baseline output integrity refused.', 'canonical_output_integrity'],
    ['Private NFL collection requires an explicit artifact pin and admitted owned runtime.', 'artifact_runtime_admission'],
    ['https://private.example/artifact?token=PRIVATE_TOKEN /PRIVATE_PATH '.str_repeat('sensitive ', 1000), 'collection_refused'],
    ['Private NFL canonical baseline input integrity refused. https://private.example/?token=PRIVATE_TOKEN', 'collection_refused'],
]);
