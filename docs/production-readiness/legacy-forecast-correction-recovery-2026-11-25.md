# Legacy forecast correction recovery — November 25, 2026

## Scope and behavior

GR-04 now adds durable audit history for **current persisted legacy forecast grading through AbstractGradePredictions**, across NBA/NFL/MLB/CBB/CFB/WNBA/WCBB. This is separate from native canonical evaluations, props, MLB pick candidates and intentionally synthetic historical reconstruction. No prediction coefficients, original model inputs, public approval or calibration state changed.

A single-game finalization now considers already graded forecasts. Under the existing game→prediction transaction locks it reloads current rows, rechecks final state, complete scores, game identity and WNBA clock/90-minute guard, then compares normalized actual result, scoring version, frozen prediction attributes and current grade/evaluation projections with retained evidence. Changed scores or damaged/missing current projections are repaired atomically, with an appended immutable receipt. Unchanged repeats do no work. A→B→A creates three receipts instead of reusing an earlier outcome. Dispatcher discovery now detects changed legacy forecasts even when status was already final. The existing season-wide and historical bulk-ID grading paths remain ungraded-only; this does not silently regrade all history.

## Additive receipt model

Migration `2026_11_25_040000_create_legacy_prediction_grade_revisions` adds a separate legacy audit table with allowlisted sport/table/ID identity, monotonically allocated revision and restrictive supersession link, explicit scoring/evidence kind, result/prediction/evidence hashes, frozen result/prediction/grade/evaluation snapshots, original grading timestamp and actual receipt time. Overlapping numeric IDs cannot conflate sports; service admission validates exact model classes, matching game IDs and a common connection. No canonical foreign identity is inferred from legacy rows.

First-time current grading appends an observed receipt. Where existing graded state predates this table, repair first snapshots that state as `imported_legacy_baseline`, with `legacy_unknown` scoring and null result hash/snapshot. That receipt retains any existing evaluation and original graded timestamp but does **not** assert that today's result or inputs were available at the old grade time. The following observed receipt certifies only the current rechecked grading operation. Historical observations that were already lost cannot be recovered by this migration.

Receipt model save/delete guards reject existing-row mutation even when events are disabled; the separate increment/decrement path is also refused. Version allocation and latest receipt/evaluation lookups use locking current reads so an older REPEATABLE READ snapshot does not allocate against stale receipts. Prediction and evaluation compatibility projections remain mutable as designed; the new service appends evidence rather than upserting history. Receipt hashing includes normalized result, prediction, grade and evaluation evidence and revision/supersession metadata; SQL storage bookkeeping timestamps are outside the digest to avoid fractional precision loss. The grade/evaluation snapshots retain their own original timestamps. A regression verifies digest reconstruction from the stored receipt.

Hashes and hooks are integrity controls, not database triggers or producer authenticity proofs. Arbitrary query-builder/SQL mutation can bypass model events. Source/provider observation ordering upstream of the authoritative current game remains its own contract; this change does not assert that every latest game update is newer than all provider facts.

## Explicit bounded historical repair

Use a verified nonproduction rehearsal first, then the separately authorized target:

```bash
php artisan sports:repair-legacy-prediction-grades nba --game=123 --game=456
php artisan sports:repair-legacy-prediction-grades nba --game=123 --game=456 --apply
```

Default is dry run. Exactly one supported sport and one to 100 positive explicit game IDs are required. All selected games must exist on the same grading connection before any mutation. Apply rechecks final/score/WNBA admission under locks; dry-run selection is not a promise all selected games will grade. There is no all-history selector, provider refresh or automatic backfill. The operator retains the reviewed ID list and output; missing/unsafe games stay pending.

