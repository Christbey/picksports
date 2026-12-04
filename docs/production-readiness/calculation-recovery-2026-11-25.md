# Native calculation recovery and publication serialization

Date: November 25, 2026. Target: current local worktree. No production mutations, provider calls, forecast refresh or deployment was performed by this implementation. Parent review coordinates disposable MySQL execution; this document distinguishes implemented controls from verified environments.

## Result and boundaries

Native runs retain their unique idempotency key and one-prediction-per-run identity. Failed work can retry after a cooldown; abandoned work can be reclaimed after its lease expires. Each execution has a durable attempt record and unique owner token. Late success and failure from a previous owner cannot replace the newer result. Publication acquires the shared canonical event lock before any prediction row locks and retains the monotonic revision admission added on November 24. Its higher-revision admission is a locking/current read, and kickoff checks use the locked current event; these must not use a potentially older MySQL REPEATABLE READ snapshot. Revision allocation also uses a locking/current read.

These changes cover BE-01 and the source implementation portion of publication serialization. They do not add durable after-commit delivery, prove a production database healthy, promote prediction models, or establish predictive profitability. Those have separate acceptance gates.

## Files and ownership

| File | Purpose |
| --- | --- |
| `app/Services/Predictions/CalculationRunRecovery.php` | Event/run/attempt claims, cooldown/cap policy, legacy audit bootstrap, lease fencing and owned failure persistence |
| `app/Services/Predictions/PredictionLifecycleOrchestrator.php` | Uses the claim; calculates outside locks; fences persistence and records success atomically with markets/run |
| `app/Services/Predictions/PredictionPublisher.php` | Event-first lock before candidate/current publication locks |
| `app/Models/CalculationRun.php` | Attempt relationship; existing run identity and successful-run immutability remain |
| `app/Models/CalculationRunAttempt.php` | Typed attempt status/timestamps, immutable execution identity/lease and terminal audit rows through Eloquent |
| `database/migrations/2026_11_25_010000_create_calculation_run_attempts.php` | Additive attempt table; existing tables/constraints are unchanged; refuses destructive down migration |
| `config/prediction_lifecycle.php`, `.env.example` | Bounded recovery policy defaults and disabled legacy-running recovery admission |
| `tests/Feature/Predictions/CalculationRunRecoveryTest.php` | Recovery, legacy, cutoff, fencing, audit and event-lock ordering regressions |
| `tests/Integration/MySql/CalculationRecoveryConcurrencyTest.php` | Actual independent-process claim/reclaim/publication races on disposable MySQL only |
| `tests/Fixtures/calculation-concurrency-worker.php` | Guarded subprocess with bounded barriers and no provider/job work |
| `docs/model-lifecycle.md` | Operating semantics, prerequisites and recovery boundaries |

## State and locking contract

Every claim/persistence/failure path acquires locks in the same order: canonical event → calculation run → latest attempt. Publication acquires event → candidate prediction → current publication. The event is a stable serialization row even when no attempt or current publication exists. Calculators run outside these transactions; the lease, not a long database lock, owns their work.

New attempts start `running`, have consecutive per-run numbers and unique UUID owner tokens. A successful attempt records its output hash in the same transaction that inserts the canonical prediction/markets and marks the run successful. A failed attempt retains failure class/message and completion time. An expired attempt is marked `abandoned` before a later attempt begins; abandonment remains committed even when the attempt cap prevents another claim. Terminal audit records cannot be changed/deleted through Eloquent; direct SQL/query-builder bypasses remain an operational authorization concern, as with the existing immutable forecast models.

Persistence and failure handling verify the latest attempt ID, token, running status and unexpired lease while holding the shared locks. An expired worker cannot write even when nobody has reclaimed it yet. A stale worker that throws after another attempt succeeds cannot overwrite that success. Repeated calls reuse an already successful run without executing a new calculator or consuming another attempt.

Defaults are three attempts, a 300-second lease and 60-second failed-attempt cooldown, read through `config('prediction_lifecycle.calculation_recovery.*')`. Bounds are 1–10 attempts, 30–3,600 seconds per lease and 0–3,600 seconds cooldown. A new scheduler invocation is needed to retry; this is not an unbounded internal retry loop. There is no lease renewal: an unusually slow calculator that exceeds the configured duration loses ownership. Measure normal calculator duration before adjusting policy.

## Cutoff and historical behavior

New claims and results for `phase=pregame` require a non-null, future start time read from the locked current event. Event rescheduling during calculation is rechecked before persistence. Existing snapshot safety checks still require captured/source availability no later than its frozen evidence cutoff.

The snapshot evidence cutoff is not used as a worker lease deadline: some builders use the capture instant as their evidence cutoff, which would expire immediately during normal work. Execution admission uses the event's current start time. No new post-start pregame draft is generated merely by requesting `publish=false` or choosing a past `effectiveAt`. `effectiveAt` selects the historically effective calculation release; it does not override execution admission.

Repository canonical commands already select future scheduled/delayed games, including draft mode; no exposed application path was found that uses orchestrator `effectiveAt` to persist historical pregame replays. Historical training/replay calculators remain separate. Existing successful identical runs remain reusable after kickoff, and that behavior has a dedicated regression.

