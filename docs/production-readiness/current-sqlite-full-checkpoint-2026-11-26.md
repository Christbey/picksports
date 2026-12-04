# Frozen default PHP suite checkpoint — November 26, 2026

The frozen 5,503-file source checkpoint with five declared test-only corrections passed **6,441 tests and 46,647 assertions**, with two lower-memory cases skipped in the shared process. It finished at 10:08:37 UTC in 601.23 seconds. Those cases belong to `CfbSignalArtifactRecoveryTest`: the test deliberately skips its 256 MiB caller-limit variants once shared-process allocation exceeds 200 MiB. The unchanged entire file then passed **13 tests / 52 assertions** in a fresh private process, including both variants, in 1.95 seconds ([receipt](current-sqlite-lower-memory-2026-11-26.json)). No real training ran; trainers were mocked.

This is a dated checkpoint, not certification of the later moving source. It excludes newer provider-refresh fencing, probability precision, MLB observed-start and NFL nullable-clock migrations, frontend breadth corrections, ESPN score-parser hardening, and later Elo dependency-graph work. A fresh coherent final candidate still needs its own checks.

## Reproducible boundary

The [source/dependency manifest](current-sqlite-source-manifest-2026-11-26.json), [isolation receipt](current-sqlite-isolation-2026-11-26.json), [build fixture](current-sqlite-build-fixture-2026-11-26.json) and [test overlay](current-sqlite-test-overlays-2026-11-26.json) bind this result. Vendor was privately cloned, not linked to a moving checkout. The private base/storage, synthetic environment, SQLite memory database and allowlisted environment were verified. All source/dependency/build/environment hashes remained unchanged, excluding only Pest's declared generated result cache. No production database, provider, MySQL server or SSR server was accessed/started. Main-client assets were copied as an explicit 202-file fixture; compilation is not browser acceptance.

The harness used 1,536 MiB for the aggregate test process. Business resource ceilings have separate 128 MiB targeted receipts. `SOURCE_VERSION` records the captured base HEAD; the independent dirty-source manifest identifies actual bytes. This is not a clean release commit.

## Preserved attempts and corrections

[Attempt one](current-sqlite-full-2026-11-26-attempt1.json) stopped on absent version metadata in a copy without `.git`; configuring its already-recorded base version resolved the harness issue. [Attempt two](current-sqlite-full-2026-11-26-attempt2.json) exposed obsolete immutable-deletion expectations. [Attempt three](current-sqlite-full-2026-11-26-attempt3.json) ran the whole suite and found twelve failures. [Attempt four](current-sqlite-full-2026-11-26-attempt4.json) is the green result.

Five test files changed: immutable deletion/market tests now assert full retained-row equality and use legal superseded/withdrawn lifecycle fields; CFB fixtures distinguish an actual score change from a no-op; WCBB GET tests assert stored reads and no generation; scheduler tests register events after freezing their clock. Runtime guards and route behavior were not weakened to pass these tests. Earlier attempts remain evidence, not replaced by the final summary. Their logs remain in the private verification directory and are hash-bound in the receipts.

Hosted CI, a current full MySQL run, runtime browser acceptance and a production deployment remain outstanding. This checkpoint does not authorize feature activation.
