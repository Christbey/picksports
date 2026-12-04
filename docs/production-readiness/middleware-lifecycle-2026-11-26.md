# Middleware lifecycle review — November 26, 2026

Six remaining middleware files were read completely: timing, onboarding, API transport, appearance, shared Inertia props and last-active recording. The [receipt](middleware-lifecycle-2026-11-26-coverage.csv) binds exact files and scope; the provider-list entry is a targeted registration review, not certification of every provider.

## Fixed timing listener retention and log paths

`AddServerTiming` previously registered a query callback per request and retained its captured counters in an application/event dispatcher that could outlive the request. Three requests reproducibly added three listeners. Its slow-request context also used the raw request path, which can contain password-reset/payment credentials. The two [before regressions](server-timing-before-2026-11-26.json) failed (five assertions): listener count drift and the expected credential-free route-template context.

One boot-time provider listener now resolves a scoped collector at event time. Active measurements contain only a count/duration; middleware removes them in `finally`, including downstream exceptions. Nested middleware measurements count their own queries and include child queries in the outer count. Inactive scopes record nothing. The listener captures no request, SQL bindings or scoped collector. Slow logs keep the route name and route template (or null for an unmatched route), never the raw URL path/query. Existing header shape/query count is preserved.

[Three focused tests](server-timing-after-2026-11-26.json) passed ten assertions. [Integration checks](server-timing-integration-2026-11-26.json) passed **32 tests / 266 assertions** in 2.33 seconds, including the existing MLB query budget, API transport, onboarding, impersonation and activity tests. Exact five-file Pint passed. Runs used the earlier private 5,503-file checkpoint plus [declared runtime/test overlays](server-timing-test-overlays-2026-11-26.json), cloned unchanged dependencies, synthetic environment and SQLite memory database. They do not certify the later moving source. Actual Octane deployment/load acceptance remains separate; this removes the demonstrated per-request registration in the source.

## Other reviewed boundaries

Onboarding allows guests and completed users, and preserves its onboarding/logout exceptions. API transport delegates v2-only normalization to its reviewed response boundary. Appearance is passed as an escaped Blade class comparison, not raw markup. Inertia explicitly handles nullable users, resolved tier access and impersonator summary; full User/billing classification remains in its own reviews. Last-active recording is intentionally approximate with a five-minute cache gate; concurrent misses can cause extra writes, so it is not a precise audit trail. Existing named authentication/impersonation/activity tests were retained. No new behavior change was established for these five files.
