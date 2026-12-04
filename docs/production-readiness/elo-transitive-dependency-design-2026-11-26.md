# Guarded Elo transitive dependency admission — November 26

Architecture approved; bounded writer implementation and initial SQLite regression checks are complete. Additional native-engine, graph-integrity and input-consumer acceptance remain open. No new schema is required or reserved at `160000`. The existing immutable applications, complete expected-effect maps, restrictive previous-effect/initialization links and hashed rollover evidence already describe the native input graph. Registry capability and runtime mode remain disabled by default. No stored history is silently replayed or rewritten.

## Verified gap

The direct guard verifies a current head's immediate game and its own pending post-cutoff events. That is insufficient when A's rating came from A–B and B's input came from B–C. A later correction to B–C can leave A–B's immediate source unchanged, so A–D extends a stale opponent input. The same ancestry can escape receipt reuse and hide behind a previous season's initialization.

Desired before-proof reproduced **three semantic failures / one unchanged-chain control passing, six assertions, 1.96 seconds**. Cases cover ordinary A–D extension, A–B receipt reuse and a 2026 rollover after a 2024 correction hidden behind 2025 initialization and final games. Logs: `/tmp/picksports-elo-transitive-before.log`. This does not invalidate earlier direct-source guard proofs; it identifies the broader graph they did not certify.

## Contract

For a new application, start from the current participants' head effect/initialization roots. For reuse, include the immutable requested application's roots. For rollover, include every selected roster head and its initialization chain. Every application represents a complete pair (plus the complete MLB pitcher pair when present), so both opponents' expected initialization and previous-effect inputs are dependencies. Application-level traversal is conservative: MLB team and pitcher effects share one application/source receipt and are validated together rather than claiming a minimal mathematical subgraph.

Traverse both each effect's previous effect and its initialization. A rollover initialization traverses its `prior_effect_id` and its hashed `evidence.prior_initialization_id`; this retains ancestry across seasons with no games. Only an exact validated declared-default or explicitly reviewed legacy baseline is an opaque boundary. Its retained source/history linkage must still match. Do not fabricate native receipts or claim the review proves every earlier historical game was included.

Validate same sport/version/configuration, typed entity identity, complete effect membership and hashed payloads, expected input/output values, legacy history identity/value/date/counters, chronology and current game/pitching source fingerprints. Missing, cyclic, contradictory or out-of-policy edges refuse. Correction causes an admission refusal with bounded record IDs; it does not overwrite immutable receipts, undo a stored rating, generate a replacement or scan/rewrite all forecasts.

## Planning and locking

The stable sport gate is first. Discover the bounded immutable dependency plan before source-game or entity locks, using existing head/application previews. Include all ancestor source-game IDs in the sorted source lock set before entities/heads. A stale preview may not add late locks: current root/head drift or changed receipt identity must refuse and retry the operation explicitly.

Current locking reads then validate all planned source values and receipt/history identities. Preserve the shared order: gate → sorted game sources → pitching observations → entities → heads/receipts/history. The graph cannot widen after source locks. Independent MySQL cases must force an old repeatable-read snapshot and a concurrent ancestor correction, and prove no older partial plan extends the projection.

## Bounds and implementation evidence

Implemented hard caps are 5,000 applications, 20,000 effects and 10,000 initializations, with at most 32 KiB per stored receipt and 16 MiB cumulative receipt JSON. Use scalar ID/count preflight and bounded raw batches; stream receipt decoding/verification rather than hydrating a whole graph into Eloquent models. Iterative traversal avoids unbounded PHP recursion. Bind the graph policy and limits into the guarded configuration fingerprint. Existing 10,000-game and pitching observation limits still apply to the resulting source lock set. Abort at the sentinel; never truncate and publish.

Meaningful tests must include unchanged chains, opponent-only corrections, reuse, rollover/no-game seasons, MLB pitcher ancestry, missing/wrong links, cycles, legacy/default boundaries, graph/byte sentinels at 128 MiB and current-read races. Effective maximum-volume memory/lock duration and production compatibility remain acceptance gates; a refusal ceiling is not proof that the maximum allowed graph is economical.

## Separate input-consumer gate

On-demand writer refusal does not erase a previously stored rating. New forecast input admission must also refuse a guarded rating with invalid ancestry; stored forecast history is retained. Trace the actual snapshot/model input consumers and propose that integration after writer proof. Until that work and external admission/volume gates are complete, the real registry must stay empty and mode off. This graph slice alone is not global forecast invalidation or full production certification.


## Current local evidence

