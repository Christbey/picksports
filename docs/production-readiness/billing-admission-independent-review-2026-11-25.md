# Independent billing admission review — November 25, 2026

No new actionable regression was identified in the scoped management-response, inactive-tier admission, signature middleware and CSRF changes. This is a source review, not a live Stripe certification. No network requests, application writes or additional test processes were run for this review. Parent-reported focused evidence is 44 tests / 140 assertions; the final integrated run remains owned by the parent.

`manage()` permits both Inertia responses and its actual redirect to plans. Checkout admission consults database tiers even when the configured fallback contains a retired slug: `tierBySlug()` includes inactive records and `is_active` is boolean-cast. Normal model saves/deletes invalidate the shared cache. Config-only tiers retain the existing fallback behavior. Direct SQL changes bypassing model invalidation and concurrent tier retirement after request validation remain existing cache/concurrency boundaries, not a newly claimed transactional sales gate.

The application webhook controller always attaches its signature middleware. Missing/blank configured secret aborts before Cashier dispatch; the installed verifier checks original request bytes and timestamp tolerance. The application-owned route resolves to that controller. The exact `stripe/webhook` CSRF exemption does not exempt subscription checkout, cancellation, resumption or portal paths. Synthetic tests explicitly enable CSRF and cover missing/invalid/expired/modified signatures, a valid signed event, and unsigned browser checkout rejection.

Provider replay/order handling, durable reconciliation, partial role synchronization after Cashier database writes, live endpoint/account/price configuration and a test-mode subscription lifecycle remain open as the owning operations guide states. This review does not certify those behaviors or introduce a durable event ledger.

The companion coverage CSV records exact local hashes and distinguishes complete owning files from bounded bootstrap/checkout-test inspection. Vendor Cashier verifier/controller admission was inspected as supporting code, not repository-owned full-file coverage.
