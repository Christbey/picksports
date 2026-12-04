# Git integration reconciliation — November 27, 2026

The observed remote main is `dcafb6193efdbff2e84b7df0f930547fc4578c57`, matching the last separately observed production release. The local `origin/main` at `922c16b` is stale by two commits. Reviewed local HEAD `a933c87` and actual remote main diverge by 30 local and 409 remote commits, with common ancestor `bbc150f`. Remote reads used existing authentication; no credentials were printed or stored in the private mirror configuration.

This is a structural reconciliation inventory and source assessment, not an integrated candidate or deployment approval. Shared Git HEAD, index, config, refs and packed refs remained unchanged. No reset, merge, commit, push or deployment occurred.

## Concrete reconciliation scope

Expanded status recorded 3,523 dirty/untracked files: 927 modified, 41 deleted and 2,555 untracked. Combined with the 30 committed local changes, the potential scope is 4,113 paths. Raw byte/mode comparison classifies 2,739 candidate-only changes, 801 matching actual remote, and 573 two-sided paths (355 modify/modify, 216 add/add and two delete/modify). These are semantic review candidates, not demonstrated textual merge conflicts. A further 388 incoming changed paths lie outside the candidate scope and must be retained rather than overwritten.

The two delete/modify documents are `docs/mlb_prediction_review_and_tuning_work_order.md` and `docs/operations/laravel-cloud-queue-workers.md`. Their retirement/archive intent must be reconciled with incoming text. Generated outputs and evidence are not automatically application source: the candidate-only inventory includes 673 output paths and 1,084 documentation paths. A wholesale overlay or staging every untracked file is inappropriate.

All 356 historical migration files match actual remote Git object bytes. The 24 additive candidate migrations are candidate-only. This establishes source identity only; production schema, primary PDO, TLS/grants, physical DDL and restore gates remain separate.

## Latest incoming hotfixes

The nine paths changed by the two commits beyond stale local origin were privately fetched and fully read, with byte hashes in the linked JSON evidence. The new `NflSnapshotTeamRatings` helper and its unit test are outside the local candidate scope and must be added. It returns frozen snapshot ratings only when the frozen team ID agrees with the current game side; it does not substitute current ratings.

`CanonicalSportPredictionResource` needs a semantic union. Incoming frozen NFL ratings, cached JSON/presentation behavior, quarterback adjustment, NFL board and CBB pregame fields must survive. Candidate current-game clock handling, `starts_at`/NFL `kickoff_at`, spread convention and entitlement fixes must also survive. Taking either complete file would discard behavior from the other branch. The incoming resource is not independently transplantable: its `marketFor`/`withCachedJsonArrays` model methods and expanded presentation DTO fields are absent in the current candidate. Retain and assess those actual-main dependencies in the private integration tree; do not add calls to missing methods. The current bounded market lookup is a possible equivalent only after an explicit semantic decision.

The NFL model card, Blade shell, frontend presentation tests and Safari Reader script also need semantic reconciliation. Preserve incoming captured-rating display and the early Reader wrapper while retaining candidate privacy/clock/unknown-data fixes and subsequent tests. `frontend/index.html` and `safari-reader-app.mjs` already match actual remote. The frontend owner is independently reviewing the incoming/current union; no browser execution or merged-source acceptance is claimed here.

## Private integration procedure

1. At an agreed coherent all-write freeze, capture exact source bytes and manifests, including local committed changes, dirty tracked files, intentional deletions and selected untracked source. Exclude real environment files, keys, runtime caches, dependencies and generated builds; retain evidence/output disposition separately.
2. In an owned private directory only, materialize common ancestor, reviewed baseline, actual remote target and captured candidate. Keep immutable snapshots and record remote ref observations before/after. Do not change shared Git metadata or the live working tree.
3. Compute the candidate change from common ancestor, including its 30 committed changes, rather than applying only the dirty delta to remote. Perform a three-way text assessment against actual remote; record clean textual merges separately from semantic decisions and binary/add/delete cases. Never resolve conflicts wholesale with either side.
4. Retain all 388 incoming paths outside candidate scope. Require explicit per-path decisions for the 573 two-sided paths and source/evidence/output classification for candidate-only additions. Preserve intentional deletion evidence.
5. Produce a private reviewable candidate tree and exact resolution manifest, then run relevant checks only after capacity coordination. Any integrated full-suite/native proof must bind that new tree; existing frozen/full and scoped receipts do not certify it.

The coordinated freeze completed at approximately 07:40 UTC. It captured 5,787 selected files, excluded 696 environment/key/dependency/build/runtime/output paths, and retained 41 pending deletions as unresolved baseline disposition. Source/status and relevant shared Git metadata matched before/after. Private snapshot `aca4a59d7d7819a9005a3d1205dafcaba527adf7` has reviewed baseline a933 as parent.

