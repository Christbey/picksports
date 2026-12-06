# Production reconciliation — December 6, 2026

## Candidate and scope

Branch: `codex/reconcile-production-20261206`, in the isolated worktree
`/private/tmp/picksports-reconcile-20261206`, based on freshly fetched main
`589ec06a4dea816f8e5dee28b1a7a785d5f15c11`.

The user selected **recent cleanup only**. The original branch
`codex/cfb-health-freshness`, HEAD `eda7139624bb31c56c10d744fb4c2e3bb6b5797d`, and its
uncommitted work remain untouched. All 82 captured pending source-file hashes still
match. Of the branch's 31 commits beyond the merge base, 17 have exact patch
equivalents upstream; the remaining 14 are preserved for a separate reconciliation.
A missing exact patch equivalent is not proof that every behavior is undeployed.

No production deployment, settings change, provider refresh, database cleanup,
DDL, or data mutation was performed. The separate database audit and its evidence
remain in the original checkout and are excluded from this deployment candidate.

## Verified production baseline

Laravel Cloud environment `env-a27d3483-e0d2-445f-9993-e61fffd04683`, domain
`picksports.app`, current successful deployment
`depl-a362a4a8-8408-4f7a-8dee-0e56bcf90a42`.

The host did not expose an application commit identifier through cached config or
`.git`, and CLI deployment details omitted commit fields. Instead, read-only source
hashes were compared with freshly fetched main: **3,595 captured tracked source
files match byte for byte, with zero differences**. The other 132 captured files
are generated route helpers. This is source-content verification within the
captured PHP/Python/JS/TS/Vue/CSS/JSON/shell source scope, not an attestation of
compiled assets, dependency installations, effective configuration, or every
running worker process.

The complete production migration ledger contains **393 applied migrations**,
matching all 393 candidate migration filenames. There are no pending migrations,
no missing applied files, and no candidate migration or dependency-lock changes.
The 13 newer migration files absent from the older branch are retained from main.
Deployment still needs a fresh ledger/baseline check if production changes later.

Read-only command receipts:

- Deployed source hashes: `comm-a365f877-fb52-4b16-8816-d5eb4977ab99`.
- Complete migration ledger: `comm-a365fcc0-731d-4a67-9fb7-a2467b201066`.
- Application code-version observation: `comm-a365f7d9-9358-44fc-9ed9-0aa7b0cc8ef3`.

## Conflict decisions and fixes

A full old-branch merge produced hundreds of conflicts and would bring unrelated
older work and private evidence into the candidate. Even the recent cleanup had
19 conflicted paths. They were reconciled by preserving newer deployed contracts:

| Area | Reconciled behavior |
| --- | --- |
| Scheduler extraction | Extract current main's registrations, not the older helper bodies. Retain queued worker dispatch, command wrapping, callbacks, names/mutexes, seasonal MLB activity, NFL monitoring and canonical pipeline registrations. |
| NBA historical totals | Retain frozen pregame snapshots, source-availability checks, canonical tipoff, season-type filters, exclusions, pass/push rules and limit-after-admission. Never replace them with current-model reconstruction. |
| CBB historical reports | Retain cohort selection and explicit retrospective `--recompute` controls. Retain canonical/live snapshots, archived-play replay and frozen participant identity. |
| WNBA reports | Retain nullable confidence, threshold/gate diagnostics, source lineage, existing JSON fields and historical report behavior. Remove the unused proposed thin report-source wrapper. |
| New report features | Layer `--source=selected|legacy|canonical` and JSON output over existing commands. Preserve `--forecast-source`; conflicting aliases fail before forecast reads. CLI selected mode retains main's pipeline-or-read-switch semantics. |
| Current-grade admission | Add current official result/score/scoring-version checks after deployed native frozen-input admission. Use `canonical-cbb-market-v2` for CBB and `canonical-v1` for NBA/WNBA. Corrections hold stale grades without changing history. |
| Readiness | Add current-evaluation counts/blocker to established-model readiness. Never replace or clear existing release, full-model, upcoming-slate, identity, history, or pipeline holds. |
| Admin/input diagnostics | Retain all-sport canonical diagnostics and batched CBB coverage/metrics. Add the requested source metadata alias and fail an incomplete input audit when coverage cannot be read. |
| AI/EPA/live analysis | Preserve newer main's source-aware AI, shared review ownership, persistence verification, EPA reports and native live/replay support. Do not reintroduce obsolete legacy-only refusal or labels. |
| Frontend | Share typed account-context loading through the existing API client while retaining concurrency, permissions, authentication and retry behavior. |
| Documentation/artifacts | Preserve current main's operating guidance. Mark old local checkpoints as historical, update report guidance, and keep private evidence references out of deployable history. Artifact utilities do not execute cleanup in this task. |

New producer tests use the existing standalone database test case, respecting the
real capture-before-transaction boundary. Synthetic reader fixtures append matching
result/evaluation receipts, including for corrections; they do not relax production
capture, immutability, or grading guards. Real generation/correction tests separately
exercise the evaluator path.

## Candidate verification

| Check | Result |
| --- | --- |
| Reports, source options, existing backtest/calibration safeguards, readiness and diagnostics | 207 PHP tests passed / 1,414 assertions |
| Architecture, scheduler, operations, heartbeat, AI ownership and EPA | 240 PHP tests passed / 1,813 assertions |
| Frontend regression suite | 740 tests passed |
| Global frontend quality | Prettier, ESLint and main TypeScript checks passed |
| Main and standalone frontend builds | Both passed; standalone TypeScript check also passed |
| Artifact/classification, inventory, compaction and deduplication unit tests | 15 tests passed |
| Required PHP formatting | Whole-repository `composer run test:lint` passed |
| Scheduler baseline parity | 218 ordered events match at each of five frozen dates; commands, timing, mutexes and callback definitions/captures match; events were not executed |
| Original workspace preservation | All 82 recorded pending source hashes unchanged |
| Migration/dependency scope | No migration, config, Composer lock, npm lock or package-manifest delta |

PHP tests ran on PHP 8.5 with isolated SQLite memory databases. Locked PHP
dependencies were installed in the isolated worktree with application/ML scripts
disabled. Local Node was 22.21.1; CI and production target Node 24. Native MySQL,
full hosted CI, live browser acceptance, worker fleet acceptance and an actual
rollout were not performed. Earlier cleanup test counts and historical readiness
packets do not certify this candidate.

[Evidence and source-hash manifest](../../outputs/cleanup/production-reconciliation-2026-12-06/manifest.json)
contains compact terminal summaries, scheduler parity, production migration names,
source comparisons and preserved original hashes. No credentials, customer rows,
job payloads or exception bodies are included.

## Deployment boundary

This is a reconciled code candidate, not a production deployment or model approval.
Before release, review the exact commit, complete the repository's hosted checks
on Node 24/native lanes, recheck the current production source and migration ledger,
and use the existing controlled Cloud release procedure. Monitor source bindings,
web/worker health and forecast/review diagnostics after rollout. The previous main
source is the binary recovery baseline; this candidate introduces no schema change.
Database retirement remains a separate reviewed operation after deployment is
verified. Do not deploy the preserved older branch or include its unrelated commits.
