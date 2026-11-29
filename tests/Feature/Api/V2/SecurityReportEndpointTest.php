<?php

use App\Http\Middleware\AddSecurityHeaders;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

class SecurityReportTestCsrfMiddleware extends ValidateCsrfToken
{
    protected function runningUnitTests(): bool
    {
        return false;
    }
}

test('browser security headers advertise only v2 reporting endpoints', function () {
    $response = app(AddSecurityHeaders::class)->handle(Request::create('/'), fn () => response('ok'));
    expect($response->headers->get('Reporting-Endpoints'))->toBe('csp="/api/v2/security/reports/csp", integrity="/api/v2/security/reports/integrity"');
});

test('browser font policy recognizes the Instrument Sans assets referenced by Bunny Fonts', function () {
    $response = app(AddSecurityHeaders::class)->handle(Request::create('/'), fn () => response('ok'));
    $fontDirective = collect(explode('; ', $response->headers->get('Content-Security-Policy-Report-Only')))
        ->sole(fn (string $directive) => str_starts_with($directive, 'font-src '));

    expect(explode(' ', $fontDirective))->toBe([
        'font-src',
        "'self'",
        'data:',
        'https://fonts.bunny.net',
        'https://cdn.jsdelivr.net/fontsource/fonts/instrument-sans@5.3.0/',
    ]);
});

test('browser security policy reports form and frame destinations outside the Meta Pixel endpoint', function () {
    $response = app(AddSecurityHeaders::class)->handle(Request::create('/'), fn () => response('ok'));
    $directives = collect(explode('; ', $response->headers->get('Content-Security-Policy-Report-Only')))
        ->mapWithKeys(function (string $directive): array {
            [$name, $sources] = explode(' ', $directive, 2);

            return [$name => explode(' ', $sources)];
        });
    $pixelEndpoint = 'https://www.facebook.com/tr/';

    expect($directives['form-action'])->toBe(["'self'", $pixelEndpoint])
        ->and(collect($directives['frame-src'])->filter(fn (string $source) => str_contains($source, 'facebook.com'))->values()->all())->toBe([$pixelEndpoint])
        ->and($response->headers->has('Content-Security-Policy'))->toBeFalse();
});

test('browser reports remain public throttled and CSRF exempt after migration', function (string $report, string $message) {
    config(['sanctum.stateful' => ['localhost'], 'sanctum.middleware.validate_csrf_token' => SecurityReportTestCsrfMiddleware::class]);
    Log::spy();
    $this->withHeaders(['Origin' => 'http://localhost'])->postJson("/api/v2/security/reports/{$report}", [
        ['type' => $report, 'body' => ['blockedURL' => 'https://example.com/script.js']],
    ])->assertOk()->assertJsonPath('ok', true)->assertHeader('X-Request-ID');
    Log::shouldHaveReceived('warning')->once()->with($message, Mockery::on(fn (array $context) => $context['payload'][0]['type'] === $report));
    $route = Route::getRoutes()->getByName("v2.security.reports.{$report}");
    expect(collect($route->gatherMiddleware())->contains(fn ($middleware) => str_starts_with($middleware, 'throttle:')))->toBeTrue();
})->with([['csp', 'CSP report received.'], ['integrity', 'Integrity policy report received.']]);

test('integrity reports suppress retries while preserving distinct reports and expiry', function () {
    Log::spy();
    $report = ['type' => 'integrity-violation', 'age' => 0, 'body' => [
        'documentURL' => 'https://example.com/dashboard',
        'blockedURL' => 'https://example.com/build/assets/app.js',
        'destination' => 'script',
        'reportOnly' => true,
    ]];
    $retry = [...$report, 'age' => 100, 'attempts' => 1];
    $other = $report;
    $other['body']['blockedURL'] = 'https://example.com/unexpected.js';

    $endpoint = '/api/v2/security/reports/integrity';
    $this->postJson($endpoint, [$report, $retry, $other])->assertOk();
    $this->postJson($endpoint, [$retry])->assertOk();
    Log::shouldHaveReceived('warning')->with('Integrity policy report received.', Mockery::on(
        fn (array $context) => $context['payload'] === [$report, $other],
    ))->once();

    $this->travel(61)->seconds();
    $this->postJson($endpoint, [$retry])->assertOk();
    Log::shouldHaveReceived('warning')->with('Integrity policy report received.', Mockery::on(
        fn (array $context) => $context['payload'] === [$retry],
    ))->once();
});

test('integrity reporting survives a cache failure', function () {
    Log::spy();
    Cache::shouldReceive('add')->once()->andThrow(new RuntimeException('Cache unavailable'));
    $report = ['type' => 'integrity-violation', 'body' => [
        'documentURL' => 'https://example.com/',
        'blockedURL' => 'https://example.com/unexpected.js',
    ]];

    $this->postJson('/api/v2/security/reports/integrity', [$report])->assertOk();
    Log::shouldHaveReceived('warning')->with('Integrity policy report received.', Mockery::on(
        fn (array $context) => $context['payload'] === [$report],
    ))->once();
});

