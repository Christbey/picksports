# CFB player-credit operator

This command is an operator capability for the two reviewed games856/7045. It is not an API or scheduled task and performs no provider fetch, grading, cache invalidation, model replay or approval-status change. Production invocation still requires the external protected-data authorization; `--review-reference` identifies source interpretation and does not grant that authorization.

Default invocation inspects retained inputs and prints a self-contained JSON plan of at most32KiB. It performs no SQL/object writes. The plan exposes exact field deltas, complete cohort counts, source hashes, a physical target with account SHA instead of account name, producer/code provenance, execution fingerprint and allowed maximum write footprint. Full cohorts, private object paths and body contents are not printed. Persist stdout privately if needed.

Example inspection (paths are operator-owned retained files, not source acquisition):

```sh
php artisan cfb:repair-player-credits 856 \
  --proposal=/private/path/proposal.json \
  --review-reference=cfb856-player-credit-source-review-20261207-v1
```

If the primary is not yet registered, the proposal must contain `official_source_file_id:null` and `--primary` supplies the exact pinned PDF. `--correspondence` supplies the exact retained provider JSON when no approved registration exists. URLs are fixed from the reviewed policy. The command only reads bounded local regular files; it does not fetch or upload anything during inspection. Existing verified registrations can be reused. Generated registration IDs remain outside the semantic decision identity.

Apply requires all of `--apply`, `--target-plan`, `--fingerprint` and the exact source review reference. Unknown proposal/target keys, wrong case/stage/source pins, altered allowed deltas/footprint, stale physical target or code provenance refuse before candidate source reads/staging. The same admission is repeated after owning the Game lock and before SQL effects. Unqualified existing declaration history is not revived. Neither ordinary service `apply()` nor API/scheduler entry points are enabled.

The player stage delegates to the previously qualified private algorithm: stage immutable candidates, lock/recheck whole preimage, update only the five enumerated fields, record immutable effective acceptance and verify complete raw postimages/registered evidence. The plan permits at most two affected player rows for856 or one for7045, no player deletion, no Game/team-stat changes, up to three source/object candidates and one import/check with two assessment receipts. Existing candidates can reduce actual writes. Candidate objects surviving SQL rollback are non-authoritative and are not automatically deleted.

Before applying the player stage, verify that the stored team rows match the current retained final source using the same team projection rules as independent admission. A player repair does not repair team totals. If team rows differ, stop this sequence and prepare a separately reviewed, source-bound team repair first; this command cannot authorize or perform that repair. After any team-row change, obtain a fresh player plan. Player evidence binds the team cohort, so changing that cohort after the player stage invalidates its proof.

The team stage is a separate transaction. First complete/read back the player stage, then perform a fresh `--stage=team` inspection without player proposal/source-file options. It uses the independently verified current raw team projection and prints its own target-bound fingerprint. Only that separate plan can authorize `--stage=team --apply`; it writes team provenance, not team-stat values, and never accepts the raw boxscore. No claim of two-stage atomicity is made. If the team stage fails, the committed player decision remains and consumers/readiness continue enforcing their independent guards.

A successful call reports committed-stage readback. An exception, timeout or lost connection can leave commit status uncertain; the command says `inspect_readback_before_any_retry` and does not claim rollback. Inspect again. Verified existing application produces `already_applied` with a zero-write footprint; an exact retry returns `qualified_retained` without source/receipt/timestamp churn. Missing, tampered, different-target or conflicting evidence refuses instead of guessing that nothing committed. There is no reset, force, reattachment, blanket flag or synthetic-environment shortcut.

Tests use the real SQLite/native owned-fixture contracts. A testing environment must match an explicitly verified disposable target, while production requires reviewed source policy and exact code provenance. The CLI-only public operator methods delegate to the same private algorithms, including all source, field, raw/effective, lineage and whole-cohort seals. A source review reference or a successful local test is not production-write approval.
