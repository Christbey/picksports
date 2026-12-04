# Nineteen-additive focused MySQL checkpoint — November 26, 2026

All ten bounded processes passed on an owned socket-only MySQL8.4.6 fixture: **32 tests /656 assertions**, each with explicit PHP128MiB. Fresh install and measured-history upgrade reached **375 migration rows /267 tables**. No production connection, provider request, real payment, customer message, environment change or deployment was performed.

| Process | Tests | Assertions | Seconds |
| --- | ---: | ---: | ---: |
| schema-preflight | 1 | 4 | 10.08 |
| nineteen-upgrade | 1 | 138 | 9.69 |
| native-epochs | 3 | 16 | 28.3 |
| effective-entitlements | 2 | 16 | 19.27 |
| cfb-closing-current | 4 | 30 | 39.66 |
| api-token-epochs | 3 | 36 | 29.65 |
| financial-concurrency | 3 | 83 | 52.53 |
| billing-identity | 9 | 237 | 158.2 |
| billing-recovery | 3 | 80 | 53.78 |
| legacy-webhook | 3 | 16 | 56.12 |

The [cleanup receipt](current19-mysql-2026-11-26-cleanup.json), [source/dependency manifest](current19-source-manifest-2026-11-26.json) and [isolation probe](current19-isolation-2026-11-26.json) bind this proof. All5,481 nonignored captured source files and15,860 dependency entries matched before/after the run; only Pest's exact generated result-cache path was excluded. The copy contains a real cloned vendor tree, not a symlink back to the live checkout. App/framework/test autoload paths and private base/storage were verified. Real environment files and cached configuration were absent; a separately hashed synthetic testing environment was unchanged. Bootstrap SQL activity was not measured; its probe target was explicitly SQLite memory, then engine tests used only the guarded private MySQL fixture.

The nineteen-additive upgrade starts from the measured356-migration history using synthetic historical rows. It preserves raw prediction/prop grades, provider checks, training-failure rows, unknown neutral-site flags, legacy PAT/subscription fold strings, native access/refresh expiry strings and reuse history. New epoch/provenance fields remain null, old role assignments remain unclassified and new billing/provenance audit tables remain empty. Native refresh expiry retains TIMESTAMP type while expanding nullability. Additive replay is idempotent. This is not a restored current production dataset or production-copy acceptance.

Native and API tests distinguish repeated-hour epochs and current revocation/expiry state. Entitlement cases cover inherited snapshots and effective expiry. CFB cases cover UTC/session-zone/JSON API behavior, append-only repeated content and current stored evidence. Financial workers prove shared-copy source/storage identity, duplicate admission/start fencing and kill-after-possible-send uncertainty without a repeated synthetic send. Billing identity, recovery and legacy webhook tests use fake provider fixtures only.

Exact datadir/socket/port0/skip-networking/UUID/PID identity was checked before tests, after tests and before shutdown. The owned server exited successfully, with socket and PID file absent. Original redo/flush settings were retained. Per-process logs remain under `/private/tmp/picksports-current19-mysql-2026-11-26-attempt1-*.log`; their hashes are in the receipt.

This frozen source includes the depth-chart20/92 repair checkpoint. It predates later four queue-job changes, the shared injury refresh repair, NBA rollout preflight repair, frontend declaration/navigation changes and three later billing refinements (owned operation availability, stale prior checkout observation and noncharge automatic-tax policy). Those later local proofs are separate; passing this batch does not certify moving source. Full PHP/MySQL/frontend suites, hosted CI, exhaustive per-file semantic review, fleet/client activation, legacy classification/cutoff, provider acceptance, backup/restore and deployment gates remain open. All new activation defaults remain off.