## Existing pre-migration runs

Existing successful runs remain reusable without manufacturing attempt history. Existing failed runs receive one `legacy_import=true` summary receipt preserving the stored failure and original timing before retry. It is an imported summary, not a fabricated claim of complete historical attempts.

Unaudited legacy running recovery is **disabled by default** through `PREDICTION_LIFECYCLE_ALLOW_LEGACY_RUNNING_RECOVERY=false`. Enable it only after every old worker is verified drained. Even when explicitly enabled, an old running row may be recovered only if its recorded start plus the configured lease is expired. A missing start time or a still-active legacy execution is refused. Expired legacy execution receives an abandoned imported receipt before another attempt; the imported execution counts against the cap. Rows without safe timing need a separately reviewed repair after verifying no active worker remains. Do not reset the idempotency key or delete audit history to bypass admission.

## Deployment and rollback requirements

1. Apply the additive migration on a disposable MySQL clone first, including an upgrade with pre-existing failed/running/successful rows. Confirm grants, FK/unique constraints, schema fingerprint and application/test target. SQLite migration success alone is insufficient evidence of a production upgrade.
2. Deploy the attempt-aware code with the table present. **Drain/recycle every old web/queue/scheduler process before admitting recoveries.** An old binary does not enforce owner tokens and cannot be made safe by new-code fencing alone. Confirm no old worker retains an in-progress calculation; record any process termination and resulting abandoned work.
3. Verify simultaneous initial claims, failed retries, lease reclamation, late results and publication interleaving using actual independent MySQL connections. Observe deadlocks/timeouts and do not weaken invariants merely to pass a race test.
4. Check attempt counts/statuses/leases and run/prediction consistency using bounded read-only queries. Record unusually old running rows, cap refusals and repeated exception classes. New claims never silently delete/overwrite previous attempts.
5. Rollback requires draining new workers too. Keep the additive table and its receipts; the migration's down method intentionally refuses to drop audit history. Rolling back old application code while new attempts are active is unsafe. Restore an approved compatible release after quiescing work; do not delete attempts or reset run statuses.

## Validation evidence

Focused SQLite tests passed **84 tests / 481 assertions** across recovery, core lifecycle, canonical football/college basketball/MLB identity flows, calculator purity and migration safety. This includes simulated reentrant races and current-event kickoff checks, not a claim of SQLite row-lock concurrency.

Command:

```bash
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL='' CACHE_STORE=array QUEUE_CONNECTION=sync \
  bash scripts/php85.sh vendor/bin/pest \
  tests/Feature/Predictions/CalculationRunRecoveryTest.php \
  tests/Feature/Predictions/PredictionCalculationLifecycleTest.php \
  tests/Feature/Predictions/CanonicalFootballLifecycleTest.php \
  tests/Feature/Predictions/CanonicalCollegeBasketballLifecycleTest.php \
  tests/Feature/Predictions/CanonicalPredictionIdentityTest.php \
  tests/Feature/MLB/CanonicalPredictionLifecycleTest.php \
  tests/Architecture/PredictionLifecycleArchitectureTest.php \
  tests/Architecture/MigrationSafetyTest.php --compact
```

Scoped Pint passed for all listed PHP source/config/migration/tests/worker files. Parent-coordinated verification on disposable **MySQL 8.4.6 passed 53 tests / 300 assertions in 62.56 seconds**, including all three real independent-process calculation/publication races, two API races and MySQL contract tests. A clean full migration run also passed. This evidence was reported by the parent reviewer; it is not a production deployment or an upgrade of a production-shaped dataset. A later independent review identified the deterministic REPEATABLE READ snapshot ordering risk described above. After the current-read fix and default-disabled legacy-running recovery gate, the parent reported an expanded disposable MySQL pass: **87 tests / 586 assertions**, including both deterministic snapshot publication regressions. The parent subsequently restored 13 missing production-applied historical migration files; these results predate that restoration, so clean/upgrade/full checks must be repeated against the restored schema. The harness refuses a non-MySQL target, verifies the disposable database before providers, uses a private 0700 temporary directory, bounds parent/worker barrier waits and subprocess execution, terminates processes during cleanup, and fakes queue work/prevents outbound HTTP. It runs outside default SQLite suites, through `phpunit.mysql.xml`.

Remaining gates: upgrade migration evidence with production-shaped existing rows and repeat checks after historical migration restoration, baseline/production access checks, process drain verification, production rehearsal/rollback, sustained memory/performance observation and durable after-commit reconciliation. No production readiness certification is implied by the local changes.

## Final parent-coordinated disposable verification

After historical migration restoration and the futures-index repair were included, the parent reported **94 MySQL tests / 771 assertions in 222.20 seconds**, including the additive upgrade case (139 assertions), all seven independent-process races and contracts. The upgrade preserves legacy pending/completed API receipt provenance, failed/running/successful calculation rows and an empty attempt ledger before first new-code execution. Full SQLite before later web-push security edits passed **4,926 tests with two explained skips / 40,317 assertions in 367.81 seconds**. These are candidate-stage disposable results, not production deployment evidence. Production DDL remains unchanged; production rollout/drain/backup gates remain distinct.
