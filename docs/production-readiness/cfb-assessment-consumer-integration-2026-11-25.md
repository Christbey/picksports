# CFB assessment consumer integration — November 25, 2026

## Verified admission failures and scope

Before changes, three desired regressions failed: old rows with only accepted timestamps produced ready=true, drive normalization returned complete, and training export selected their source identities despite absent observed-context receipts. This is source/assessment integrity, not evidence of model performance. The owning producer agent implemented the additive assessment ledger, source observation ordering and context-aware acceptance APIs; this follow-up integrates those APIs into consumers. No provider requests, production queries, historical backfill, training on production data or approval/promotion changes occurred.

Readiness now resolves the current observed primary/reconciled source family, applies audited current acceptance and supplied-game-context equality, then permits only the separately reviewed official proof fallback. Official proofs retain configured reference hash, primary source hash, exact game/team/scores and applied stat/raw-player fingerprints. CFBD acceptance retains its team-stat proof and remains team-only; it does not certify ESPN players or plays. Unknown old accepted timestamps do not acquire manufactured context or earlier availability dates.

Drive, scoring-ledger, EPA, baseline training and scoring-export consumers use the resolved current source instead of accepted_at/id sorting. Reconciled plays still require the matching current boxscore hash and ledger version. Drive rows carry play and boxscore receipt IDs; old normalized rows lacking them cannot be reused/exported as verified derived evidence. EPA/drive writes lock the game first and compare both expected acceptance receipts/current context before projection writes. EPA batches still update only matching existing game/source rows, never insert missing plays. Changed source/context/receipt returns a retry/held outcome rather than silently writing an older calculation.

## Export scope and measured query cost

The prior exactly-one source SELECT optimization did not validate receipts/current context and is not claimed preserved. Metadata remains bounded to chunks of 50 selected games. Default scan scope is 100, explicit max-games is 1..1000; zero and invalid/unbounded values fail before output creation. No scheduled/application/script caller of this exporter was found; its direct training consumers were traced. Resume uses after-game-id and preserves excluded-game accounting.

Measured synthetic SQLite query counts are below. Source and receipt categories overlap because receipt joins name both tables; total counts each SELECT once. Affiliation remains one batch per chunk.

| Games | Source SELECTs | Receipt SELECTs | Game SELECTs | Total SELECTs | Affiliation batches |
| --- | ---: | ---: | ---: | ---: | ---: |
| 1 | 16 | 10 | 8 | 30 | 1 |
| 10 | 160 | 100 | 62 | 255 | 1 |
| 50 | 800 | 500 | 303 | 1256 | 1 |

Regression ceilings per chunk of N games are source<=18N, receipt<=14N, game<=10N+3 and total<=36N+6. These are finite logical query budgets, not measured production latency/SLOs. Chunk selection respects remaining scan scope before source metadata validation; database paging can still read one bounded candidate page beyond the last scanned ID. A separately reviewed batched recorder API is the next optimization if measured platform latency makes this cost unsuitable. The readiness correctness gate must not be replaced by timestamp-only ranking.

Manifests disclose complete, limit_hit, has_more, max_games and chunk_size. Truncated/resumed shards exit 2, and both Laravel and direct Python training reject explicitly incomplete manifests before model/process/data work. No implicit shard assembler was added. A combined dataset needs reviewed identity/duplicate/availability/coverage and resource validation. Legacy manifests without the new provenance do not become live-certified merely because an older trainer accepts them for research.

## Frozen artifact provenance and fallback

Export rows retain exact check/acceptance-receipt IDs plus context/source hashes. Python carries the selected map unchanged into both evaluation and refit artifacts; missing old proof remains unknown. Live challenger admission rejects unknown provenance, changed current game context/projection or any later assessment/transition before simulation. The checker batches 50 games and admits at most 1000 training IDs. It compares stored receipt/check/current-game evidence; it does not reread every archive/player record or certify archive authenticity/scientific validation. These are bounded read-time observations rather than a globally locked corpus snapshot.

Same-second A/B/A receipt changes invalidate the old artifact even if final context and accepted timestamp match again. Unknown/stale optional challengers preserve the existing released forecast markets. No claimed win rate, calibration, model coefficient, price or approval policy changed. Existing artifacts lacking receipt evidence require explicit retraining/review for live challenger use; they are not silently rewritten.

## Verification and remaining operational gates

Clean exclusive disposable MySQL consumer replay: **50 passed / 234 assertions / 15.19 s**, covering current-context admission, dual-receipt EPA/drive fencing, official/CFBD proofs and export paths. Earlier concurrent SQLite/MySQL archive tests were invalid evidence: Storage::fake(local) shares a filesystem path across processes and one process erased another's fixtures. Those runs were not treated as regressions or passes; no archive/hash validation was weakened. Final engine/archive runs use an exclusive reservation. The existing official SUM assertion compares exact string representation so PDO integer-aggregate string output and SQLite integer output retain the same numeric expectation without truncation.

Full CFB Python suite: **18 passed / 42.187 s** in the existing local environment, including three new incomplete-manifest/exact-provenance/unknown-legacy tests. No installs or advisory requests occurred. Final full CFB SQLite, after root audit-command freeze: **505 passed / 2,159 assertions / 17.94 s**. Scoped Pint/diff checks cover the owning changes. New CFB consumer and producer contract files are included in the explicit MySQL profile.

Release gates: no deployment/production reassessment was performed; old unknown-context accepted rows and unsupported old validator families remain held. Explicit bounded audit/reassessment is needed before claiming data readiness. SyncOpponentHistoryCommand still has a timestamp-only skip subquery for final boxscores: that can omit old unknown rows from an explicit discovery batch, but cannot bypass the new consuming gates; it remains a reassessment-discovery/runbook concern. Source archive authenticity, complete ML artifact validation, prospective evidence, runtime cache/worker health and actual production query latency remain separate open gates.

Final source freeze: scoped Pint --test passed across 21 owning PHP/test paths; diff whitespace checks passed. No agent test processes remained when exclusive database/archive access was released to the producer agent. Parent integrated full-run evidence is recorded separately and must use sequential shared-storage execution.

## Final timing/venue feature-hash correction

Independent parent review identified that source-assessment context intentionally covers source identity/status/scores, not every feature fact. Four desired regressions failed (8 assertions): changing game date, neutral site, season type or venue left an artifact admitted without any new source receipt. This was corrected with a separate `game_feature_hash` in each exported source proof; the producer ledger/context/schema were not changed.

The hash uses explicit scalar game date/time, season/type/week, neutral flag, venue fields and linked canonical event ID/UTC start time. Export computes it from the actual game/event used for cutoff/features; runtime eager-loads current events in its existing bounded batches. Missing hashes are unknown; mismatches return `training_game_features_changed`. Python retains the exact proof map, including this field, unchanged. No claim of complete equivalence across all model features, membership, historical inputs, source archives or scientific behavior is made by this narrow hash.

Final focused verification after this correction: **29 passed / 137 assertions / 4.38 s**, including canonical kickoff change and missing-feature-hash rejection. Python provenance tests **3 passed / 0.002 s** verify exact field retention and unknown behavior. Scoped Pint passed. The whole CFB 505/2159 and disposable MySQL 50/234 totals above precede this last extension; the parent's final sequential integrated runs must provide its whole-suite/actual-engine evidence. The new cases are already included through the explicit MySQL consumer test path. No agent process or database/archive reservation remained when the final source freeze was sent.
