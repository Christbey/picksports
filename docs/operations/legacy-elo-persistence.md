# Legacy Elo persistence and operating limits

This describes the enabled legacy calculation path. Managed writer capabilities for these concrete legacy targets remain disabled; they are not enabled or certified by this repair. Rating formulas and tuning defaults are unchanged.

## What the persistence checks establish

Supported writers use the current stored game and team state on the admitted database target, serialize their writes, check save results, and verify the stored rating/history fields before commit. A rejected model save, wrong target, incomplete pair, or mismatching receipt refuses the transaction instead of reporting successful partial publication. Review the sport-specific caller and its supported return shape; a returned model instance or an existing pair alone is not a new source-validity certificate.

CFB additionally checks the current game fingerprint and each latest predecessor’s recorded fingerprint before extending that lineage. Its season initialization and final history/rating changes share the transaction. Corrected or incomplete state requires a reviewed recovery/rebuild; this code does not automatically repair historical rows.

## Limits that remain in enabled legacy mode

The shared calendar fence rejects a definitely older stored calendar day where that comparison is available. It does not establish source-observed kickoff order for same-day games or missing/unknown clocks. It is not a claim that every legacy predecessor/result has an immutable fingerprint. Replaying or skipping a complete existing pair does not prove that a historical result correction was recognized. Even CFB’s latest-predecessor check is not a full audit of every earlier ancestor.

These are current legacy limitations, not only future managed-rollout work. Stop and obtain a reviewed sport-specific chronological correction/replay plan when source history or timing is doubtful. Do not force a backfill, invent a kickoff timestamp, delete historical evidence, or treat ratings as calibrated betting probabilities. A managed rollout separately requires reviewed baseline provenance, writer/fleet drain, actual adapter/engine qualification, and compatible rollback; setting a flag is not that evidence.

## Explicit legacy season rollover receipt

The new `sport_elo_legacy_rollovers` table records the explicit NFL/CBB/WCBB legacy season operation and its stored projection/configuration/source-history receipt. Repeating that same operation reuses its receipt rather than compounding regression. An inconsistent receipt or contradictory/partial existing history requires review. Complete pre-existing unreceipted history can be preserved without fabricating receipts or approval.

The legacy rollover admits at most 10,000 teams and regression factors representable exactly at seven fractional decimal places after insignificant zeros are normalized. Unsupported precision is refused rather than rounded.

The separate manual MLB regression command admits at most 1,000 teams and 20,000 players with existing Elo ratings. It locks the sorted team roster and processes players in ascending 128-ID batches within one SQL transaction. This remains an explicit rating mutation; do not treat repeated manual invocation as a read-only probe or as a universally idempotent season operation. These are code admission bounds, not measured capacity, latency, headroom, or SLO certification.

This ledger does not create managed heads, approve historical source timing, or activate a model. The migration’s rollback refuses to delete retained receipts; use reviewed forward recovery. Deploying the new schema and its caller requires an authorized source-bound upgrade plan. The earlier isolated 356→384 migration/restore evidence stays historical; it does not certify the new migration or a current populated-production upgrade, writer drain, PITR, or object/key recovery.

No migration, reset, replay, flag activation, provider refresh, or production mutation is authorized by this guide. See [CFB Elo](../cfb-elo.md) for its reviewed rebuild procedure and [model lifecycle](../model-lifecycle.md) for approval boundaries.

Explicitly malformed score edits on a persisted MLB game return a no-write skip before reload; an untouched cached incomplete game instead reloads the locked current stored result, while unpersisted-game behavior remains unchanged.