test('sensitive HTML enforces a fresh nonce without relaxing inline script execution while public policy remains report only', function () {
    $middleware = app(AddSecurityHeaders::class);
    $request = Request::create('/login');
    $request->setRouteResolver(fn () => (new Illuminate\Routing\Route(['GET'], 'login', fn () => null))->name('login'));
    $response = $middleware->handle($request, fn () => response('<!doctype html><title>Synthetic sensitive document</title>', 200, ['Content-Type' => 'text/html']));
    $nonce = $request->attributes->get(AddSecurityHeaders::NONCE_ATTRIBUTE);
    expect(is_string($nonce))->toBeTrue()->and(strlen(base64_decode($nonce, true)))->toBe(32);
    $policy = $response->headers->get('Content-Security-Policy');
    expect($policy)->toContain("script-src 'self' 'nonce-{$nonce}'", "script-src-attr 'none'", "connect-src 'self'")
        ->and(preg_match('/script-src(?:-elem)?[^;]*unsafe-inline/', $policy))->toBe(0)
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
    $public = Request::create('/');
    $public->attributes->set(AddSecurityHeaders::NONCE_ATTRIBUTE, $nonce);
    $publicResponse = $middleware->handle($public, fn () => response('public', 200, ['Content-Type' => 'text/html']));
    expect($public->attributes->get(AddSecurityHeaders::NONCE_ATTRIBUTE))->toBeNull()
        ->and($publicResponse->headers->has('Content-Security-Policy'))->toBeFalse()
        ->and($publicResponse->headers->has('Content-Security-Policy-Report-Only'))->toBeTrue();
});

test('a persistent Vite instance resolves each sensitive request nonce without retaining a singleton nonce', function () {
    $vite = app(Vite::class);
    $priorHotFile = $vite->hotFile();
    $priorRequest = app('request');
    $priorSingletonNonce = $vite->cspNonce();
    $hotFile = tempnam(sys_get_temp_dir(), 'sensitive-csp-hot-');
    expect($hotFile)->not->toBeFalse();
    // Tag generation only: no server or HTTP request is created.
    file_put_contents($hotFile, 'http://127.0.0.1:9876');
    $vite->useHotFile($hotFile);
    $nonces = [];
    try {
        foreach ([1, 2] as $iteration) {
            $request = Request::create('/login');
            $request->setRouteResolver(fn () => (new Illuminate\Routing\Route(['GET'], 'login', fn () => null))->name('login'));
            Illuminate\Support\Facades\Request::swap($request);
            $response = app(AddSecurityHeaders::class)->handle($request, function () use ($vite) {
                return response($vite(['resources/js/app.ts'])->toHtml(), 200, ['Content-Type' => 'text/html']);
            });
            $nonce = $request->attributes->get(AddSecurityHeaders::NONCE_ATTRIBUTE);
            preg_match_all('/<script\b[^>]*>/', $response->getContent(), $tags);
            expect($tags[0])->toHaveCount(2);
            foreach ($tags[0] as $tag) {
                expect($tag)->toContain('nonce="'.$nonce.'"');
            }
            expect($vite->cspNonce())->toBe($priorSingletonNonce);
            $nonces[] = $nonce;
        }
        expect($nonces[1])->not->toBe($nonces[0]);
        $request = Request::create('/');
        Illuminate\Support\Facades\Request::swap($request);
        app(AddSecurityHeaders::class)->handle($request, fn () => response('public'));
        expect($vite(['resources/js/app.ts'])->toHtml())->not->toContain('nonce=');
    } finally {
        Illuminate\Support\Facades\Request::swap($priorRequest);
        $vite->useHotFile($priorHotFile);
        unlink($hotFile);
    }
});

test('a sensitive Inertia transition requests a full document navigation before rendering the destination', function () {
    $priorRequest = app('request');
    $request = Request::create('/login', 'GET', [], [], [], ['HTTP_X_INERTIA' => 'true']);
    $request->setRouteResolver(fn () => (new Illuminate\Routing\Route(['GET'], 'login', fn () => null))->name('login'));
    Illuminate\Support\Facades\Request::swap($request);
    $rendered = false;
    try {
        $response = app(AddSecurityHeaders::class)->handle($request, function () use (&$rendered) {
            $rendered = true;

            return response('must not render the XHR destination');
        });
        expect($response->getStatusCode())->toBe(409)
            ->and($response->headers->get('X-Inertia-Location'))->toBe($request->fullUrl())
            ->and($rendered)->toBeFalse();
    } finally {
        Illuminate\Support\Facades\Request::swap($priorRequest);
    }
});
