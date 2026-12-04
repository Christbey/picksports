# Scoped Sanctum API admission — November 25, 2026

Scope: independently reproduce and fix bearer-token ability enforcement in API v2 authentication. No production access, token minting against production, real provider request, approval change or deployment occurred. Test credentials are synthetic and local.

## OQ-19 — P1: scoped Sanctum bearer tokens bypassed method abilities

`app/Http/Middleware/AuthenticateApiV2Client.php` already enforced Passport OAuth mobile:read/mobile:write scopes, but never checked Sanctum PersonalAccessToken abilities. The native DeviceSessionTokenService issues scoped Sanctum tokens with those same ability names; TokenAuthService issues legacy wildcard tokens.

A real read-only token issued through DeviceSessionTokenService authenticated an admin POST to `/api/v2/admin/nba/games/{game}/analysis/retry`: pre-fix response was **202 instead of 403**. A write-only token also read `/api/v2/auth/me`: **200 instead of 403**. These failures were reproduced in HTTP feature tests with queue fakes and outbound HTTP forbidden. There was no paid call or real job execution. The remaining six initial compatibility/expiry cases passed before the fix.

The middleware now requires mobile:read on safe methods and mobile:write on mutations for a PersonalAccessToken accompanying a bearer request. It delegates wildcard evaluation to Sanctum's can method. A missing ability returns the standard API error envelope, status 403 and code insufficient_token_scope. Passport's existing branch/error code remains unchanged. Application sessions and Sanctum TransientToken retain session authorization; a token ability does not grant admin, entitlement or ownership permission. Existing no-header authentication test doubles remain available without pretending that a mock is a real bearer request.

## Verification

New feature tests use real locally issued native tokens and actual protected admin retry routes. They cover read-only GET admission / POST refusal; missing read ability; scoped write admission; legacy wildcard admission; ordinary and TransientToken application sessions; revoked and expired tokens; and a non-admin with write ability still refused. Queue assertions and Http::preventStrayRequests ensure admission tests do not generate research or make provider calls.

Existing GameAnalysisRetryEndpointTest, NativeOAuthConfigurationTest, NativeDeviceSessionApiTest and AuthEndpointAliasTest were also run to preserve authorization, Passport checks, native token flows and legacy login/logout behavior. Final combined focused result (scope, retry, OAuth, native device sessions, auth aliases and legacy retirement): **39 tests / 255 assertions passed**, 3.21 seconds. The parent owns the final broad-suite evidence. Scoped Pint passed. API v2 reference documentation now states both token families' method-ability contract. This is a targeted authorization fix, not proof of every route/security behavior or browser CSRF validation.

## Read-only route inspection

The reviewed shared research GET controller calls GameResearchService::forGame and CurrentPredictionReview::forGame, not assess, queue dispatch or the review runner. Retry POST routes are protected by v2.auth, admin and write throttling, and explicit jobs revalidate requester eligibility. The existing NFL retry additionally uses a per-game admission lock. These source observations do not imply every API GET is free of ancillary authentication/activity metadata writes, nor do they certify every route or provider boundary.
