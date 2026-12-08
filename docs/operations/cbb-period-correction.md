# Reviewed CBB7959 period projection correction

This narrowly scoped path corrects away half allocations from 33/51 to the official 35/49 for event 401928625. Home 30/31, finals 61–84, identity, game timestamps, team/player/play rows, predictions, approval state and detail status are outside the apply operation. The existing v1 team-total evidence remains unchanged. Configuration alone never establishes an applied correction.

## Evidence and authority

`config/cbb_period_corrections.php` pins the exact retained public ESPN HTML bytes and reviewed compatibility policy. The actual `page.content.gamepackage` observation supplies event UID/date, sport/league, sides, scores, period allocation, final state, venue and attendance. It is explicitly public HTML, not an API summary. HTML has no observed season-year field; season 2027 is bound separately through the stored game and official 2026–27 context. Unavailable original API-summary metadata is recorded separately, without inventing recovered bytes or acquisition history.

Admission requires an independently verified, already applied v1 team-total qualification and its pinned official PDF. The PDF is the existing versioned school publication, whose first page prints the official allocation. An immutable candidate declaration records the complete preimage, physical database target, predecessor, exact old/new representation and unchanged component fingerprints. Private content-addressed objects are candidates until SQL application linkage and current postimage independently verify. Mutable manifest status is never authority.

## Inspect, review and apply

`cbb:correct-official-periods 7959 --espn-observation-file=/private/path/retained.html` defaults to read-only inspection: no object staging, SQL writes, locks or provider calls. Review the returned physical target, fingerprint and evidence before any separate authorized apply. The same retained file, exact fingerprint and configured review reference are required with `--apply`. The command never fetches evidence. A stale preimage, partial registration, orphan corrected row, altered context, source, proof, core pair or linkage refuses.

Apply stages immutable candidate evidence, then locks and rechecks the SQL preimage. One compare-and-set changes only `away_linescores`, preserving displayValue-only shape, other period metadata and timestamps. Both application links and explicit v2 current qualification are committed atomically. Final callback-free SQL checks catch side effects. Failed SQL may leave unregistered candidate objects; those objects are not successful application receipts. Exact repeats acknowledge the existing verified decision with zero SQL mutation and no new objects.

## Final-period sync absence contract

The preserved November 28 shared ESPN review (`docs/production-readiness/frontend-espn-shared-ingestion-three-complete-2026-11-28.md`, line5, older commit `eda7139624bb31c56c10d744fb4c2e3bb6b5797d`) recorded different scoreboard/summary absence handling as an unproven source question, not a deployed fix. The details trait assignedNULL for absent `header.competitions[0].status.period`; the scoreboard-summary fallback preserved the stored value. Main scoreboard ingestion already skips business updates for an existing locked final game, so its nullable DTO alone does not prove a reachable final-row overwrite.

CBB details now preserves a known period only when the fresh locked Game was already `STATUS_FINAL` and the actual incoming period is absent orNULL. Existing official-source admission runs first: an active correction still refuses a missing required observation rather than treating preserved metadata as qualified current evidence. Explicit source values retain their existing contract. Live games, newly created games and existingNULL periods remain unavailable; this prevention does not infer2, repair CBB7959, complete a detail stage, or broaden another sport's parser/status policy. The real stored-row mutation history for CBB7959 remains unproven.

## Recurrence and independent holds

Every retained admission verifies the original v1 proof in its historical period context, the actual PDF/HTML bytes, unchanged current identity/finals/core pair, decision, physical target, v2 postimage and exact application links. An active correction never silently recreates v1 evidence from the corrected row.

Normal CBB detail ingestion prepares the real decoded incoming header and optional gameInfo outside the identity transaction. It archives canonical decoded evidence, explicitly not raw wire bytes. Source identity contains only actual decoded header/gameInfo facts and format semantics, never processing wall-clock time. Identical polls reuse the same immutable object, source row and application linkage without changing their original SQL timestamps; those timestamps indicate first retention, not provider freshness. Changed decoded facts produce distinct evidence. Inside the transaction it verifies the prepared observation and current proof. Only the acknowledged original 33/51 allocation or observed convergence to 35/49 is admitted; current corrected periods remain intact and the original incoming payload is unchanged. A third allocation, incomplete periods or identity/context drift refuses before period overwrite. The residual scoreboard-summary writer refuses an active correction before DML until it has a separately reviewed observation path. Other sports and unconfigured CBB retain default behavior.

The v2 proof resolves only this reviewed period conflict. Player/play stages must independently admit current data before detail completion. Production evidence observed zero stored plays; this period path cannot establish full-feed health or authorize model replay, database cleanup, provider refreshes or deployment. No production apply has been authorized by this document.

## Validation boundary

`tests/Feature/CBB/CbbOfficialPeriodCorrectionTest.php` uses synthetic in-memory SQLite and fake private storage. It covers read-only inspection, atomicity, idempotence, representation preservation, tamper and stale-plan refusal, actual decoded-header recurrence/convergence, stage holds, scoreboard refusal and other-sport default hooks. Native validation requires a separately provisioned empty synthetic schema and verified local server/account scope; never run reset/migration tests against preserved qualification clones or production.

`tests/Integration/MySql/CbbOfficialPeriodConcurrencyTest.php` uses a standalone synthetic database and independent PDO peer. It verifies native JSON compare-and-set with metadata/key-order and scalar carrier preservation, blocked peer writes while the actual game/core locks are held, committed stale preimage refusal, and peer-visible rollback plus safe retry. Native JSON equality is semantic; the locked whole-preimage fingerprint and exact current postimage remain mandatory.
