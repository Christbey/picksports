# Frontend and API production-readiness scope

Review date: November 24, 2026, America/Chicago. This is a targeted source review and a complete inventory of the assigned source roots, not a declaration that every file has been semantically reviewed or production certified. The initial review was read-only. Bounded application remediations are recorded below. No production data, credentials, provider schedules or deployment settings were changed.

## Coverage and evidence

[File coverage](frontend-api-coverage.csv) records 983 existing tracked and nonignored untracked files: 274 under `app/Http`, 681 under `resources`, 15 under `frontend`, and 13 route files excluding `routes/console.php`. Each has a SHA-256 to tie review status to the inspected content. Twenty-three have `reviewed` status for targeted static review, one has `inspected_excerpt`, and the remaining 959 are only `inventoried`. Even `reviewed` does not imply complete security, visual, browser or production verification. Generated Wayfinder files and dependency/build directories are excluded; the owning sources must be reviewed instead.

[Route inventory](route-inventory.csv) was generated from local `artisan route:list --json --except-vendor` under an explicit testing/SQLite-memory environment. It contains 274 application routes, including 89 API v2 routes and 73 routes accepting mutation methods. Middleware is captured, but individual routes are still `inventoried`: no live HTTP request or exhaustive authorization matrix was performed. Framework/vendor routes are deliberately excluded from this file and need separate integration coverage for Fortify, Passport, Cashier and Sanctum.

Read project engineering instructions and applied `.claude/skills/sports-contract-reviewer/SKILL.md`. Focused paths examined were API transport/authentication, sport access gating, prediction list/detail/controller contracts, composite game pages, research disclosure/retry, user-bet writes/export, group ownership/writes and standalone frontend login/session/navigation.

Validation performed locally:

- `npm run typecheck`: passed.
- `npm run frontend:typecheck`: passed.
- Local route registration: passed and inventoried.

No browser accessibility, screen-size, full frontend regression suite, complete PHP API suite, OpenAPI regeneration comparison or authenticated production probe was run by this review. The current working tree already contains substantial unrelated modifications; these reports do not establish a deployable release identity.

## Verified findings and required work

### FA-01 — P1: mutation recovery and idempotency are not atomic (partially remediated)

Baseline evidence: `app/Http/Middleware/EnsureIdempotentApiRequest.php:89-108` deletes the idempotency receipt when downstream execution throws or returns 5xx, and writes the successful response receipt only after execution. `app/Http/Controllers/Api/GroupController.php:35-46` creates a group and then attaches the owner in separate database operations without a transaction. A failure between these writes leaves an owned group without its owner membership; the deleted receipt allows a retry with the same key to create another group. A failure after a successful business write but before receipt persistence can likewise leave an ambiguous operation. The browser's automatic same-key retry in `resources/js/composables/useApiClient.ts:165-178` makes recovery semantics an actual contract, not merely an internal optimization.

Required work: define durable operation state and transaction boundaries for every route using `v2.idempotent`; group creation and owner membership must commit or roll back together. Preserve auditable failed/ambiguous outcomes and provide safe reconciliation for interrupted requests. External side effects require an outbox/provider idempotency design rather than assuming a database transaction can undo them. Do not fix this by blindly wrapping every request, including network work, in a long transaction.

Acceptance: failure injected after business persistence, after membership write, before receipt save, and on process interruption; same-key retries either replay the original result or safely reconcile exactly one operation. Different-payload key reuse stays 409. Concurrent requests cannot duplicate effects. Run these cases against the production database engine on a disposable database, as well as normal unit/feature tests. Identify/document all 73 mutation routes, including which deliberately do not use this middleware.

### FA-02 — P2: CSV export does not neutralize spreadsheet formulas (code remediation tested)

Baseline evidence: `app/Http/Controllers/BetTrackerController.php:174-186` exports `selection_label`, `odds` and `notes` directly with `fputcsv`. `app/Http/Requests/BetTrackerStoreRequest.php:25-32` accepts arbitrary string content in those fields. CSV quoting escapes delimiters but does not prevent spreadsheet formula interpretation. Exposure is currently the exporting user's data; no cross-user export was demonstrated.

Required work: create an explicit CSV text-cell policy for user-originated values, neutralizing leading formula markers and control/whitespace variants while preserving ordinary positive/negative American odds in a safe documented format. Apply the same policy to any other export discovered during the full sweep.

