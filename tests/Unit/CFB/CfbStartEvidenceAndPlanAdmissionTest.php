<?php

use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\Game;
use App\Services\CFB\Elo\CfbEloStartEvidence;
use App\Services\CFB\Elo\CfbFinalStartObservation;
use App\Services\CFB\Elo\CfbFinalStartPlanAdmission;
use App\Services\CFB\Elo\CfbFinalStartRecoveryPlanFile;
use App\Services\CFB\Elo\CfbFinalStartRecoveryPlanReader;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Support\CFB\CfbGameStart;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\SQLiteConnection;

beforeEach(fn () => CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-02T14:00:00Z')));
afterEach(fn () => CarbonImmutable::setTestNow());

function prospectiveCfbClockFixture(): array
{
    $source = ['id' => 1, 'espn_event_id' => '9001', 'season' => 2026, 'week' => 1,
        'season_type' => 'regular', 'status' => 'STATUS_FINAL', 'home_team_id' => 1, 'away_team_id' => 2,
        'home_provider_team_id' => '100', 'away_provider_team_id' => '200', 'home_score' => 0, 'away_score' => 3,
        'game_date' => '2026-09-01', 'game_time' => '12:00:00', 'neutral_site' => 0, 'sport_event_id' => 5,
        'kickoff_observation' => null];
    $payload = ['header' => ['id' => '9001', 'season' => ['year' => 2026], 'competitions' => [[
        'date' => '2026-09-01T12:00:00Z', 'dateValid' => true, 'timeValid' => true,
        'status' => ['type' => ['name' => 'STATUS_FINAL', 'completed' => true]],
        'competitors' => [['homeAway' => 'home', 'team' => ['id' => '100'], 'score' => '0'],
            ['homeAway' => 'away', 'team' => ['id' => '200'], 'score' => '3']],
    ]]]];

    return [$source, $payload];
}

function prospectiveCfbPlan(array $source, array $receipt, string $operation = 'review_required'): array
{
    $hash = new CanonicalPayloadHasher;
    $game = new Game;
    $game->setRawAttributes($source, true);
    $plan = ['schema' => 'cfb-final-start-recovery-plan-v1', 'status' => 'review_required_no_apply_available',
        'clock_policy' => CfbFinalStartObservation::POLICY, 'database_target' => ['driver' => 'sqlite', 'database' => ':memory:'],
        'created_at_utc' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
        'review_expires_at_utc' => CarbonImmutable::now('UTC')->addMinutes(10)->format('Y-m-d\TH:i:s.u\Z'),
        'requested_ids' => [$source['id']], 'items' => [['source' => $source, 'source_preimage_hash' => $hash->hash($source),
            'clock_status' => CfbGameStart::status($game), 'is_final' => true, 'proposed_observation' => $receipt, 'operation' => $operation]],
        'historical_pregame_availability' => false, 'apply_available' => false];
    $plan['plan_hash'] = $hash->hash($plan);

    return $plan;
}

function rehashProspectiveCfbPlan(array $plan): array
{
    $plan['plan_hash'] = (new CanonicalPayloadHasher)->hash(array_diff_key($plan, ['plan_hash' => true]));

    return $plan;
}

function readProspectiveCfbPlan(CfbFinalStartRecoveryPlanReader $reader, string $path, string $fileHash, string $planHash): array
{
    $handle = fopen($path, 'rb'); // Test fixture supplies the descriptor; application reader never opens paths.
    try {
        return $reader->read($handle, $path, $fileHash, $planHash);
    } finally {
        fclose($handle);
    }
}

it('keeps the source147 v1 release interpretation fixed and never admits late evidence under it', function (): void {
    [$source, $payload] = prospectiveCfbClockFixture();
    $hash = new CanonicalPayloadHasher;
    $producer = new CfbFinalStartObservation($hash);
    $reader = new CfbEloStartEvidence($producer);
    $source['kickoff_observation'] = $hash->encode(CfbGameStart::observation('2026-09-01T12:00:00Z', [], 'espn_schedule', '9001'));
    $old = $reader->from($source, 'cfb-elo-2.0.2', 'cfb-elo-verified-source-v2');
    expect($old['policy'])->toBe('CfbGameStart::for-v1')->and($old['observation_version'])->toBe(1)
        ->and($old['utc'])->toBe('2026-09-01T12:00:00Z')->and($old['historical_pregame_availability'])->toBeNull();
    $receipt = $producer->propose($source, $payload);
    $source['kickoff_observation'] = $hash->encode($receipt);
    expect(fn () => $reader->from($source, 'cfb-elo-2.0.2', 'cfb-elo-verified-source-v2'))->toThrow(EloAdmissionRefused::class);
    $next = $reader->from($source, CfbEloStartEvidence::MODEL, CfbEloStartEvidence::FINGERPRINT);
    expect($next['receipt_hash'])->toBe($receipt['receipt_hash'])->and($next['historical_pregame_availability'])->toBeFalse()
        ->and($next['first_observed_at_utc'])->toBe('2026-09-02T14:00:00.000000Z');
});

it('bounds the actual maximum scalar envelope without changing the existing clock projection', function (): void {
    [$source, $payload] = prospectiveCfbClockFixture();
    $source['id'] = PHP_INT_MAX;
    $source['home_team_id'] = PHP_INT_MAX - 1;
    $source['away_team_id'] = PHP_INT_MAX - 2;
    $source['season'] = 9999;
    $source['espn_event_id'] = str_repeat('9', 32);
    $source['home_provider_team_id'] = str_repeat('8', 32);
    $source['away_provider_team_id'] = str_repeat('7', 32);
    $source['home_score'] = 2147483646;
    $source['away_score'] = 2147483647;
    $payload['header']['id'] = $source['espn_event_id'];
    $payload['header']['season']['year'] = 9999;
    $payload['header']['competitions'][0]['competitors'][0] = ['homeAway' => 'home', 'team' => ['id' => $source['home_provider_team_id']], 'score' => (string) $source['home_score']];
    $payload['header']['competitions'][0]['competitors'][1] = ['homeAway' => 'away', 'team' => ['id' => $source['away_provider_team_id']], 'score' => (string) $source['away_score']];
    $hash = new CanonicalPayloadHasher;
    $receipt = (new CfbFinalStartObservation($hash))->propose($source, $payload);
    $bytes = strlen($hash->encode($receipt));
    expect($bytes)->toBeGreaterThan(600)->toBeLessThanOrEqual(1024)
        ->and(strlen(json_encode($receipt, JSON_THROW_ON_ERROR)))->toBeLessThanOrEqual(1024)
        ->and(CfbFinalStartObservation::MAX_SERIALIZED_BYTES)->toBe(1024);
});

it('refuses future acquisition changed current facts unsupported versions and oversized wire receipts', function (): void {
    [$source, $payload] = prospectiveCfbClockFixture();
    $hash = new CanonicalPayloadHasher;
    $producer = new CfbFinalStartObservation($hash);
    $receipt = $producer->propose($source, $payload);
    $reader = new CfbEloStartEvidence($producer);
    $source['kickoff_observation'] = $hash->encode($receipt);
    $wrong = $source;
    $wrong['away_score'] = 4;
    expect(fn () => $reader->from($wrong, CfbEloStartEvidence::MODEL, CfbEloStartEvidence::FINGERPRINT))->toThrow(EloAdmissionRefused::class);
    $future = $receipt;
    $future['first_observed_at_utc'] = '2026-09-03T14:00:00.000000Z';
    $future['receipt_hash'] = $hash->hash(array_diff_key($future, ['receipt_hash' => true]));
    expect(fn () => $producer->validateReceipt($source, $future))->toThrow(EloAdmissionRefused::class);
    $source['kickoff_observation'] = $hash->encode(['version' => 3]);
    expect(fn () => $reader->from($source, CfbEloStartEvidence::MODEL, CfbEloStartEvidence::FINGERPRINT))->toThrow(EloAdmissionRefused::class);
    $source['kickoff_observation'] = str_repeat(' ', 1025);
    expect(fn () => $reader->from($source, CfbEloStartEvidence::MODEL, CfbEloStartEvidence::FINGERPRINT))->toThrow(EloAdmissionRefused::class);
});

it('preserves an old first receipt in a fresh unchanged review plan without resampling it', function (): void {
    [$source, $payload] = prospectiveCfbClockFixture();
    $hash = new CanonicalPayloadHasher;
    $producer = new CfbFinalStartObservation($hash);
    $receipt = $producer->propose($source, $payload);
    $source['kickoff_observation'] = $hash->encode($receipt);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-03T14:00:00Z'));
    expect($producer->propose($source, $payload, $receipt))->toBe($receipt);
    $plan = prospectiveCfbPlan($source, $receipt, 'unchanged');
    $before = $plan;
    expect((new CfbFinalStartPlanAdmission($hash, $producer))->validate($plan, $plan['plan_hash']))->toBe($before)
        ->and($plan['items'][0]['proposed_observation'])->toBe($receipt)->and($plan['apply_available'])->toBeFalse();
});

it('rejects stale future mismatching and structurally altered review documents before exposing authority', function (): void {
    [$source, $payload] = prospectiveCfbClockFixture();
    $hash = new CanonicalPayloadHasher;
    $producer = new CfbFinalStartObservation($hash);
    $plan = prospectiveCfbPlan($source, $producer->propose($source, $payload));
    $admission = new CfbFinalStartPlanAdmission($hash, $producer);
    expect($admission->validate($plan, $plan['plan_hash']))->toBe($plan);
    $variants = [];
    $v = $plan;
    $v['created_at_utc'] = '2026-09-03T14:00:00.000000Z';
    $variants[] = $v;
    $v = $plan;
    $v['review_expires_at_utc'] = '2026-09-02T13:59:00.000000Z';
    $variants[] = $v;
    $v = $plan;
    $v['requested_ids'] = [1, 1];
    $variants[] = $v;
    $v = $plan;
    $v['database_target']['secret'] = 'not a supported field';
    $variants[] = $v;
    $v = $plan;
    $v['items'][0]['source']['home_score'] = 8;
    $variants[] = $v;
    $v = $plan;
    $v['apply_available'] = true;
    $variants[] = $v;
    $v = $plan;
    $v['items'][0]['operation'] = 'unchanged';
    $variants[] = $v;
    foreach ($variants as $v) {
        $v = rehashProspectiveCfbPlan($v);
        expect(fn () => $admission->validate($v, $v['plan_hash']))->toThrow(EloAdmissionRefused::class);
    }
    expect(fn () => $admission->validate($plan, str_repeat('a', 64)))->toThrow(EloAdmissionRefused::class);
});

it('reads only a bounded owned private review file and rejects wrong hashes modes symlinks and hardlinks', function (): void {
    [$source, $payload] = prospectiveCfbClockFixture();
    $hash = new CanonicalPayloadHasher;
    $producer = new CfbFinalStartObservation($hash);
    $plan = prospectiveCfbPlan($source, $producer->propose($source, $payload));
    $files = new CfbFinalStartRecoveryPlanFile($hash);
    $reader = new CfbFinalStartRecoveryPlanReader($files, new CfbFinalStartPlanAdmission($hash, $producer));
    $directory = realpath(sys_get_temp_dir()).'/cfb-unwired-reader-'.bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $path = null;
    try {
        $written = $files->write($plan, $directory);
        $path = $written['path'];
        $decoded = json_decode($hash->encode($plan), true, 17, JSON_THROW_ON_ERROR);
        expect(readProspectiveCfbPlan($reader, $path, $written['sha256'], $plan['plan_hash']))->toBe($decoded);
        expect(fn () => readProspectiveCfbPlan($reader, $path, str_repeat('a', 64), $plan['plan_hash']))->toThrow(RuntimeException::class);
        symlink($path, $directory.'/alias');
        expect(fn () => readProspectiveCfbPlan($reader, $directory.'/alias', $written['sha256'], $plan['plan_hash']))->toThrow(RuntimeException::class);
        unlink($directory.'/alias');
        link($path, $directory.'/hard');
        expect(fn () => readProspectiveCfbPlan($reader, $path, $written['sha256'], $plan['plan_hash']))->toThrow(RuntimeException::class);
        unlink($directory.'/hard');
        $opened = fopen($path, 'rb');
        try {
            fread($opened, 1);
            expect(fn () => $reader->read($opened, $path, $written['sha256'], $plan['plan_hash']))->toThrow(RuntimeException::class);
            rewind($opened);
            rename($path, $path.'.retained');
            file_put_contents($path, file_get_contents($path.'.retained'));
            chmod($path, 0600);
            expect(fn () => $reader->read($opened, $path, $written['sha256'], $plan['plan_hash']))->toThrow(RuntimeException::class);
            unlink($path);
            rename($path.'.retained', $path);
        } finally {
            fclose($opened);
        }
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        expect($pair)->toBeArray();
        try {
            expect(fn () => $reader->read($pair[0], $path, $written['sha256'], $plan['plan_hash']))->toThrow(RuntimeException::class);
        } finally {
            fclose($pair[0]);
            fclose($pair[1]);
        }
        chmod($path, 0644);
        expect(fn () => readProspectiveCfbPlan($reader, $path, $written['sha256'], $plan['plan_hash']))->toThrow(RuntimeException::class);
        chmod($path, 0600);
        file_put_contents($path, str_repeat('x', 65537));
        expect(fn () => readProspectiveCfbPlan($reader, $path, hash('sha256', str_repeat('x', 65537)), $plan['plan_hash']))->toThrow(RuntimeException::class);
    } finally {
        foreach (['alias', 'hard'] as $name) {
            if (is_link($directory.'/'.$name) || is_file($directory.'/'.$name)) {
                unlink($directory.'/'.$name);
            }
        }
        if (is_string($path) && is_file($path)) {
            unlink($path);
        }
        rmdir($directory);
    }
});

it('accepts actual no-SQL Game date cast carriers without changing the v1 reader contract', function (): void {
    [$source, $payload] = prospectiveCfbClockFixture();
    $hash = new CanonicalPayloadHasher;
    $producer = new CfbFinalStartObservation($hash);
    $receipt = $producer->propose($source, $payload);
    $previousResolver = Game::getConnectionResolver();
    // Real framework date grammar, but no PDO and no query: plain Unit has no application resolver.
    $resolver = new ConnectionResolver([
        'clock-fixture' => new SQLiteConnection(null),
    ]);
    $resolver->setDefaultConnection('clock-fixture');
    Game::setConnectionResolver($resolver);
    try {
        $game = new Game;
        $game->forceFill([...$source, 'game_date' => CarbonImmutable::parse('2026-09-01T00:00:00Z')]);
        $raw = $game->getAttributes();
    } finally {
        if ($previousResolver === null) {
            Game::unsetConnectionResolver();
        } else {
            Game::setConnectionResolver($previousResolver);
        }
    }
    expect($raw['game_date'])->toBe('2026-09-01 00:00:00');
    $raw['kickoff_observation'] = $hash->encode($receipt);
    $reader = new CfbEloStartEvidence($producer);
    expect($reader->from($raw, CfbEloStartEvidence::MODEL, CfbEloStartEvidence::FINGERPRINT)['utc'])->toBe('2026-09-01T12:00:00Z');
    $raw['kickoff_observation'] = $hash->encode(CfbGameStart::observation('2026-09-01T12:00:00Z', [], 'espn_schedule', '9001'));
    expect($reader->from($raw, 'cfb-elo-2.0.2', 'cfb-elo-verified-source-v2')['utc'])->toBe('2026-09-01T12:00:00Z');
});

it('requires review for carrier repair while preserving an older exact first receipt and rejecting a false no-op', function (): void {
    [$source, $payload] = prospectiveCfbClockFixture();
    $hash = new CanonicalPayloadHasher;
    $producer = new CfbFinalStartObservation($hash);
    $receipt = $producer->propose($source, $payload);
    $source['kickoff_observation'] = $hash->encode($receipt);
    $source['game_date'] = '2026-08-31 00:00:00';
    $source['game_time'] = null;
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-03T14:00:00Z'));
    $plan = prospectiveCfbPlan($source, $receipt);
    $admission = new CfbFinalStartPlanAdmission($hash, $producer);
    expect($producer->propose($source, $payload, $receipt))->toBe($receipt)
        ->and($admission->validate($plan, $plan['plan_hash']))->toBe($plan)
        ->and($plan['items'][0]['proposed_observation']['first_observed_at_utc'])->toBe('2026-09-02T14:00:00.000000Z');
    $wrong = $plan;
    $wrong['items'][0]['operation'] = 'unchanged';
    $wrong = rehashProspectiveCfbPlan($wrong);
    expect(fn () => $admission->validate($wrong, $wrong['plan_hash']))->toThrow(EloAdmissionRefused::class);
    $plan['items'][0]['clock_status'] = 'provider_clock_known_v1';
    $plan = rehashProspectiveCfbPlan($plan);
    expect(fn () => $admission->validate($plan, $plan['plan_hash']))->toThrow(EloAdmissionRefused::class);
});