A real private three-way assessment against actual main produced tree `507daccc5759a47a00fb8f751e25c287ba69169f`, materialized as 6,035 files with 446 unresolved textual conflict paths. No automatic side selection occurred. The raw assessment and snapshot are immutable evidence; they are not an executable accepted candidate. The frontend owner is constructing a separate private nine-path union and malformed team-ID controls. Read-only origin identity remained dcaf at 07:41:37 UTC. Further per-path reconciliation and bound integrated checks are required. The CSV is the path-level structural inventory; the JSON binds private evidence, historical first-attempt corrections and limitations.


## Resolved private candidate: initial runtime checkpoint

All 446 textual conflicts now have assigned source resolutions in a separate private resolution tree. The raw assessment is unchanged. Ownership closed 121 backend paths, 221 frontend/API paths, 79 operations paths and 25 root paths. Eight export-ignored README blobs were explicitly restored; historical audit variants remain immutable and excluded from formatting. These are source decisions, not runtime acceptance.

Private Composer dependencies were copied and regenerated offline without scripts/plugins; class reflection confirmed private App/Tests/framework paths. The first allowlisted synthetic application boot passed `artisan --version`; `route:list --json` registered 324 routes. The [bootstrap receipt](private-integration-bootstrap-2026-11-27.json) binds 6,053 selected source files and zero remaining marker candidates. No real environment/config cache was copied. Later test repairs require fresh source receipts.

Initial focused runtime work has already found a CBB grading override incompatible with its parent signature; backend owns that repair and sibling review. Root's seven-file safety cohort exited zero with 124 assertions, but 27 missing-environment-file warnings remain attached to that first result. A comment-only private `.env` was subsequently created to remove that harness warning; its replay remains separate. Frontend and period-boundary tests also retain first-attempt failures rather than overwriting their evidence. No whole-candidate passing result or production readiness is claimed.


Further scoped private results: root's seven-file safety replay now passes 62 tests/124 assertions without warnings. Its first compact log path was accidentally reused; the separate warning-detail log preserves the original warnings, and the clean replay receipt explicitly records that evidence-handling mistake. The private application class map also resolves 2,230 `App` declarations without application boot/provider instantiation; this checks declaration compatibility, not runtime behavior. The [CFB artifact clock repair](private-cfb-artifact-clock-2026-11-27.md) separately binds genuine failing controls and 11/50 scoped passing checks. No totals here represent a full-suite pass.


The [declaration receipt](private-integration-declarations-2026-11-27.json) records all 2,230 privately autoloaded application symbols and all 324 registered route action/middleware declarations, with zero unresolved declarations. It does not instantiate controllers, dispatch HTTP requests, establish authorization behavior or certify supported workflows. The live shared inventory was regenerated separately: 6,527 paths, 2,577 targeted-reviewed, 3,207 inventoried, 41 deletions requiring disposition and 702 artifacts. Those shared counts exclude private-only repairs and do not establish exhaustive semantic review.


## Private pending-deletion reconciliation

Five obsolete private paths were explicitly retired with archived preimages: three previously fully reviewed unused runtime classes and the two original test files already migrated to standalone SQLite integration. Candidate-wide literal caller search found only the runtime declarations. All nine original test titles remain in the migrated files; profile test bodies are identical, and MLB fixtures use the reviewed numeric/observed-source contract. The incoming merge had already removed the unused notification preview class. The shared workspace's pending deletions were not changed. The [disposition receipt](private-runtime-deletion-disposition-2026-11-27.json) binds exact decisions and preimages.

This was necessary for test discovery: loading both old and migrated MLB files genuinely failed with a duplicate global helper declaration. The surviving nine cases then produced eight passes and one profile-rendering failure because the private Vite manifest had not yet been built; no test or product code was weakened for that missing prerequisite. A full default discovery-only attempt next found a separate duplicate Pest description from an automatic text merge. Backend owns that reconciliation. Full test execution has not begun; the remaining historical-document dispositions remain open.


The separately copied merged MLB Python package now passes 99 tests in 16.78 seconds of reported test time. All 36 source/package files and 7,984 dependency files remained unchanged; imports resolved to the private copied package. Tests fit small synthetic estimators with one BLAS thread and disabled executable-deserializer controls; they did not use production data or promote models. The [receipt](private-merged-mlb-python-2026-11-27.json) does not certify Linux runtime, fleet or scientific performance.


After the private frontend build, the retained migrated profile/MLB cases pass nine tests/132 assertions at128MiB, with source unchanged. Backend reconciled a byte-identical duplicate Pest test while retaining the complete distinct case set; full default discovery now registers9,296 tests without executing their bodies. Frontend has separate583-test, quality/typecheck, ratings4/8 and main/SSR build receipts. These checkpoints are prerequisites for the new immutable full-suite capture; they do not replace that run.


## First complete actual-main integration result

The [immutable integrated full checkpoint](actual-main-full-checkpoint-2026-11-27.md) finished with9,046 passes,246 failures,4 skips and59,064 assertions. All selected source/dependency/build/environment hashes stayed unchanged. Root and the three owners are repairing demonstrated failure groups on separate copies, preserving the failed baseline. Later private documentation and CFB resource overlays are excluded. This result replaces no earlier failure with an implied green release.
