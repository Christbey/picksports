# Managed Elo SQL clock admission

This is a scoped local repair and verification record. The real capability registry remains empty, the default feature mode remains off, and no production session, provider, worker or setting was changed. Native acceptance is recorded below by immutable copy; it does not certify the moving application as a whole.

## Reproduced behavior

An actual MySQL two-session test first established that a future metric was excluded with the unchanged UTC session. A non-UTC session alone could cause the existing canonical cutoff check to refuse. However, running the supported identity synchronizer on that non-UTC session changed the legacy canonical timestamp carrier; the subsequent builder could agree with the changed cutoff and select the future metric. Generation itself does not run the synchronizer. The reproduction concerns the composition of synchronization followed by input capture.

The original diagnostic had three passing controls and one semantic failure (13 assertions). Its immutable receipt is `elo-sql-session-isolated-mysql-2026-11-26-attempt1-cleanup.json`. The separately passing legacy projection controls remain 19 tests / 70 assertions; they are not managed provenance acceptance.

A second genuine before-proof generated an unmanaged canonical snapshot, admitted equal numeric team ratings, and generated again. The managed path reused the unqualified snapshot. One semantic failure and one equivalent qualified retry control were recorded before the snapshot identity repair.

## Implemented boundary

Managed input capture now requires the literal policy `+00:00` on the actual MySQL write and effective read PDO sessions. It reads session metadata directly through PDO, verifies actual server UUID and selected database agree between the two handles, and binds the selected target plus table prefix transiently. A changed connection, replaced PDO, selected database, prefix, application timezone or declared reconnect policy requires fresh admission. Unsupported or untracked inherited transactions refuse. Tracked Laravel transactions remain supported where the same physical connection is used; this does not establish their parent lock order.

The application never issues `SET SESSION` to repair an incompatible session. Disposable tests explicitly initialize their own guarded fixture sessions. A production connection initializer and worker drain are deployment gates, not inferred from these tests. Physical write-target fingerprints retain their previous identity contract; logical clock policy belongs in the portable configuration hash.

A subsequent additive refinement provides named `capturePrimary(Connection)` only for reviewed selectors that explicitly use the primary PDO for every source query. The token retains its checked role; `assertUnchanged(token, connection)` has no downgrade flag. Canonical managed read-source persistence requires a read/write token and refuses primary-only promotion. The unused replica is neither resolved nor reconfigured. This refinement passed 25 tests / 93 assertions in 2.69 seconds at 128 MiB, including existing NBA lifecycle controls; its actual primary-reader native integration is a separate gate from the earlier 26 native controls.

The token uses weak references, cannot be PHP-serialized or JSON-encoded, and excludes handles and target identities from debugging and persisted evidence. Builders enforce the actual default-connection ownership of their currently static source selectors; mixed connections refuse until the separately required persistence/ownership repair is complete. This is not a global connection rewrite.

Canonical snapshot identity includes stable managed Elo source receipts and portable policy. Request-time admission timestamps and transient handles are excluded. Equivalent qualified retries retain the first snapshot and capture time; an unmanaged scalar match cannot become managed certification. Persistence and publication require the corresponding qualification. Existing forecasts are not rewritten.

MySQL JSON storage also exposed an object-key-order comparison defect in the new policy check. An explicit reordered-object regression reproduced it locally. The repair validates the exact policy key set and PHP types, then compares using the existing canonical payload hash. Different values, booleans, integers, lists, extra keys and missing keys refuse. No numeric/source evidence is relabeled.

## Verification history

- First local token/snapshot after-proof: 10 tests / 18 assertions, 1.80 seconds, 128 MiB.
- Local compatibility checkpoint before JSON comparison refinement: 170 tests / 661 assertions, 8.65 seconds, 128 MiB. It covers baseline admission, ordinary writers, transitive source admission, rollovers, input capture, imported clocks, MLB observed clocks and the existing NBA canonical lifecycle.
- Native after attempt 1: seven SQL-session cases passed with 21 assertions in 66.97 seconds. Its independent snapshot chunk stopped at a test-only import-order error introduced by formatting. The immutable copy and dependencies remained unchanged; one live test-only import fix is explicitly attributed in the separate live-drift JSON. The failed receipt is retained.
- Native after attempt 2: eight token controls and one snapshot case passed before a real persisted-policy object-order refusal (9 passed / 1 failed, 15 assertions). Exact server cleanup and unchanged private source/dependencies/environment were verified. This failure is retained.
- Local reordered-object before-proof: one semantic refusal. After the exact schema/type plus canonical-object comparison, 16 tests / 27 assertions passed in 1.96 seconds at 128 MiB.
- Final expanded native matrix: 10 tests / 30 assertions passed (Pest 130.98 seconds); corrected token/snapshot controls: 16 tests / 27 assertions passed (Pest 12.76 seconds). Both chunks used 128 MiB, passed source/dependency/environment checks, and completed with exact verified server shutdown. Receipt: `elo-sql-session-after-isolated-mysql-2026-11-26-attempt3-cleanup.json`.
- Timing limitation: receipt UTC start/end span about four hours and twenty minutes, while measured monotonic chunk durations total 145.30 seconds. No signals were sent; the runner and tests exited normally. The cause is unestablished. Functional passes are retained, but hard wall-clock deadline acceptance remains open; see the separate attempt-3 clock observation.

Every server run uses the existing owned socket-only disposable fixture, bounded per-file chunks, actual cloned dependencies and independent storage. Only the documented generated Pest results cache may differ from vendor bytes. No provider or production request is part of this work.

## Remaining gates

The functional native expanded matrix passed in its captured scope. Hard wall-clock deadline enforcement, full current-source integration and end-to-end resolved-connection prediction/snapshot atomicity remain distinct gates. Managed MLB constituent selection and forecast identity are separate unfinished work. Dataset readers must not reuse this API as an accepted native contract until their actual used connections and legacy timestamp conventions are reviewed. Maximum-scope memory, lock duration and production volume are not certified by small fixtures. Default-off legacy paths retain their explicitly documented limitations.
