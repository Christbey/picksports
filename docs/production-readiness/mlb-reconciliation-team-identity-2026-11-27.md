# MLB reconciliation exact-team identity — November 27, 2026

MLBSCORE-01 is fixed locally; current full integration acceptance remains pending. This source change postdates the frozen full-suite checkpoint.

The supported reconciliation action first selected runs by exact game, team and home/away identity, then fell back to any row for the same game and side. An unrelated team's home-labeled row could therefore fill a missing final home score. The action is called by ESPN MLB team-stat and game-detail ingestion, in addition to the explicit final-score reconciliation command. No malformed production row or provider occurrence is claimed.

The actual unchanged-runtime proof failed two negative cases (dry run and applied action) while the genuine-zero exact-team positive passed: five assertions, 1.77 seconds. Removing only the identity-free fallback means missing exact-side evidence returns the existing skipped/missing_team_stats_runs result without score mutation. No guessing, team reassignment, historical correction or new lock order was introduced.

The combined after cohort passes 19 tests / 78 assertions in 2.14 seconds at the test harness limit, including exact zero runs, missing-side nonmutation, final-status restrictions, conflicts/force, partial scores, idempotency and existing operator command contracts. Two-path Pint passes. Tests use synthetic local rows only; no provider, model, production access or customer messaging occurs.

This repair does not establish atomic source freshness, stale supplied-Game handling, named-connection ownership of the broader ingestion chain, concurrent score/stat mutation safety or retained-history rebuilding. Those are separate contracts. Existing model/immutable receipt guards remain effective and were not weakened. Before/after logs and exact current hashes are in the companion JSON.
