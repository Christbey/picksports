<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified as FrameworkEnsureEmailIsVerified;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureEmailIsVerified
{
    public function handle(Request $request, Closure $next, ?string $redirectToRoute = null): Response
    {
        if (app()->environment('local') && $request->user() !== null) {
            return $next($request);
        }

        return app(FrameworkEnsureEmailIsVerified::class)->handle($request, $next, $redirectToRoute);
    }
}
