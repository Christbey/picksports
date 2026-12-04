# Generic prediction/API source review — in progress

The coverage CSV records 50 complete preexisting current source reads plus one fully read authored adapter across generic schema/public allowlists, request/query/resource/presentation/access paths. Earlier targeted reviews are not claimed as another set of never-reviewed files. Full-file source depth is distinct from delegated producer, full-feature or whole-app acceptance. The adjacent prop UI, real controller bindings, formatting/types and time presenter are included. Large model/analyzer internals were traced only at the actual recommendation/date-option entry points and are not counted as full reads.

## Proven NFL kickoff repair

Actual legacy NFL prediction HTTP responses exposed a kickoff and enabled the research-retry affordance for nullable missing clocks and the precisely identified old imported midnight carrier, even while adjacent `starts_at` was null. Before: two semantic failures and one explicit stored-midnight/zero-projection positive, 12 assertions in 2.13s. The actual NFL board `kickoffLabel` consumes `kickoff_at`, so this affected displayed time. The legacy resource now reuses the existing strict current-start helper for both kickoff and future retry eligibility; administrator/status requirements are unchanged.

A separate published canonical NFL HTTP control demonstrated missing `kickoff_at` despite a known `starts_at` (one semantic failure, three assertions, 1.64s). Its resource now maps that field through the same current helper, preserving legacy/canonical response parity and unknown/null behavior. Shared clock helpers, ingestion, snapshots, history, approval and model math are unchanged. No research mutation was executed or certified.

After: **104 tests / 2,113 assertions passed in 4.21s**, comprising four new controls plus existing prediction endpoints, NFL board context, prediction source selection and seven-sport canonical Vue reads. Exact three-path Pint passed. The client type now explicitly declares optional-nullable `kickoff_at`; actual Vue typechecking passed. The prediction game's OpenAPI object is already nullable/open, so no schema weakening or artifact regeneration was needed. Earlier Nov26 global frontend/build receipts remain their earlier source scope; the new Nov27 erased type addition is separately typechecked.

## Source observations awaiting concrete proofs

These are not completed fixes or claims of actual exploitation/data corruption:

- Legacy MLB `availableDates` formats mixed venue civil fields as UTC, unlike the authoritative observed-start/date-only policy. Actual controller and matchup-board consumers are reachable; endpoint controls are still needed.
- Legacy audit `result_finalized_at` aliases mutable game `updated_at`; this does not establish a finalization receipt.
- `SportPredictionFeatureSnapshotQuery` hydrates all historical snapshots for the selected prediction IDs before deduplicating. A bounded latest-row SQL selection should preserve generated-at/id ordering, but needs hydration-count and backdated-ID controls before implementation. Current row-body size remains a separate limit.
- Metadata numeric helpers accept numeric strings that can become nonfinite floats or fractional counts; no actual endpoint/control proof yet, and no global numeric-policy retuning is claimed.
- Embedded player active injuries still serialize unqualified source clocks through date casts rather than the newer raw/unverified observation contract; actual HTTP and schema controls remain necessary.
- Outside the repaired NFL single-date path, other player-prop date/range predicates and unsupported futures entity filters require contract-specific scope controls; source concern alone does not establish a cross-engine coercion finding.

No providers, external sports facts, training, paid refreshes, messages, production mutations or whole-suite acceptance were involved. This review continues beyond the clock slice.


## Adjacent prop chain source disposition

The 20 additional full reads cover actual page-to-board/controller binding, abort/disposal checks, filter/view restoration, stale-data recovery labels, null display formatting, selected-side probability and probability-point units, strict stored-price display, push handling, sample-window labels and generated player links. No additional mirrored tests were written for unchanged wrappers/components. These source reads do not certify empirical calibration or the complete underlying analyzer. The existing board query requires nonnull recommended side and a qualifying stored confidence score; its emitted recommendation contract differs from the raw all-quotes endpoint.

The source diagnosis that led to the repaired companion was: `NflPropGameTime` derived labels with the permissive datetime service, and the date-option query omitted imported-clock classification metadata. The repair below proves that case while preserving real imported midnight and bounded metadata. A presentation-helper-only replacement would have been insufficient.


## Prop line/calendar companion — current checkpoint

Six actual local controls established three semantic failures (old imported missing-clock label, metadata-omitting date options and a missing stored line becoming a zero-line recommendation) and three passing positives (real zero, raw-null quote and imported real midnight): 12 assertions in 1.77s. The read repair rejects only incomplete/nonfinite recommendation lines, leaves raw quotes and all stored statistics untouched, and adds a processing-only board cache namespace. No analysis, regrading, model mutation or cache purge occurs.

The new NFL calendar reader preserves the supplied model connection, streams small metadata projections, applies a 65,536-byte SQL bound before model JSON hydration and delegates exact source classification to the unchanged `NflGameStart`. It supplies both date options and date predicates; cards share the same strict time presenter. Over-budget possible midnight carriers remain unknown calendar inventory. Known nonzero clocks remain known without decoding unrelated oversized metadata. Unsaved date-only presentation remains compatible. The adapter does not establish a durable admission fence or an atomic snapshot across every later query; broad metadata/maximum-volume admission remains separate.

The final companion cohort passed **21 tests / 86 assertions in 2.40s**, including five after-only companions for named/colliding database targets, SQL projection before hydration, full-model oversize behavior, cache separation, unchanged stored statistics and imported/nonzero positives. The initial functional stage was separately 16/68. Nine exact PHP paths passed Pint `--test`; actual Vue typechecking passed after nullable raw-time declarations. No new native-engine claim follows from these SQLite controls. Only an additional direct NFL raw-date HTTP regression is outside checkout: the runtime raw route is already repaired through SportPlayerPropQuery’s delegation to this adapter. The pending test would explicitly exercise GET /api/v2/sports/nfl/player-props?date=YYYY-MM-DD with an identified old missing-clock carrier. The 21/86 cohort covers the adapter and board route plus raw NBA null quotes; it does not independently certify that NFL raw-date caller. No remaining failure on that caller has been demonstrated.

Current owned runtime and tests were coherent/green when root captured its immutable 6,416-source / 15,860-dependency / 205-client-fixture checkpoint. This final report/coverage append was saved afterward and is not claimed to be in that frozen source manifest. No intentional red tests remain in these owned files. The root whole-PHP run is a separate pending certificate; earlier Nov26 global frontend/build receipts retain their original scope.
