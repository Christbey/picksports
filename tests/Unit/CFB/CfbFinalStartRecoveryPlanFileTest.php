<?php

use App\Services\CFB\Elo\CfbFinalStartRecoveryPlanFile;
use App\Services\Predictions\CanonicalPayloadHasher;

function privateFinalStartPlanDocument(): array
{
    $plan = ['schema' => 'cfb-final-start-recovery-plan-v1', 'status' => 'review_required_no_apply_available',
        'clock_policy' => 'cfb-final-start-late-observation-v2', 'created_at_utc' => '2026-09-02T14:00:00.000000Z',
        'review_expires_at_utc' => '2026-09-02T14:10:00.000000Z', 'requested_ids' => [1],
        'items' => [['source_preimage_hash' => str_repeat('a', 64), 'operation' => 'review_required']],
        'historical_pregame_availability' => false, 'apply_available' => false];
    $plan['plan_hash'] = (new CanonicalPayloadHasher)->hash($plan);

    return $plan;
}

it('writes an exclusive private review artifact with exact durable bytes and no apply authority', function (): void {
    $directory = realpath(sys_get_temp_dir()).'/cfb-private-plan-'.bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $alias = $directory.'-alias';
    $path = null;
    try {
        $plan = privateFinalStartPlanDocument();
        $writer = new CfbFinalStartRecoveryPlanFile(new CanonicalPayloadHasher);
        $artifact = $writer->write($plan, $directory);
        $path = $artifact['path'];
        $body = file_get_contents($path);
        $stat = lstat($path);
        $expected = json_decode((new CanonicalPayloadHasher)->encode($plan), true, 32, JSON_THROW_ON_ERROR);
        expect(json_decode($body, true, 32, JSON_THROW_ON_ERROR))->toBe($expected)
            ->and(hash('sha256', $body))->toBe($artifact['sha256'])
            ->and(strlen($body))->toBe($artifact['bytes'])->and($stat['mode'] & 0777)->toBe(0600)
            ->and($stat['nlink'])->toBe(1)->and(is_link($path))->toBeFalse()
            ->and($plan['apply_available'])->toBeFalse();
        expect(symlink($directory, $alias))->toBeTrue();
        expect(fn () => $writer->write($plan, $alias))->toThrow(RuntimeException::class);
        chmod($directory, 0755);
        expect(fn () => $writer->write($plan, $directory))->toThrow(RuntimeException::class);
        chmod($directory, 0700);
        expect(file_get_contents($path))->toBe($body);
    } finally {
        if (is_link($alias)) {
            unlink($alias);
        }
        if (is_string($path) && is_file($path)) {
            unlink($path);
        }
        rmdir($directory);
    }
});

it('refuses oversized deeply nested or hash-mismatching review documents without creating a file', function (): void {
    $directory = realpath(sys_get_temp_dir()).'/cfb-rejected-plan-'.bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    try {
        $hasher = new CanonicalPayloadHasher;
        $writer = new CfbFinalStartRecoveryPlanFile($hasher);
        $oversized = privateFinalStartPlanDocument();
        $oversized['items'] = [['value' => str_repeat('x', 70000)]];
        $oversized['plan_hash'] = $hasher->hash(array_diff_key($oversized, ['plan_hash' => true]));
        expect(fn () => $writer->write($oversized, $directory))->toThrow(RuntimeException::class);
        $deep = privateFinalStartPlanDocument();
        $value = 'leaf';
        for ($level = 0; $level < 40; $level++) {
            $value = ['nested' => $value];
        }
        $deep['items'] = [$value];
        $deep['plan_hash'] = $hasher->hash(array_diff_key($deep, ['plan_hash' => true]));
        expect(fn () => $writer->write($deep, $directory))->toThrow(RuntimeException::class);
        $wrongHash = privateFinalStartPlanDocument();
        $wrongHash['plan_hash'] = str_repeat('0', 64);
        expect(fn () => $writer->write($wrongHash, $directory))->toThrow(RuntimeException::class)
            ->and(glob($directory.'/*.json'))->toBe([]);
    } finally {
        rmdir($directory);
    }
});
