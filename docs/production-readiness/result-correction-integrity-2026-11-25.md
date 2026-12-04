# Result correction and grade integrity — November 25, 2026

Status: fixed locally; not deployed. This continuation is additional evidence after the earlier frozen checkpoint, not a claim that its older full-suite totals cover these changes.

## Reproduced failures

A delayed worker could evaluate an old official result after a corrected result was already evaluated, allocate a higher evaluation revision and make the stale grade current. The regression failed before the fix because no exception was raised. A cached prediction could also retain published admission after its persisted state was withdrawn.

Separately, `latestEvaluation` returned the prior result's grade while a newly recorded correction awaited evaluation. A regression reproduced this stale relation. Public API output and performance aggregates both consume that relation. When the relation was corrected, an injected correction between the performance parent query and eager loading reproduced a null-dereference; that race now omits the pending grade entirely.

An explicit earlier observation with different scores could revert a newer recorded correction. Its regression also failed before the guard. Unchanged-score replay remains idempotent; equal timestamps and omitted observation times remain admitted for existing second-resolution/legacy callers. This is not complete source-clock or provider-priority certification.

## Implementation and invariants

- `CanonicalPredictionEvaluator` locks the canonical event first, then re-reads the prediction and result under locks. It admits only the current official result and a freshly persisted published/superseded prediction. Immutable markets/calculation inputs are loaded from the fresh instance. Same-event publication/result correction uses the same event-first serialization boundary.
- Latest-result, existing-evaluation and evaluation-revision allocation use current locking reads. An earlier MySQL REPEATABLE READ snapshot cannot hide a committed correction or cause duplicate revision allocation. `SportEventResultRecorder` also uses current locking reads for latest result/hash lookup and refuses explicitly older differing observations.
- `CanonicalPrediction::latestEvaluation` returns the highest evaluation only when its result ID matches the event's latest result. Lazy, eager and `whereHas` consumers share this rule. `evaluations()` and result history remain intact; no historical row is deleted or rewritten.
- `PerformanceStatistics` tolerates correction between its parent query and eager loading and excludes the pending grade from all sample/error counts.

No scoring formula, market price, approval, calibration, production result or production setting changed. No migration is required by this patch. Deliberate evaluation of superseded results through the current-evaluation service is now refused; historical evaluations remain queryable. Callers with a stale explicit observation must reload current evidence rather than retrying an old score indefinitely.

## Verification

Focused SQLite suites passed **64 tests / 409 assertions**, covering seven-sport finalization, immutable correction/reversion history, stale result rejection, cached withdrawal, older observation rejection, withheld/restored current grade, the performance eager-loading race, CFB comparisons and football lifecycle.

The final MySQL run passed **30 tests / 166 assertions** on the private socket-only disposable MySQL 8.4.6 server: the two new snapshot regressions plus the complete seven-sport finalization feature file. Two independent database connections deterministically establish a consistent snapshot, commit a correction on the second connection and verify current-read replay/refusal on the first. Lazy/eager/`whereHas` relation checks and the performance query race passed on actual MySQL as well. The isolated database has fake credentials and no production rows or network listener.

Independent review checked event/prediction/result lock ordering against publication and recording. No introduced issue was found in that bounded review. Complete-suite, final MySQL and final formatting results will be recorded in the consolidated verification record when complete. Existing historical full-suite results remain separately dated evidence.
