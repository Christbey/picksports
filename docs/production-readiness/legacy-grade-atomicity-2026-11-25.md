# Legacy prediction grading atomicity — November 25, 2026

## Verified behavior and correction

The seven legacy forecast graders share `AbstractGradePredictions`. Before this correction, it selected only STATUS_FINAL and committed prediction grading fields before its separate evaluation recorder completed. The new regression suite demonstrated **8 failures / 30 passes / 98 assertions** against the original code: seven FULL_TIME admissions failed, and an injected recorder that wrote evaluation evidence then threw left the prediction graded. An initial fixture attempt omitted required team identities; those setup failures were corrected before the behavioral baseline was recorded.

The shared query now uses `GameData::finalStatuses()` and retains nonnull home/away admission. Each candidate grades in its prediction connection transaction: game first and prediction second are reloaded with locking reads, then current final status, scores, ungraded state and unchanged game identity are checked again. The WNBA clock and90-minute minimum age admission is reapplied from the locked game. Calculation, sport-specific supplementary updates, prediction grade and evaluation receipt share the transaction. A recorder failure rolls them back together; a retry remains eligible. Aggregate statistics include only rows that completed the transaction; an entirely skipped collection returns the existing empty summary.

All seven sport wrappers were read completely and preserved. WNBA's existing clock/date aliases are supplied from the locked current game and removed before saving; they are not persisted as prediction columns. Its original early filter remains a conservative candidate filter. MLB frozen-total and CBB ATS conventions are unchanged; CFB supplementary snapshot updates participate in the transaction. No probability, approval or market-selection policy changed.

## Verification

Final focused run: **48 tests / 169 assertions passed**, covering the new legacy grading regressions, existing WNBA and CBB grading suites, and the finalization listener suite. New cases cover seven sports × both final states, each missing score and nonfinal status across sports, recorder-write-then-throw rollback followed by successful/idempotent retry, WNBA full-time nonfinal clock/young game refusal, and deterministic game changes after initial candidate selection (new scores used; nonfinal status stays pending). Scoped Pint and `git diff --check` passed.

These checks use SQLite memory. Root owns final integrated PHP and private disposable MySQL validation; this report does not claim a newly executed independent MySQL concurrency test. No database outside the isolated test target or network/provider operation was used. Source is frozen after the focused pass pending independent review.

## Correction history and rollout boundary

Already graded legacy predictions remain excluded: this patch neither rewrites old grades nor repairs historical missing evaluation rows automatically. A later explicit design must choose durable authoritative result/stat revision fingerprints, preserve original grade/provenance and append correction receipts, define current-versus-historical readers and consistent locking, then offer bounded opt-in repair/backfill with dry-run counts and an owner. Missing old evidence cannot safely be reconstructed by silently treating today's state as the original observation. Prop corrections and settlement corrections are separate owning paths; this patch does not claim universal seven-sport settlement or prop support.

## Coverage and external state

The [dated hash receipt](legacy-grade-atomicity-coverage-2026-11-25.csv) is preserved; [the normalized coverage ledger](legacy-grade-atomicity-coverage.csv) carries the same status/depth/hash rows for final inventory ingestion. The owning codebase reference now documents paired grading writes and both final statuses.

Historical correction/repair remains open as described above. External/distributed-cache behavior, deployed worker timeouts/leases, configuration-cache propagation and public/proxy cache invalidation after corrected canonical grades are separate operational gates; local database atomicity does not certify those external systems. No cached runtime configuration or external cache was read, invalidated or reconfigured for this change. Public dependency advisory egress remains separately blocked pending explicit metadata consent.
