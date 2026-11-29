# Legacy Elo persistence and operating limits

This describes the prepared integrity successor, not a production activation. Concrete managed adapters exist for NFL, NBA, CBB, WCBB, MLB and WNBA; default activation remains unchanged. Registered capability is a code eligibility statement, not an authoritative baseline, fleet acceptance or release approval. CFB retains its separate versioned protocol. Rating formulas and tuning defaults are unchanged.

## What the persistence checks establish

Supported writers use the current stored game and team state on the admitted database target, serialize their writes, check save results, and verify the stored rating/history fields before commit. A rejected model save, wrong target, incomplete pair, or mismatching receipt refuses the transaction instead of reporting successful partial publication. Review the sport-specific caller and its supported return shape; a returned model instance or an existing pair alone is not a new source-validity certificate.

The managed writer verifies the final whole persistence cohort, including application/effect evidence and entity heads, on its original PDO and owned transaction depth. A later callback rewrite, canceled save or leaked savepoint cannot acknowledge a partial result. Large postimages are bounded in SQL before transfer into PHP.

The persistence batch admits at most 60,000 writes and 32 MiB of normalized ledger content, with a 2 MiB per JSON-field limit and 4,096 bytes per scalar. SQL byte-length probes precede postimage materialization. These are admission bounds, not measured PHP heap, concurrency, latency or production capacity. The policy contributes to the configuration hash: an existing managed cohort cannot be reused automatically after the policy changes. WNBA preserves its existing league anchor before the managed sport gate, Games, sorted Teams and history across its forward writer, baseline admission, input capture and rollover. Admitted-mode historical replay is refused even after the local flag is disabled. Replay reconstructs only its declared season range and history; it does not manufacture whole-career baselines or update current Team ratings. Known observed clocks and strict participant chronology remain required. Foreign transaction entry is refused rather than assuming a caller already holds a safe lock order.

CFB validates every active ancestor pair, its current result/clock/configuration fingerprint, historical FBS eligibility, and the new UTC history/initialization receipts under its bounded source fence. It refuses an unapplied earlier participant result before a later direct write or owned forecast. Initialization, final history/rating changes and candidate retirement share checked final-cohort acknowledgement. See the CFB guide for its separate unreleased model, candidate and UTC policy.

## Limits that remain in enabled legacy mode

Unreceipted history is not silently promoted into managed authority. Existing-pair reuse and extension through unreceipted participant history refuse with an actionable cutover requirement. Turning a feature flag off does not bypass an existing durable admission/gate: current locking discovery remains enforced. Explicit read-only previews may remain available, but their values are not source-history certification.

**Open source qualification:** the otherwise empty-history legacy fallback accepts a later participant result despite an earlier eligible final Game with no history row in actual NBA, WNBA and MLB regression controls. The NBA/WNBA two faults and two earliest-game positives, and the MLB one fault and one earliest-game positive, are preserved separately. The analogous CFB case was reproduced and repaired; a correctly ordered shared/WNBA sport-source fence remains an open implementation requirement. Do not describe empty history alone as evidence of a genuinely first game, or call these fallback writers production-ready from transaction/green-test evidence. Same-day/unknown-clock ancestry and historical corrections must not be guessed from calendar carriers or mutable ratings.

The managed path requires an explicit reviewed sport-specific baseline/target before normal forward application. Source corrections and unsupported transitive reconstruction are explicit refusals, not an automatic replay implementation. The public `sports:admit-elo-baseline` command is a bounded preview; its current report does not expose an apply operation. Reviewed admission, writer/fleet drain, compatible targets and actual native/whole-candidate acceptance remain release gates. Do not force a backfill, fabricate a kickoff or source fingerprint, delete evidence, or call ratings calibrated betting probabilities.

## Current-season CBB preparation

CBB's automatic legacy initializer is separate from explicit managed rollover. It admits at most 1,000 Teams, reads only their IDs and rating projections, and uses each Team's latest row from exactly the previous season (date, then ID); a missing prior row uses the declared mean. It retains the existing regression arithmetic and completed initialization marker. The owned transaction checks rating saves, the final Team/ModelRun cohort and the exact prior-source selection, including an absent source that appears during callbacks. A refusal rolls back the operation rather than acknowledging partial preparation. The finite bound is an admission policy, not measured production capacity.

The command and legacy forecast caller bypass this legacy initializer when managed mode is selected, then use their existing managed protocol/input admission. A process flag alone does not supply a baseline, coherent active gate, physical target or approval. Direct legacy initialization still refuses managed/durably admitted state. The command refuses caller-owned transactions before mode/source SQL and does not consume that transaction. Existing current-season history or a completed initialization marker preserves the established no-op; that marker does not certify historical source validity or create managed authority.

## Explicit legacy season rollover receipt

The `sport_elo_legacy_rollovers` table records the explicit NFL/CBB/WCBB legacy season operation and its stored projection/configuration/source-history receipt. Repeating that same operation reuses its receipt rather than compounding regression. An inconsistent receipt or contradictory/partial existing history requires review. Complete pre-existing unreceipted history can be preserved without fabricating receipts or approval.

The legacy rollover admits at most 10,000 teams and regression factors representable exactly at seven fractional decimal places after insignificant zeros are normalized. Unsupported precision is refused rather than rounded.

The separate manual MLB regression command admits at most 1,000 teams and 20,000 players with existing Elo ratings. It locks the sorted team roster and processes players in ascending 128-ID batches within one SQL transaction. This remains an explicit rating mutation; do not treat repeated manual invocation as a read-only probe or as a universally idempotent season operation. These are code admission bounds, not measured capacity, latency, headroom, or SLO certification.

The prepared migration inventory is 387: the legacy rollover ledger is migration 385, the disabled WNBA gate is 386, and nullable CFB UTC receipt additions are 387. The latter have no default/backfill and forward-only rollback. This is an inventory statement, not evidence that a production schema has been upgraded.

This ledger does not create managed heads, approve historical source timing, or activate a model. The migration’s rollback refuses to delete retained receipts; use reviewed forward recovery. Deploying the new schema and its caller requires an authorized source-bound upgrade plan. The earlier isolated 356→384 migration/restore evidence stays historical; it does not certify the new migration or a current populated-production upgrade, writer drain, PITR, or object/key recovery.

No migration, reset, replay, flag activation, provider refresh, or production mutation is authorized by this guide. See [CFB Elo](../cfb-elo.md) for its reviewed rebuild procedure and [model lifecycle](../model-lifecycle.md) for approval boundaries.

Explicitly malformed score edits on a persisted MLB game return a no-write skip before reload; an untouched cached incomplete game instead reloads the locked current stored result, while unpersisted-game behavior remains unchanged.
