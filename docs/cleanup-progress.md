# PickSports cleanup progress

Scope: the six-area cleanup requested December 5, 2026. This is a local source
cleanup, not production deployment or scientific model approval. Historical
verification continues to apply only to its recorded revision and environment.

| Area | Deliverable | Completion boundary |
| --- | --- | --- |
| 1. Documentation | Task-oriented documentation index, historical navigation and current status | Preserve historical evidence and carry unresolved requirements forward. |
| 2. Artifacts | Read-only inventory tool and retention guidance | Inventory is not deletion approval; relocation requires verified retrieval and updated references. |
| 3. Scheduler | Focused registration files and registration-equivalence verification | Preserve registration order, timing, arguments, guards and locks; never execute scheduled jobs as a cleanup check. |
| 4. Prediction paths | Consumer dependency map and bounded shared-source consolidation | Production coverage, per-sport cutover and legacy retirement remain separate verification work. |
| 5. Frontends | Workspace ownership map and bounded shared-contract consolidation | Preserve routing/authentication boundaries; workspace retirement requires actual usage and deployment evidence. |
| 6. Release readiness | Current evidence and actionable gate checklist | Owner targets, independent acceptance and production rollout cannot be inferred from local checks. |

## Implemented locally

- **Area 1:** simplified `docs/README.md`, preserved its complete previous body in
  [historical navigation](reference-index-history.md), and linked
  [current status](current-status.md) from the project README.
- **Area 2:** added a metadata-only [inventory tool](../scripts/artifact-inventory.py)
  and [retention guidance](operations/artifact-retention.md). The initial scan
  observed 36,076 files / 3,969,522,572 logical bytes with no read errors. No files
  were moved or deleted; per-artifact classification and verified archival remain.
