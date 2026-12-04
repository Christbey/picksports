# Futures snapshot index reconciliation

Date: November 25, 2026. Source evidence: parent-coordinated read-only production metadata in `/tmp/picksports-readiness-20261125-production-detail.json` and restored disposable MySQL metadata in `/tmp/picksports-readiness-20261125-local-detail.json`. No production row scan, mutation, provider call or DDL was performed by this implementation.

## Material drift and its effect

Production `sports_futures_odds_snapshots` has matching columns and foreign-key definitions but lacks the repository's unique `snapshot_key` constraint and ten query indexes: nine single-column indexes and the `(sport, season, market_key, captured_at)` composite. Its existing `(sport, season, captured_at)` index uses a different name and is already equivalent to the source definition.

This is an integrity concern because both `SyncHistoricalFuturesOdds` and `SportsOddsHistoryNflWinTotalsImportService` call `upsert(..., ['snapshot_key'], ...)`. MySQL detects conflicts using actual unique indexes, not the logical conflict-column argument alone. Without the intended unique key, repeated ingestion can insert duplicate snapshot keys. This metadata finding does not establish that production already contains duplicates; no such row scan was authorized or run here.

`FuturesOddsLookupService` filters stored snapshots by sport/season, market and capture cutoff, then orders captures for historical lookup. The missing composite and query indexes can affect scan cost. Performance impact at production volume remains unmeasured; restoring the established source index contract is separate from query-plan optimization.

## Forward repair

`2026_11_25_020000_reconcile_futures_snapshot_indexes.php` is additive and preserves the historical create migration exactly. On a correctly built fresh schema it performs no DDL. It compares complete ordered column sets and uniqueness, rather than names alone, so the production capture-index alias is retained without adding a duplicate. MySQL metadata also checks full index lengths, BTREE type, expressions and visibility; a conflicting required name fails closed rather than renaming/dropping anything.

If the unique key is missing, a `SELECT /*+ MAX_EXECUTION_TIME(5000) */ ... GROUP BY snapshot_key HAVING COUNT(*) > 1 LIMIT 1` preflight runs **before any DDL**. A duplicate, server timeout or any query failure aborts. It never deletes, consolidates or rewrites snapshots. A five-second budget that cannot complete is a blocking result requiring an explicit operator plan, not permission to assume uniqueness.

Repair requires MySQL/InnoDB. All missing indexes are added in a single atomic `ALTER TABLE` with `ALGORITHM=INPLACE, LOCK=NONE`; unsupported online behavior fails rather than falling back to a table-copy/exclusive rebuild. Metadata-lock wait is bounded to 15 seconds and the original session setting is restored. Actual build duration/storage/replica impact still require operational planning: `MAX_EXECUTION_TIME` bounds the duplicate query, not the DDL build. A duplicate arriving after preflight must fail the atomic index addition; no subset of lookup indexes should be committed on that failure.

SQLite fresh installs already have these indexes and take the no-op path. Index drift on a non-MySQL connection is refused; it must not run an unbounded repair on an unreviewed engine. Rollback retains the integrity/lookup indexes and refuses destructive removal.

## Other metadata differences

The parent comparison also found equivalent historical FK names for CBB/MLB plays and NFL injury snapshot entries, with matching child columns, referenced parents and delete/update behavior. Renaming those constraints would add risk without repairing a demonstrated integrity gap. The redundant production `group_join_links(group_id)` nonunique index is retained; the unique index already provides the required cardinality.

Production's additional nonunique CBB Elo indexes on `elo_rating` and `(season, week)` are retained as performance variants. No missing production integrity constraint was found there. Source calculations use the team's current Elo and preserve the existing team/game and team/season/date index contracts. Additional fresh-install indexes should follow a measured query-plan case rather than a name-for-name synchronization. This pass does not remove production tuning indexes.

## Tests and current evidence

`tests/Integration/MySql/FuturesSnapshotIndexRepairTest.php` builds the observed production index shape on a guarded disposable MySQL schema. It covers:

- Duplicate preflight leaves every row/index unchanged and issues no DDL.
- Successful repair preserves rows and the production alias, uses one online DDL statement, restores session timeout, and is idempotent.
- Repeating an upsert after repair updates a single existing key instead of inserting a duplicate.
- Equivalent unique-key aliases are reused; conflicting names fail without index changes.
- An injected preflight timeout propagates before any index DDL; this is a control-flow regression, not a benchmark of server timeout scheduling.
- A committed duplicate injected after preflight makes the real MySQL index build fail with no partial indexes and no deleted snapshots.

The parent reported a final expanded disposable **MySQL 8.4.6 pass: 94 tests / 771 assertions in 222.20 seconds**, including all six futures-index repair cases, the restored-history/additive upgrade case (139 assertions), all seven independent-process races and contract tests. This is disposable verification; production DDL and indexes remain unchanged. Focused SQLite fresh-migration/recovery/architecture checks passed **43 tests / 123 assertions** after adding the repair migration; scoped Pint passed. No production duplicate-check result is available.

There are now **359 repository migrations**: all 356 names from the captured production ledger plus the two new API/calculation migrations and this index repair. The upgrade regression for the first two migrations deliberately uses explicit paths and remains a separate data-preservation gate. Parent review must rerun clean MySQL migrations/full acceptance after this new file is included.

## Production admission

Before any production application of this migration, verify the exact candidate, target, InnoDB/version, table size/index-build storage, worker/write coordination, metadata-lock budget, backup/recovery and monitoring. Run the bounded duplicate preflight; abort on duplicates or inability to establish the result within budget. Any duplicate reconciliation requires a separate evidence-backed retention decision. This implementation does not authorize deleting data to pass migration, and no production uniqueness/index claim is made until the repair succeeds and metadata is reread.

The parent also reported the full SQLite baseline before the subsequent web-push security batch: **4,926 tests passed, two explained skips, 40,317 assertions in 367.81 seconds**. That full-suite result predates later security edits and must not certify a newer candidate without its own checks.
