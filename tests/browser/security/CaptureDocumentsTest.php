<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

uses(TestCase::class);

it('captures built real Laravel Blade documents and headers for isolated browser replay', function () {
    $directory = getenv('PICKSPORTS_CSP_CAPTURE_DIR');
    $origin = getenv('PICKSPORTS_CSP_CAPTURE_ORIGIN');
    expect(app()->environment('testing'))->toBeTrue()
        ->and(DB::connection()->getDriverName())->toBe('sqlite')
        ->and(DB::connection()->getDatabaseName())->toBe(':memory:');
    if (! is_string($directory) || ! is_dir($directory) || is_link($directory)
        || realpath($directory) !== $directory || count(scandir($directory)) !== 2
        || str_starts_with($directory.'/', realpath(base_path()).'/')
        || ! is_string($origin) || preg_match('~\Ahttp://127\.0\.0\.1:[1-9][0-9]{0,4}\z~', $origin) !== 1
        || (int) parse_url($origin, PHP_URL_PORT) > 65535) {
        throw new RuntimeException('Owned CSP document capture requires an empty external directory and loopback origin.');
    }
    expect(is_file(public_path('build/manifest.json')))->toBeTrue()
        ->and(is_file(public_path('hot')))->toBeFalse();
    config(['app.url' => $origin, 'app.asset_url' => null, 'app.debug' => false,
        'inertia.ssr.enabled' => false, 'site_assets.mirror' => false,
        'founding_users.enabled' => false, 'billing.durable.enabled' => false,
        'billing.entitlements.enabled' => false, 'cache.default' => 'array',
        'session.driver' => 'array', 'queue.default' => 'sync', 'mail.default' => 'array']);
    URL::forceRootUrl($origin);
    Http::preventStrayRequests();
    Mail::fake();
    Notification::fake();
    Queue::fake();
    $priorStripe = ApiRequestor::httpClient();
    $denyStripe = new class implements ClientInterface
    {
        public int $calls = 0;

        public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
        {
            $this->calls++;
            throw new RuntimeException('Built CSP fixture forbids Stripe transport.');
        }
    };
    ApiRequestor::setHttpClient($denyStripe);
    $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
    $documents = [];
    $nonces = [];
    $prefetchResponses = [];
    $capture = function (string $path, string $label) use ($origin, &$documents, &$nonces): void {
        $response = $this->get($origin.$path)->assertOk();
        $html = $response->getContent();
        if (! is_string($html) || strlen($html) > 1048576 || ! str_contains($html, '<!DOCTYPE html>')) {
            throw new RuntimeException('Built CSP fixture requires a bounded real Blade HTML document.');
        }
        $headers = [];
        foreach (['Content-Type', 'Content-Security-Policy', 'Content-Security-Policy-Report-Only',
            'Reporting-Endpoints', 'Cache-Control', 'Referrer-Policy', 'X-Content-Type-Options'] as $name) {
            if ($response->headers->has($name)) {
                $headers[$name] = $response->headers->get($name);
            }
        }
        $sensitive = isset($headers['Content-Security-Policy']);
        if ($sensitive) {
            preg_match("/script-src 'self' 'nonce-([^']+)'/", $headers['Content-Security-Policy'], $match);
            expect($match)->toHaveCount(2)->and(strlen(base64_decode($match[1], true)))->toBe(32);
            $nonces[] = $match[1];
            preg_match_all('/<script\b[^>]*>/', $html, $tags);
            expect($tags[0])->not->toBeEmpty();
            foreach ($tags[0] as $tag) {
                expect($tag)->toContain('nonce="'.$match[1].'"');
            }
            expect($html)->not->toContain('id="picksports-tag-manager"');
        }
        $documents[] = ['path' => $path, 'label' => $label, 'headers' => $headers,
            'sensitive' => $sensitive, 'html' => $html];
    };
    try {
        $capture('/', 'public-home-first');
        $capture('/', 'public-home-return');
        for ($i = 1; $i <= 4; $i++) {
            $capture('/login', 'sensitive-login-'.$i);
        }
        $user = User::factory()->create(['name' => 'CSP Fixture User', 'email' => 'csp-fixture@example.test',
            'email_verified_at' => now(), 'age_verified_at' => now()]);
        $this->actingAs($user);
        $capture('/settings/profile', 'sensitive-profile');
        $prefetch = $this->withHeaders(['X-Inertia' => 'true', 'Purpose' => 'prefetch'])
            ->get($origin.'/settings/profile')->assertStatus(409);
        $prefetchResponses['/settings/profile'] = ['status' => 409,
            'headers' => ['X-Inertia-Location' => $prefetch->headers->get('X-Inertia-Location')],
            'body' => $prefetch->getContent()];
        $this->flushHeaders();
        expect(count(array_unique($nonces)))->toBe(count($nonces))->and($nonces)->toHaveCount(5)
            ->and($denyStripe->calls)->toBe(0);
        Http::assertNothingSent();
        $encoded = json_encode(['scope' => 'Real Laravel HTML/header snapshots; no live server, auth mutation or provider qualification.',
            'origin' => $origin, 'documents' => $documents, 'prefetchResponses' => $prefetchResponses], JSON_THROW_ON_ERROR);
        if (strlen($encoded) > 8388608 || file_put_contents($directory.'/documents.json', $encoded, LOCK_EX) !== strlen($encoded)) {
            throw new RuntimeException('Owned CSP capture output refused.');
        }
        chmod($directory.'/documents.json', 0600);
    } finally {
        ApiRequestor::setHttpClient($priorStripe);
        URL::forceRootUrl(null);
    }
});
