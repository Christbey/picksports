# Proposed cooperative Elo writer and rollover ledger

Architecture plan for ELO-N01–03 and the durable part of ELO-N05. The disabled schema and baseline-admission first slice is now implemented and has targeted actual-MySQL acceptance; active writer adapters remain in progress. See `elo-integrity-first-slice-2026-11-25.md` for exact checkpoint evidence. The narrow MLB observation/factor guard is a separate approved slice. Keep CFB's existing audited initialization/rebuild path unchanged. No provider calls, automatic historical repair or fabricated legacy receipts are part of this design.

Use one purpose-built stable sport gate row for each of NFL, NBA, MLB, CBB and WCBB. This supersedes the original lowest-team proposal. CFB remains on its separate audited path; WNBA retains its existing cooperative gate until every WNBA writer can switch together under a separate review. Lock the stable gate before game, roster, team, pitcher, rollover or history locks. No cache lease may expire during publication. Direct SQL, external maintenance and old binaries that omit the gate remain outside the contract; drain old writers before enabling the new path. Every supported publisher must acquire the same gate, including writers for newly inserted games.

## Proposed additive schema

The stable gate and all four receipt/head tables are new. They do not retrofit invented receipts into existing sport history tables. Use bounded sport/entity enums validated in application code, not arbitrary table names. Polymorphic sport entity IDs have no pretend FK to a single sport table; validate exact model types and IDs under the gate and retain source snapshots.

| Table | Immutable identity and constraints | Required evidence |
| --- | --- | --- |
| `sport_elo_season_initializations` | Bigint ID; unique sport + entity type + entity ID + season + calculation version | Baseline kind; prior source table/record/hash or explicit declared-default policy; rating before, prior rating, finite factor, initial rating; model/config hashes; recorded timestamp with microseconds; unknown historical provenance explicitly labeled |
| `sport_elo_applications` | Bigint ID; unique sport + game ID + calculation version | Current source result/participant/schedule/pitcher fingerprint; model/config hashes; complete source snapshot; played-at timestamp and game-ID tiebreaker; application kind; recorded timestamp |
| `sport_elo_application_effects` | Bigint ID; FK application with restrict delete; unique application + entity type + entity ID | Team/pitcher identity; initialization FK; previous effect FK when known; rating before/after/delta; prior and resulting games-started counts for pitchers; fixed-scale snapshots |
| `sport_elo_entity_heads` | Bigint ID; unique sport + entity type + entity ID | Mutable projection pointer to current initialization and latest effect, active calculation version, current rating and latest chronological key |

Use decimal columns with enough capacity for existing values (proposed rating/delta `DECIMAL(12,4)`), a finite factor in `[0,1]`, SHA-256 hashes and JSON evidence snapshots. Normalize values at declared column precision before comparison or hashing; do not hash arbitrary MySQL floating-point JSON to decide equivalence. Initialization/application/effect rows are append-only model receipts, including quiet/delete/numeric API guards. Heads are the deliberately mutable index, updated in the same transaction as receipts and existing team/pitcher/history projections. No claim of raw SQL immutability follows from model guards.

The active calculation version is explicit. An existing receipt with matching source/config is an idempotent no-op; a different source/config under the same game/version refuses incremental publication. A version mismatch against an entity head requires reviewed activation, not an automatic reset. An approved reconstruction may create a new version's immutable receipts and then atomically activate its heads/projections through a separately reviewed bounded command. That activation interface is a release prerequisite, not an undocumented flag that makes unknown history approved.

## Baseline and legacy admission

For a new entity with no prior history and a null/default projection, record the declared model default at the time of initialization. For prior supported receipts, bind the exact prior effect and its source hash. Existing unversioned history or a nondefault projection without a receipt is `legacy_unknown`: preserve it unchanged and refuse automatic certification. Provide an operator workflow with required sport, season and at most 100 explicit entity IDs, dry-run by default. Its review material must contain exact existing history IDs, current projections, configuration and any source consistency checks. Applying an approved baseline records what was verified now; it does not pretend to prove the historical model or original observation time.

Preserve NFL's existing week-zero baseline history rows. Link them only through explicit current admission evidence; never silently manufacture an initialization that claims the old row was originally audited. CBB/WCBB explicit preseason rollover may legitimately run before any completed games: create each approved initialization once, atomically update the projection, and let later retries reuse it without compounding. A changed factor or baseline is a conflict requiring reconciliation. One team's history row cannot mark every team's rollover complete.

MLB team and pitcher season initialization must use the same sport gate and explicitly separate entity types. The current standalone command needs a reviewed season/version identity before it can promise once-only offseason semantics. Valid direct factor application remains an imperative operation until that interface is approved; do not silently relabel it idempotent.

## Lock and transaction order

1. Begin a transaction on the selected model connection; all source and projection models must use that same connection.
2. Lock the stable sport gate. Resolve the current complete requested game set after the anchor for bulk operations.
3. Lock current game rows by ID. For MLB, lock the relevant current pitching-stat identity rows in stable ID order before selecting pitchers.
4. Lock team rows, then pitcher rows, each by ID. Lock entity heads in entity-type/ID order, then existing initialization/application/effect/history rows in stable identity order.
5. Validate complete observed final facts, participant identity, model/config compatibility, paired history, baseline and chronological admission. No provider download or external process runs under these locks.
6. Calculate from the locked baseline. Write immutable receipts, both team and any pitcher history rows, current projections and head pointers atomically. Any write failure rolls back every change.

A duplicate per-game call returns the matching receipt without changing projections. A partial legacy pair or a changed completed result refuses incremental application. Locking alone does not establish correct ordering: the new chronological key must be strictly later than every affected entity head. Require an observed date/time; do not invent midnight to order ambiguous same-day games. A corrected or out-of-order result goes to an isolated reconstruction candidate. Preserve CFB's distinct transfer-rounding and no-tie policy instead of applying generic math to it.

## Bounded implementation slices and acceptance

- Schema/models and baseline admission first: no change to active writers until constraints, immutable API guards, legacy-unknown behavior, forward-only rollback and an upgrade preserving old rows have actual MySQL proof.
- Rollover service plus NFL/CBB/WCBB command adapters: prove explicit empty-season retry is once-only; failure between projection and receipt leaves all rows unchanged; partial NFL markers cannot suppress missing teams.
- Ordinary shared and MLB writers plus standalone MLB adapter: prove stale loaded objects use current ratings, one-sided existing history refuses, and failure after a first history insert retains every team/pitcher/history byte. MLB pitcher identity, counters and baselines belong in the same atomic publication.
- Independent-process MySQL admission: competing games sharing an entity, same rollover, normal calculation versus offseason rollover, and a newly inserted game versus a scoped reconstruction must serialize or refuse without lost updates. Test timeouts fail closed; observe lock order and bounded transaction duration. No cache-only proof substitutes for these tests.
- Version/correction activation last: explicit, bounded dry-run/apply workflow with audit receipts and current-source rechecks. No automatic rebuild, provider refresh or broad backfill is authorized by a normal calculation call.

These are design and acceptance requirements, not executed evidence. Migration `2026_11_26_060000_create_sport_elo_integrity_tables.php` implements the disabled first slice. It does not close the active writer, rollover or correction/version activation gates.