The old `sports:rebuild-prediction-evaluations` command previously defaulted to all seven sports and unlimited writes, computing actuals from today's game but using potentially old prediction errors. Search found only its definition and one test, no scheduled/script/document caller. It is now a bounded compatibility alias: exactly one `--sport`, explicit `--game` IDs and optional `--season` assertion, default dry run, explicit `--apply`. `--limit` only caps the explicitly selected list; it never selects unbounded history. Missing IDs/sport, invalid IDs, incompatible season or an exceeded cap fail before writing. This intentional operator-admission change must be included in release notes.

The separate PredictionEvaluationRecorder contract and trusted historical reconstructor are preserved: reconstruction can intentionally grade a synthetic historical projection/version without overwriting the current persisted forecast. Those paths are not represented as universally append-only by this patch. The bounded alias is for current persisted legacy grades, not a replacement for valid reconstruction exports.

## Verification and rollout

Final focused run passed **98 tests / 336 assertions in 3.53 seconds**, zero skips: legacy grading/correction, evaluation recorder/alias, WNBA/CBB, finalization listener, MLB historical backfill and migration safety. Cases include seven-sport correction/return-to-old-score, unchanged no-op, frozen forecast preservation, explicit unknown baseline import, dry-run and all-scope validation, immutable receipts, recorder failure rollback, damaged projection recovery, WNBA refusal and rediscovery after final status. Earlier focused increments passed 59/256, 60/261, 65/284 and 92/315; these overlap and must not be summed. Scoped Pint and diff checks passed. No network, production operation or actual MySQL test was performed by this subtask; root owns final actual-engine/concurrency and full-candidate checks.

Deploy the additive table before new graders/dispatcher/repair commands, and drain/recycle old grading workers before relying on receipt completeness. Rollback retains the table/history; destructive down is refused. Verify normal finalization, retry recovery, revision counts and current-grade consumers on staging. No previously graded history is bulk imported merely by migrating or deploying. Caller-held cached relations and external/proxy/application-cache invalidation remain separate reader/operational concerns. A receipt confirms this grading transaction, not a placed wager, forecast validation, provider freshness or full production readiness.

## Independent quiet-write review

Root review found that event-only immutable hooks did not protect updateQuietly/saveQuietly/deleteQuietly. All three regression cases failed before model-level guards. A follow-up reproduced incrementQuietly/decrementQuietly bypassing the save path (two additional failures); the shared numeric mutation entry now refuses both. All five cases pass with the complete final 98/336 focused batch. This does not prevent raw SQL/query-builder writes or assert database-trigger immutability. Normal service creation and receipt hash round trips remain covered. No further runtime changes followed this focused freeze.

## Nullable-version evaluation ambiguity

Independent review identified that the existing evaluation compound unique key permits duplicate legacy identities when version columns are null. Synthetic SQLite fixtures successfully created two identical table/ID/null-version tuples. Both initially ungraded and previously graded refusal regressions failed before the fix: grading proceeded without an ambiguity exception. The legacy recorder's first-match upsert and the receipt service's highest-ID lookup could therefore disagree; no guessed deduplication or historical merge is safe.

The current grading transaction now performs a bounded two-ID locking preflight before needs-work shortcuts, baseline adoption or grade mutation. Receipt append rechecks the same predicate. Multiple matching evaluations produce an explicit table/ID ambiguity refusal; the affected prediction, both evaluations and all pre-existing history remain unchanged. The bounded repair command reports the refusal and fails. Discovery reports ambiguity as pending work without throwing through factual game ingestion; only the grader write transaction refuses. Existing direct evaluation/reconstruction contracts remain unchanged. Operators must review the exact legacy identity/version evidence before retrying; this code never deletes or chooses a preferred duplicate. A multi-game command can have committed earlier valid games before a later per-game ambiguity; it is not an all-game atomic transaction.

Final focused batch after this correction: **101 tests / 356 assertions in 4.65 seconds**, zero skips; Pint/diff checks passed. This includes root's concurrent named-connection recorder regression, so counts supersede earlier focused totals and must not be summed. Actual MySQL nullable-key/concurrency evidence is parent-owned; none was run by this subtask. Source frozen after this pass.
