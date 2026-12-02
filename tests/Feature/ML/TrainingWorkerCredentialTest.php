<?php

use App\Models\ModelTrainingWorker;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

it('issues a private hashed scoped credential rotates it and revokes it without logging plaintext', function () {
    $root = sys_get_temp_dir().'/picksports-credential-'.Str::uuid();
    File::ensureDirectoryExists($root, 0700);
    try {
        $this->artisan('ml:worker-credential', [
            'action' => 'issue', '--name' => 'Mini', '--sport' => ['nfl'], '--output' => $root.'/first.token',
        ])->assertSuccessful();
        $worker = ModelTrainingWorker::query()->sole();
        $first = trim(File::get($root.'/first.token'));
        expect($worker->token_hash)->toBe(hash('sha256', $first))
            ->and($worker->sports)->toBe(['nfl'])
            ->and($worker->abilities)->toBe(['training:read', 'training:claim', 'training:upload', 'training:complete', 'training:report'])
            ->and(fileperms($root.'/first.token') & 0777)->toBe(0600)
            ->and(Artisan::output())->not->toContain($first);
        $this->artisan('ml:worker-credential', [
            'action' => 'rotate', '--worker' => $worker->id, '--output' => $root.'/second.token',
        ])->assertSuccessful();
        $second = trim(File::get($root.'/second.token'));
        expect($worker->refresh()->token_hash)->toBe(hash('sha256', $second))
            ->and($second)->not->toBe($first)->and($worker->sports)->toBe(['nfl']);
        $this->artisan('ml:worker-credential', ['action' => 'revoke', '--worker' => $worker->id])->assertSuccessful();
        expect($worker->refresh()->revoked_at)->not->toBeNull();
        $this->artisan('ml:worker-credential', [
            'action' => 'issue', '--name' => 'Other', '--sport' => ['nfl'], '--output' => $root.'/first.token',
        ])->assertFailed();
        expect(trim(File::get($root.'/first.token')))->toBe($first)
            ->and(ModelTrainingWorker::query()->count())->toBe(1);
    } finally {
        File::deleteDirectory($root);
    }
});

it('enrolls a worker generated credential by hash and replays without changing scope or expiry', function () {
    $token = bin2hex(random_bytes(48));
    $arguments = ['action' => 'enroll', '--name' => 'Home mini', '--sport' => ['nfl', 'mlb'],
        '--token-sha256' => hash('sha256', $token), '--days' => 30];
    $this->artisan('ml:worker-credential', $arguments)->assertSuccessful();
    $worker = ModelTrainingWorker::query()->sole();
    $expiry = $worker->expires_at;
    expect($worker->token_hash)->toBe(hash('sha256', $token))
        ->and($worker->sports)->toBe(['mlb', 'nfl'])
        ->and($worker->abilities)->toBe(['training:read', 'training:claim', 'training:upload', 'training:complete', 'training:report'])
        ->and(Artisan::output())->not->toContain($token);
    $this->travel(1)->days();
    $this->artisan('ml:worker-credential', [...$arguments, '--days' => 365])->assertSuccessful();
    expect(ModelTrainingWorker::query()->count())->toBe(1)
        ->and($worker->refresh()->expires_at->equalTo($expiry))->toBeTrue();
    $this->artisan('ml:worker-credential', [...$arguments, '--sport' => ['nfl']])->assertFailed();
    $worker->update(['revoked_at' => now()]);
    $this->artisan('ml:worker-credential', $arguments)->assertFailed();
    expect($worker->refresh()->revoked_at)->not->toBeNull();
});

it('refuses invalid hash enrollment and does not create a worker', function ($hash, $sports) {
    $this->artisan('ml:worker-credential', ['action' => 'enroll', '--name' => 'Mini', '--sport' => $sports,
        '--token-sha256' => $hash])->assertFailed();
    expect(ModelTrainingWorker::query()->count())->toBe(0);
})->with([
    ['not-a-hash', ['nfl']],
    [str_repeat('a', 96), ['nfl']],
    [str_repeat('a', 64), ['*']],
    [str_repeat('a', 64), []],
]);
