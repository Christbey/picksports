# CBB published scorebook admission

The CBB7959 recovery is a separate published-ledger source, not an ESPN feed or tracking/EPA qualification. Shipping this capability or its reviewed configuration does not import or admit anything. No production application is established by this document.

The reviewed Lindenwood school HTML provides two direct play tables (263 and279 observations). Its final84–61 and halves35/49 versus30/31 reconcile to the reviewed school PDF and printed team totals. The original ESPN33/51 away allocation remains preserved in its separate period decision. Admission requires an independently applied and reverified v2 core/period qualification; it cannot clear that hold with a config flag.

## Field contract

Source identity is the exact HTML hash, period table, printed row ordinal and canonical cell hash. There are no printed row IDs. Every `espn_play_id` staysNULL; source ordinals are not ESPN sequences or athlete IDs. The application manifest maps each actual database row ID to its source identity and full persisted row fingerprint.

One printed action row is one event. The accessibility Play column repeats the same action and is checked for equality, not imported twice. Only the finite supported action labels classify shooting/made/assist-event/turnover/foul booleans. Unknown labels, ambiguous side/shape, conflicting score snapshots, row coverage or numeric reconciliation refuse the entire batch. The actor column is not possession.

- The116 printed`--` clocks stayNULL. No carry-forward or fabricated terminal event.
- Only80 explicit scoreboard observations receive home/away scores; other rows stayNULL. `score_value` staysNULL rather than invent a numeric source field.
- Possession, expected points, true EPA and EPA timestamps stayNULL. `is_epa_eligible=false` is an explicit capability decision; it is not a substitute for consumer guards.
- Action text is the directly rendered observation. No player identity resolution, provider ID generation or player-stat aggregation occurs.

Event-type counts validate the PBP against printed team totals; team statistics continue to come from the independently qualified printed totals. The enclosing final scorebook supplies final status. A542-row count alone cannot certify completeness, timing, possession, EPA or model coverage.

## Inspect and apply

`cbb:recover-published-scorebook {game} --scorebook-file=... --primary-file=...` reads existing bounded files only; it never fetches. Inspection validates exact HTML/PDF bytes, current core/period proof, context and empty play preimage, then returns a target-bound fingerprint and complete plan. Separate review and isolated/native qualification are prerequisites to production execution.

Explicit `--apply --fingerprint=... --review-reference=...` requires the exact reviewed plan. Evidence objects are created privately with conditional/exclusive writes before the game transaction, and assert no successful application on their own. Under the Game lock, the service rechecks the entire preimage and requires an EMPTY initial play set. It inserts the whole projection and source/manifest mapping atomically, verifies every row and untouched game/team/player/prediction state, and performs raw SQL postcondition reads after model callbacks. Failure rolls back all SQL application/linkage; unregistered candidate objects can remain as honest failure evidence.

Repeat requires actual source-byte read-back, exact source/manifest/row mapping, current physical target/context/core/period proof and all persisted fingerprints. It returns0newimports and performs no DML. Tampered or orphan rows, changed context/source/policy, incomplete mapping or unrelated preimage drift refuse; do not reset or rebind evidence to make the operation pass.

## Runtime ownership and consumer limits

CBB SyncPlays re-verifies an acknowledged school batch before ordinary provider work and returns qualified retention with0imports. UnknownNULL-ID rows refuse. A second guard under the normal writer’s Game lock prevents a school batch admitted during provider acquisition from being deleted/replaced. Configuration or owner drift cannot remove this protection. A populated later ESPN feed needs a separately reviewed source transition; it cannot silently overwrite the school namespace.

CBB detail-stage admission recognizes only that independently reverified retained source proof, never stored row count. Current fresh player outcome, team admission, period and quality holds remain required. Its result explicitly reports `published_ledger=true; tracking=false; possession=false; epa=false`.

The scheduled CBB EPA command excludes protected school batches before its existing selection limit and reports them skipped/unavailable. Explicit requests fail. Other eligible games still run. Each selected CBB game is rechecked under its own Game lock before existing calculation/write, closing a source-change race without a season-wide transaction. The shared basketball hooks are pass-through by default; other sports retain their original behavior. Direct CalculateGamePlayEpa also refuses protected rows under its existing owner lock. No EPA timestamp stamping or false EPA completion is allowed for this source.

Source verification uses inherited bounded object read-back, including reads under qualification/game locks. Storage failure is refusal, not evidence of no data. Published-ledger readiness, ordinary details completion and season row coverage do not promote tracking, possession, EPA, predictions or approvals. Consumers still apply their independent completeness and provenance contracts.

## Qualification

Synthetic tests cover atomic rollback, unchanged components, unknown field preservation, exact zero-DML repeats, source/mapping/row/context tampering, current core/period dependency, admission-stage holds, provider-work interposition, scheduled/direct EPA refusal, ordinary neighboring work and per-game source-change recheck. The December 7 isolated qualification passed 204 SQLite tests with 884 assertions and 43 native MySQL tests with 214 assertions, including three tests using distinct PDOs and server connection IDs. The native controls verify import visibility and the Game-lock boundary against EPA processing, including an independently committed import after EPA selection. They use two connections in one process; calculator mocks verify call/refusal and lock ownership, not numerical EPA correctness. The contending peer exercises the import lock entry rather than a second complete import. These controls do not prove multihost scheduling, crash recovery or storage/SQL atomicity. The retained, hash-pinned official HTML, PDF and contradictory original ESPN HTML were separately rehearsed against synthetic game/team ownership and current core/period qualification: all 542 printed rows and team totals reconciled, 116 missing clocks and 80 explicit score observations were preserved, repeat performed zero DML, and row tampering refused before a rolled-back test alteration. Tracking, possession and EPA remained unavailable. These scoped checks are not a production-data replay, publication, full restore or production recovery proof. Exact deployment and production verification remain separately owned release steps.