The focused writer/rollover replay passed **64 tests / 251 assertions in 4.14 seconds under 128 MiB**, with exact-path Pint. It includes eight graph-specific cases: three originally failing correction paths, unchanged-chain extension, an application-count sentinel, oversized stored JSON refused before selecting the body, cumulative JSON budget refusal and a corrected ancestor retained through two otherwise empty rollover seasons. Logs: `/tmp/picksports-elo-transitive-resource-final.log` and `/tmp/picksports-elo-transitive-resource-pint.log`. Scalar byte preflight uses `OCTET_LENGTH` on MySQL or SQLite blob length; current verification uses locking reads before transferring the body. This does not certify native locking or effective maximum graph volume.

The first resource replay had 63 passes and one overly narrow exception-class expectation: that fixture exposed the existing immediate predecessor guard first. The improved fixture advances both endpoints after the corrected ancestor so the graph is necessary. Its next replay had one test-only count mismatch because two legitimate rollovers create eight additional legacy history rows. The final assertion preserves the exact pre-refusal history bytes instead of assuming every history row represents a game. No runtime guard was relaxed for these expectations.

Five-sport closure controls are prepared but not yet replayed. Missing/cyclic/contradictory receipt controls, MLB pitcher-specific transitive input, current-read native races and effective maximum-scope capacity remain explicit gates.

## Proposed read-admission slice (not implemented)

Targeted consumer tracing confirms that writer refusal leaves a material read gap:

- `CanonicalTeamInputSnapshotBuilder::teamInputs` reads mutable `Team.elo_rating` for canonical snapshots.
- `AbstractPredictionGenerator::eloRatingsForGame` supplies the same mutable values to legacy shared generators.
- MLB `GeneratePrediction::getTeamElo` prefers history and falls back to the team projection. `getPitcherElo` separately selects probable-starter history, rotation player ratings, depth-chart history and recent-start averages. Guarding only the two team projections would omit these pitcher/history inputs.
- Basketball metric builders persist injury-adjusted ratings derived from team Elo. A direct-rating check alone cannot attest that an older derived metric used the same valid dependency graph.

Proposed service: `EloInputAdmission` returns exact fixed-scale rating values plus nonsecret admission evidence, never a bare boolean followed by a second unguarded rating read. For a supported active/admitted sport, select the resolved game/model connection, take the stable sport gate, plan the bounded dependency closure and source lock set, then lock current sources, selected entities and heads in the established order. Validate capability, physical target, configuration, exact projection or selected history/effect linkage, graph closure and requested forecast cutoff before returning an immutable value/evidence map. Missing guarded linkage, corrected ancestors or stale source plans refuse; no default/current/history fallback repairs an invalid managed input. Configuration off after durable admission must refuse rather than bypass. Truly untouched legacy sports retain explicitly labeled existing behavior; CFB and WNBA remain outside this adapter.

Admission evidence should include policy/configuration hash, exact head/effect/initialization identities, selected history identity where relevant, dependency-plan fingerprint, physical target fingerprint and one captured UTC admission instant. Snapshot consumers must use the returned scalars and retain evidence. This proves validity at that admission boundary, not perpetual validity after a later correction; stored forecasts are not rewritten. Historical/replay consumers need an explicit as-of contract and cannot silently substitute a current head.

MLB needs a typed list of all actual selected pitcher/history inputs (including recent-average members) before admission; limiting the check to the probable starter would leave the remaining fallback branches unguarded. Derived metric producers/readers need a separately reviewed matching-input evidence policy. Desired regressions cover corrected opponent ancestry rejected by actual canonical generation, unchanged values/evidence retained, no-op legacy/default-off behavior, durable admitted flag-off refusal, named connection, old repeatable-read root drift, MLB history/rotation/average paths and no stored forecast mutation on refusal. Architecture and ownership review precede those consumer edits.


## Newly known ancestor-final completeness

A separate desired regression reproduced **one semantic failure / thirteen controls passing, 52 assertions, 2.42 seconds under 128 MiB** after the initial graph implementation. The source inserted a previously unknown B–C final before the retained B–C → A–B chain; a later A–D application incorrectly extended A because the new final involved neither target team. Log: `/tmp/picksports-elo-transitive-range-before.log`. The thirteen controls include all five guarded sports' unchanged/corrected native pair chains.