- **Area 3:** extracted 17 focused scheduler registration/helper files, retaining
  explicit ordering. All 220 registered events matched before/after across five
  frozen dates. Scheduling tests passed 63 tests / 505 assertions. See the
  [scheduler reference](../SCHEDULER_REFERENCE.md#registration-ownership).
- **Area 4:** documented the [consumer and retirement matrix](architecture/prediction-consolidation.md)
  and made prediction heartbeat selection reuse the existing writer-retirement
  predicate. Full per-sport migration, production coverage verification and legacy
  writer retirement remain incomplete.
- **Area 5:** documented [frontend ownership](architecture/frontend-ownership.md)
  and moved standalone account-context loading onto the shared typed API client.
  No workspace or route was retired; actual hosting/usage and any further screen
  migrations remain to be verified.
- **Area 6:** reconciled stored checkpoint evidence into a seven-gate release
  register with proposed responsible roles, missing accountable people, acceptance
  evidence and next actions. Production acceptance, owner targets and independent
  signoff remain open; the register does not complete them.

## Verification

The scheduler comparison inspected ordered event properties, mutex names and
callback bodies at frozen January 15, March 1, July 1, October 20 and December 5,
2026 Central dates without executing events. Existing scheduling tests used an
explicit in-memory SQLite testing environment. PHP formatting passed for the
scheduler files. The readiness inventory ownership regression and existing
inventory tests passed three tests; extracted scheduler files remain assigned to
operations rather than frontend/API review. Local link checks found no missing
targets in the changed navigation, status, retention, engineering and scheduler
guides, and verified that the old documentation index was retained verbatim.

Prediction/frontend checks passed 15 PHP tests / 132 assertions and 13 frontend
tests, including account-context concurrency, permissions, unauthorized/access
failure and retry behavior. Both frontend builds, both type checks, targeted
JavaScript/TypeScript lint and PHP formatting passed. An independent focused
source review found no actionable regressions in scheduler extraction, heartbeat
selection, shared account-context transport or readiness ownership mapping.

The initial global quality run passed formatting but failed because ESLint
included two archived source checkouts under the Git-ignored disposable
`outputs/production-readiness/private-clean-source/` directory. ESLint now excludes
that directory specifically; other `outputs/` paths remain in their existing
scope. The global quality rerun passed: formatting, full ESLint and main TypeScript checks all completed successfully. No owned verification processes remain running.
These are local scoped checks, not a new whole-application or hosted acceptance.


## Follow-on classification and first-sport migration

The requested follow-on work adds full per-file artifact retention classification
and chooses WNBA for the first concrete consumer migration. The
[classification report](operations/artifact-classification.md) records hashes,
reference evidence, source-defined producers where known, unknown ownership and
specific disposition candidates. The integrated
summary (private historical evidence retained in the original checkout)
and manifest (private historical evidence retained in the original checkout)
are separate from the initial dated capture. No artifact has been removed,
relocated or declared disposable merely because it is old or untracked.

The [WNBA migration](operations/wnba-canonical-migration.md) implements:

- Source-selected calibration and spread reports, with explicit historical legacy
  mode and no canonical-to-legacy fallback.
- Native forecast/input lineage and current official evaluation admission,
  withholding stale grades while corrected results await evaluation.
- Frozen native quotes only for spread comparisons. Existing WNBA snapshots lack
  those quotes; that missing coverage remains unavailable instead of borrowing
  mutable game odds.
- Selected-source administrative counts/timestamps with explicit source metadata
  and separate empty/unavailable handling.
- Legacy daily AI refusal for canonical WNBA when shared reviews do not own it.
  Other requested sports continue, while the command exposes partial results as
  nonzero. Shared review activation and paid-provider controls remain unchanged.
- A WNBA-specific readiness check for current evaluations of selected final
  forecasts, retaining the existing season/effective-release cohort. Old-forecast,
  old-result, nonofficial and wrong-scoring receipts cannot close that gate.

The [cutover evidence register](operations/first-sport-cutover-evidence.md)
classifies retained legacy adapters, grading/corrections, historical generation,
imports and bet identities. They remain intentional compatibility paths.
Production coverage, deployed switches, queued old binaries, worker drain and
actual rollout acceptance still require current authorized observations. The
inspected locations did not supply an application bearer credential; no production
request or mutation was performed, and access absence was not treated as absent
data.

Follow-on integration verification passed **62 PHP tests / 515 assertions** in a
single combined run covering report selection, native lifecycle/readiness,
historical spread/grading behavior, administrative diagnostics and daily AI
dispatch. The additional classifier safety suite passed four tests; the three
existing readiness-inventory tests also passed. Formatting checks passed for all
changed PHP sources/tests, and local documentation targets and whitespace were
checked. This is scoped local verification; the full application suite, hosted
checks and production acceptance were not rerun or inferred.

## NBA migration and reversible artifact compaction

The next [NBA migration](operations/nba-canonical-migration.md) makes spread and
total backtests follow the selected forecast source, with explicit canonical or
legacy overrides. Native mode uses persisted outputs, current official evaluation
receipts and frozen quotes; it never invokes the legacy recalculation path or
borrows mutable market data. Explicit legacy stored/current-preview behavior is
retained. NBA and WNBA share canonical report and current-evaluation readiness
admission, preserving the WNBA wrapper contract.

NBA administrative diagnostics now expose the selected source and separate empty
from unavailable coverage. Canonical NBA and WNBA legacy daily AI work is refused
without enabling native paid reviews; unaffected sports continue with an explicit
nonzero partial status. The EPA blend experiment remains historical legacy
analysis with clear source labeling and unchanged filters/arithmetic. See the
[NBA source evidence](operations/next-sport-source-evidence.md) for retained
narrative, training, grading and identity adapters.

The [artifact disposition report](operations/artifact-disposition.md) records
reversible compaction of exactly two inactive generated checkout bodies: 15,462
files / 127,269,309 logical bytes into two archives totaling 77,359,959 bytes.
The 49,909,350-byte body-versus-archive reduction excludes small receipts and
sidecars. Original intent/control/terminal records remain at their paths; archive
sidecars provide restore mappings. Root independently verified every archived
file hash, path catalog, mode, whole-archive and inventory hash, plus all 97
preserved control-file hashes. The agent additionally restored exact contents,
modes and nanosecond mtimes before removal. Archives remain local and ignored by
Git; this does not establish offsite recovery. Finder metadata was held after an
open-file observation. Other retained readiness/model/recovery evidence remains.

The combined backend run passed **95 tests / 755 assertions**, including NBA and
WNBA reports/lifecycle/readiness, legacy spread/grading, AI dispatch, admin
inspector and historical EPA labeling. The classifier, compaction and readiness
inventory suites passed **11 Python tests**. Changed PHP formatting and whitespace
checks passed. Focused independent review found no actionable source regression.
These are local scoped checks; production deployment, feature activation,
scientific approval and live writer retirement remain unperformed.

The post-compaction classification summary (private historical evidence retained in the original checkout)
and manifest (private historical evidence retained in the original checkout)
retain their own file/source hashes. Earlier captures remain historical evidence
of the pre-compaction paths; restore the archived bodies before attempting to
reproduce those old filesystem snapshots.

## December 6: CBB migration and retained-object cleanup

The third [CBB migration](operations/cbb-canonical-migration.md) makes pregame
spread/total backtests select native or explicit legacy forecasts. Native reports
reuse verified frozen lineage, stored outputs and current official evaluations;
they never invoke legacy recalculation or borrow mutable market quotes. CBB's
readiness wrapper reuses the shared current-evaluation gate. Native snapshots
without frozen quotes retain unavailable comparison coverage.

Selected-source coverage now also drives CBB administrative diagnostics and the
input-audit presence check. An unavailable reader makes that audit incomplete;
it does not become a missing-forecast finding or trigger a legacy fallback. The
legacy AI safeguard includes CBB, preserving independent native review activation
and unaffected mixed-sport work. Historical live-field and play-replay reports
retain their original calculations with explicit legacy/counterfactual source
labels. Tournament, training, historical identity and grading products remain
separate; see the [source evidence](operations/third-sport-source-evidence.md).

The [artifact follow-on](operations/artifact-cleanup-2026-12-06.md) replaced 41
exact duplicate checkpoint objects covering 86,013,348 logical bytes with APFS
COW clones. Every original path and byte remains; target inodes are independent,
source inodes unchanged, and owner/group/mode/nanosecond mtime/xattrs/empty ACLs/
zero flags are preserved. Inode/change/birth times necessarily differ. Nine
candidates were held because their parent directories are read-only; those
protections were not changed. Physical storage/free-space savings are unmeasured.

The earlier Finder metadata hold was rechecked: the exact inactive 6,148-byte
file was removed after its local gzip recovery copy, checksum and inactivity were
verified. Earlier holds and manifests remain dated evidence. No checkpoint,
model, dataset, control, manifest or recovery archive was removed.

Root independently rehashed every applied source/target and checked all 41
post-operation metadata records, unchanged source inodes and nine held preimages.
The retained Finder recovery bytes and absence of the removed file also verified.
The final combined backend run passed **103 tests / 732 assertions**; four APFS
COW tests, four compaction tests, four classifier tests and three readiness-inventory
tests passed (**15 Python tests**). Changed PHP formatting and whitespace checks
passed. These remain scoped local checks without production activation, scientific
approval, provider refresh or active legacy-writer retirement.

The December 6 classification summary (private historical evidence retained in the original checkout)
and manifest (private historical evidence retained in the original checkout)
bind the final CBB source and post-cleanup artifacts separately from older captures.
Logical inventory bytes intentionally do not quantify APFS extent sharing.