Acceptance: export with `=`, `+`, `-`, `@`, tab, carriage-return and leading-space inputs remains inert when opened in the supported spreadsheet clients; ordinary notes, Unicode and line breaks round-trip. Preserve ownership filtering and streaming behavior. Add regressions to `tests/Feature/BetTrackerTest.php` for both web and API exports.

### FA-03 — P2: malformed successful HTTP responses collapse into missing data (transport remediation tested)

Baseline evidence: `resources/js/composables/useApiClient.ts:75-82` returns null for every successful non-JSON response except the explicit 204 handling. Thus a proxy login page or HTML 200 is indistinguishable at the transport layer from intentional no-content. Some consumers explicitly reject null, but behavior depends on each caller and can become an empty board or generic unavailable state.

Required work: distinguish expected 204 from an unexpected content type/response envelope. Define a typed transport/protocol error preserving request ID and status; consumers should show a recoverable error and retain valid prior data. Establish handling for JSON media types actually supported by the API, rather than accepting arbitrary success bodies.

Acceptance: exercise 200 HTML, empty 200, invalid JSON, JSON with wrong envelope, 204, expired session/401, forbidden/403, throttle/429, timeout, abort and 5xx. An unexpected response must never render as a valid empty slate or no prediction. Account context/login must still recover and cancellation must remain silent.

### FA-04 — P2 hardening: security policies are observability-only

Evidence: `app/Http/Middleware/AddSecurityHeaders.php:28-57` emits only `Content-Security-Policy-Report-Only` and `Integrity-Policy-Report-Only`; script directives include `unsafe-inline`. This is a verified defense-in-depth limitation, not evidence of an exploitable XSS vulnerability. Existing HSTS, frame policy and content-type headers are useful controls.

Required work: review real violation reports and each analytics/ad/bootstrap dependency; migrate owned inline scripts to nonce/hash or external assets; choose and document an enforced baseline that preserves required product behavior. Stage enforcement against a representative release and test cross-origin standalone frontend operation separately. Do not simply flip report-only to enforced and break payments, passkeys, analytics or assets.

Acceptance: browser smoke tests verify login/2FA/passkeys, subscription checkout/webhook flows, game boards, third-party embeds and lazy assets under enforcement. Intentional hostile inline-script/frame probes are blocked. Production response headers are recorded without credentials or customer data.

## Full remaining scope and acceptance gates

### FA-W1 — Account, authorization and billing boundaries (P0 release gate)

For every route, record owner, audience, authentication method, CSRF expectations, authorization policy, rate limit, idempotency and side effects. Test guest, unverified, incomplete-onboarding, free, paid, each sport entitlement, admin, expired/revoked token, read-only OAuth token and a second user's identifiers. Include vendor auth/payment routes absent from the application-only inventory. Trace session logout, logout-all, device refresh/revocation, passkeys and recovery, account deletion, impersonation and subscription changes. Confirm signed Stripe webhooks, replay behavior and event ordering in an isolated integration environment. No bypass or leak is asserted merely from an unreviewed route.

Done: every route has at least one normal-path test and relevant denial cases; user-owned data cannot be read/modified cross-account; documented role/tier/scope expectations agree with runtime middleware and resources.

### FA-W2 — Multi-sport data and user-facing meaning (P0/P1)

Trace every output from owning producer through query/resource, TypeScript type, composable, rendered page and grading. Cover NFL, NBA, MLB, CFB, CBB, WCBB and WNBA independently; do not infer parity from shared names. Verify season type, pagination, timezone/DST, pregame cutoff, postponed/cancelled/final/live states, ties/zero scores, market signs, no quotes/stale quotes, canonical versus imported/legacy identity, withheld permission fields and research applicability. Composite `/games/{game}/page` currently intentionally supports only NFL/MLB (`SportGamePageController.php:39-44`); document the capability and verify other sports use the correct independent loaders rather than treating 404 as missing data.

Done: the same forecast identity, displayed pick/line and outcome appear on boards, dashboard, game detail, alerts, exports and historical grading. Missing data, restricted data, stale data, access failure and valid no-bet are visibly distinct. All pages consume complete required pagination. Provenance/timestamps reach the user where they materially affect interpretation.

### FA-W3 — Complete UI, interaction and accessibility pass (P1)