The candidate follow-up derives entity/season/through windows from every retained application's complete expected-effect map. It expands the bounded, scalar-preflight source range before game/entity/head locks, then checks every current final inside each ancestor input window. A known post-baseline final without a retained native receipt refuses. Exact reviewed cutoffs remain opaque; later ancestor-only finals outside the input window do not retroactively invalidate that older input. Cross-season windows remain in the source plan even when target heads have rolled forward. Source ranges may conservatively include extra entity/season combinations, but never truncate a budget excess. The focused follow-up passed **72 tests / 280 assertions in 4.86 seconds under 128 MiB**, including the five guarded sports, same/prior-season ancestor completeness and a later-final positive control. Log: `/tmp/picksports-elo-transitive-completeness-after.log`; exact three-path Pint passed. Native race acceptance remains open, so this does not yet certify full DAG admission.


Four native MySQL controls are prepared in `tests/Integration/MySql/EloTransitiveDependencySnapshotTest.php`: an ancestor-only correction committed behind an old repeatable-read snapshot, newly inserted ancestor-only prior-final discovery behind that snapshot, an ancestor range INSERT blocked before entity locks, and rollover current-read validation of a corrected opponent source. These are independent PDO-connection cases, not claimed as executed results. Existing independent-process coordinated writer races must also be replayed against the new graph. The new source has no migration dependency beyond the existing guarded Elo tables; a scoped historical-schema copy would not certify the separate current 23-additive upgrade gate.


The final local writer checkpoint passed **74 tests / 288 assertions in 4.33 seconds under 128 MiB** with exact-path Pint (`/tmp/picksports-elo-transitive-final-local.log`). Added cycle admission and rollover completeness. A deliberately damaged cycle was rejected even after its application payload was rehashed consistently; ordinary receipt models do not permit these test-only raw corruption writes.

The first empty-season fixture was not a valid dependency proof: a new B–C game in 2025 cannot change A/D's earlier 2024 input unless a later A–B consumes B's rolled head. The corrected fixture establishes that 2026 A–B dependency first. Removing only the complete-prior-season-window fix then reproduced **one semantic failure / one assertion in 1.70 seconds** (`/tmp/picksports-elo-transitive-empty-season-corrected-before.log`); restoring the fix passed. The earlier invalid expectation is retained as diagnostic history, not evidence of the defect. Retained rollover initializations now add explicit whole-prior-season windows, including seasons without games; `through=null` means that logical scope and does not fabricate an event timestamp.


## Scoped native acceptance

The current graph runtime passed **85 tests / 340 assertions under 128 MiB** across independently recorded MySQL chunks: four new current-read/range controls (18 assertions, 39.05 seconds), seven existing current-read/independent-process controls (34 assertions, 68.48 seconds), and 74 graph/writer/rollover controls (288 assertions, 15.10 seconds). MySQL 8.4.6 used an exact owned socket-only fixture, networking disabled; the schema was the captured **21-additive subset: 377 ledger rows / 269 tables**. This does not cover the incoming `150000`/`170000` migrations or certify the current 23-additive application.

The first native attempt retained a test-only rollover expectation failure: the existing same-season direct pending scan correctly refused before graph verification. The strengthened fixture rolls all four entities forward, processes the next season and then corrects the older opponent source behind a consistent-read snapshot. It now specifically exercises the transitive initialization path. Only that test file changed for attempt 2; runtime bytes stayed identical. The failed attempt remains recorded rather than being replaced by the later pass.

The private verification copy contains 4,274 source paths and seven declared current Elo overlays. Application/model/test/vendor reflection and base/storage probes resolved inside the private copy, with no real environment, config cache or external symlinks. All source, live overlays and synthetic environment hashes stayed unchanged. Actual dependency bytes stayed unchanged; only the explicitly allowed generated `vendor/pestphp/pest/.temp/test-results` changed. Both attempts verified the exact server identity before shutdown; the process exited normally and PID/socket were absent. Private MySQL ownership was explicitly released.

Receipts: [initial capture](elo-transitive-isolated-2026-11-26-attempt1-capture.json), [class/base/storage probe](elo-transitive-isolated-2026-11-26-attempt1-probe.json), [attempt 1 cleanup, including failed expectation](elo-transitive-isolated-mysql-2026-11-26-attempt1-cleanup.json), [test-only follow-up overlay](elo-transitive-isolated-2026-11-26-attempt2-guard-overlay.json), and [attempt 2 cleanup](elo-transitive-isolated-mysql-2026-11-26-attempt2-cleanup.json). Logs retain the corresponding `/tmp/elo-transitive-isolated-mysql-2026-11-26-attempt{1,2}-*.log` paths. Exact current hashes are in [author review coverage](elo-transitive-dependency-2026-11-26-coverage.csv).

Read-admission and resolved-connection forecast persistence remain separate necessary fixes. Native graph acceptance does not activate any registry/configuration gate or rewrite stored forecasts. Maximum-volume runtime, lock duration and live deployment/source compatibility remain open.
