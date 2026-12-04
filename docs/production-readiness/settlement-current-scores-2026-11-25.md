# Settlement current-score integrity — November 25, 2026

Status: fixed locally; final targeted engine replay passed. No production settlement, decision, quote, result or setting was changed. This records additional work after the earlier 240-test MySQL checkpoint.

## Reproduced failure and fix

Two independent-connection MySQL regressions failed before the fix (two failures, eight assertions). A caller first established an older REPEATABLE READ snapshot. A second connection committed corrected NFL scores and, in one case, an already-corrected loss receipt. The command then used old snapshot scores to create a wrong win or overwrite the newer loss as another purported official correction.

The command now holds the authoritative game lock while deriving outcome and return values. It then locks and re-reads the decision, checks that its sport/game identity still matches the locked game, and locks the settlement before insertion/correction. The order is game → decision → settlement. These are current reads even inside an older caller transaction. Changed/missing identities, incomplete scores, unsupported markets and nonfinal games remain pending. No provider or external service runs inside this transaction.

Existing NFL accounting and correction audit semantics remain: entry decisions are untouched; held decisions are excluded; non-bets retain zero actual profit; prior outcomes are audited; original settlement time and closing quote observation are preserved. CFB regrade still requires its explicit sport/flag; the fix does not silently enable a historical backfill or change MLB settlement policy.

The command and its NFL correction candidate query now share `GameData::finalStatuses()` plus the existing sport-configured final status. An expanded NFL regression first reproduced FULL_TIME omission, then passed for both FINAL and FULL_TIME with the same audit, held-decision, non-bet and idempotency assertions.

## Engine verification and discovered precision issue

The focused SQLite command/trust/CFB/MLB suites passed **26 tests / 283 assertions**. Independent [source review](settlement-independent-review-2026-11-25.md) found no new actionable locking/accounting regression.

The subsequent MySQL grading set passed 122 cases but found two failures. One was the new test's baseline: comparing a newly created model's unsaved serialization with a database roundtrip compared unnormalized decimals/JSON. The test now captures its baseline with `fresh()` and still requires exact persisted row equality; it does not relax history preservation. The actual before-fix wrong outcomes were independently reproduced above.

The other failure exposed a real existing CFB regrade idempotency gap: SELECT-only MySQL evidence roundtrips `100 / 110` from 0.9090909090909091 to 0.9090909090909092 in JSON. Raw shadow-profit metadata comparison therefore appended a spurious correction for an unchanged win. A bounded normalization at the existing four-decimal settlement-profit precision now makes comparison idempotent while preserving original stored metadata/audit values. The generic payload hasher and other monetary/scientific inputs are not being globally rounded.

The corrected final MySQL replay passed **129 tests / 575 assertions**, including both independent-connection settlement cases, legacy atomicity, all prop integrity/final-status suites, seven-sport result correction, and NFL/CFB settlement audits. The CFB repair separately passed four cases / 36 assertions on each engine, including one-ULP no-op and a material difference that must append an audit. The 129-case set overlaps earlier integration checks and must not be summed into a unique total. These intermediate failures are retained as evidence, not hidden by focused passes. Universal historical correction recovery, void/participation policy and overlapping MLB settlement writers remain separate open items in the [grading review](grading-settlement-review-2026-11-25.md).