Review every inventoried page/component/composable, including auth, subscription, admin, settings, brackets, futures, props, tracker, emails and the standalone frontend. Record parent/child ownership and dead/unused code. Exercise mobile and desktop layouts, keyboard-only use, focus management, modal escape, accessible labels/table structure, contrast, reduced motion, validation, slow/failing requests, retries and stale response cancellation. Ensure loading and error messages are announced. Test initial navigation, refresh, back/forward and expired sessions in both applications.

Done: each page has a visual/accessibility checklist and reproducible browser evidence; all critical flows pass a maintained smoke suite. Automated accessibility checks supplement manual keyboard review. Standalone frontend hosting fallback, API origin/CORS/cookie/CSRF and CSP behavior are verified on the actual target origins.

### FA-W4 — Contract documentation and drift prevention (P1)

Complete route coverage CSV with explicit status and evidence links. Confirm OpenAPI covers all supported filters, errors, envelopes, nullable/withheld values and sport capabilities. Generate contract snapshots from actual responses using representative factories. Confirm hand-written TypeScript types match serialized resources. Document which auth routes belong to web versus token API and how first-party cookie access differs from developer/mobile tokens.

Done: committed OpenAPI matches generation; contract tests include all registered routes or a documented intentional exclusion; primary/standalone typechecks, builds and frontend/PHP tests pass on the exact reviewed commit. Release evidence states actual test counts and remaining failures rather than inheriting prior dated claims.

## Execution order and handoff

1. Freeze the candidate release identity and preserve pre-existing work.
2. Resolve FA-01, then FA-02/FA-03 with focused regressions; harden FA-04 in a staged browser-verified change.
3. Complete route authorization and data-meaning matrices before adding new product capabilities.
4. Sweep all remaining `inventoried` files in bounded batches, updating hashes and evidence. Mark deleted/generated files explicitly rather than silently dropping them. Re-review files whose hash changes.
5. Run complete local/CI acceptance, then authenticated read-only production checks against the chosen deployment and configured origin; verify controlled writes in a disposable environment.
6. Close only with zero unexplained route/file coverage gaps and explicit evidence for each readiness gate. This report alone does not satisfy that condition.

## Remediation completed during this pass

FA-02 code remediation is implemented in `BetTrackerController::csvText`: formula-leading user text (including whitespace/control prefixes) receives a leading apostrophe; plain numeric odds retain their existing representation. Stored values are unchanged. Regression coverage exercises eight formula/control variants, Unicode/multiline CSV round-tripping and account isolation. `tests/Feature/BetTrackerTest.php` passed **25 tests / 121 assertions**, and scoped Pint passed. Actual Excel/LibreOffice opening behavior remains an explicit acceptance check; source-level mitigation and CSV regression checks are not a claim of browser or spreadsheet-client certification. FA-01 durable idempotency/recovery and FA-04 security-policy enforcement remain scope items.

FA-01 bounded remediation: `GroupController::store` now commits the group and owner membership together. A database trigger fault injected into the membership insert proves no orphan group remains, and retrying with the same idempotency key creates one group and one owner membership. Group and API write-safety suites passed **14 tests / 124 assertions**. This does **not** solve the broader committed-write/receipt-save crash window or external side effects; those remain P1 scope. The failure-injection test uses the configured SQLite-memory test engine; production-engine acceptance remains outstanding.

FA-03 transport remediation: successful unexpected media types and malformed/empty JSON now raise `ApiProtocolError`, carrying the original HTTP status, request ID and a stable reason code. Explicit 204 still returns null. JSON media types with parameters and application `+json` suffixes are accepted; aborts and HTTP error behavior are preserved. Regressions verify malformed reads and writes do not retry, preventing ambiguous mutation duplication after a protocol error. Transport, board, pagination and research frontend suites passed **56 tests**. Runtime validation of every endpoint envelope remains FA-W4 work.

Scoped Pint, scoped Prettier and `git diff --check` passed for these remediation files.


## November 25 follow-up

FA-01 now has a bounded durable local-database implementation, classified route matrix, additive migration, crash/retry tests and coordinated-cutover requirements. See [the dated idempotency record](api-idempotency-2026-11-25.md) for current evidence and remaining external-effect/legacy-outcome boundaries. The earlier FA-01 discussion above is baseline evidence and is superseded only for the 14 admitted keyed same-connection operations.
