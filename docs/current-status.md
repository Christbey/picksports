# Historical local checkpoint and release requirements

**Scope:** historical cleanup-branch evidence. Current deployment reconciliation is documented separately; this file does not describe the current production revision.

Reconciled from stored repository records on December 5, 2026. This is a navigation and decision summary, not a new CI run, production inspection, review signoff, or release approval.

## Engineering checkpoint

The [continuing remediation report](production-readiness/continuing-remediation-2026-11-29.md) records the December 1 hosted core run `46594748868` for candidate `91ed115bb2eec8426edfbf028f3088620c24d6e0`, tree `d093863404a5f8a1db935bd63eacdc196ae2fa8b`: all 32 jobs succeeded, with 11,207 portable tests / 76,257 assertions and 2,413 native tests / 15,800 assertions, and no unsuccessful or unexecuted identities. SDK, quality, and supplemental checks retain their separate recorded scopes. These results apply to that candidate, not automatically to later cleanup changes.

**Production acceptance remains on hold.** The release decision packet (private historical evidence retained in the original checkout) retains seven gates and all 25 work packages. Its requirement audit records one package satisfied for current-candidate test execution and 24 incomplete or unproven whole packages. Passing engineering checks does not close operational or scientific approval requirements.

The report's introductory statement that the 126-path independent review is unassigned is superseded on assignment only by the independent review packet (private historical evidence retained in the original checkout), which records assigned/in-progress review. No completed independent signoff is inferred. Earlier failed epochs and their evidence remain retained. See the [historical reference index](reference-index-history.md) for earlier checkpoints.

## Release gate register

All seven gates block release until their remaining requirements are met. Role ownership below is proposed coordination responsibility, not evidence that a named operator accepted it. Accountable people must be assigned in the next release decision record.

| Gate | Recorded state | Proposed responsible role / accountable person | Evidence needed to close | Next action |
| --- | --- | --- | --- | --- |
| Exact-source engineering | Hosted execution passed; independent review open | Integration + independent reviewer / person unconfirmed | Completed review of the exact 126-path delta and final tree; findings resolved with candidate-bound checks | Obtain review verdict and reconcile any successor changes |
| Database upgrade | Selected synthetic schema rehearsal passed; actual populated compatibility open | Backend/database + release operator / unassigned | Fresh authorized read-only migration/metadata comparison; populated-data rehearsal; writer-drain and partial-forward-repair procedure | Reconcile current production ledger and pending migrations before any upgrade |
| Runtime, connections, workers, delivery | Dated narrow observations; fleet acceptance open | Operations + delivery owners / unassigned | Running web/worker source and interpreter binding; every queue mapped to worker/lease/timeout; storage permissions and controlled delivery acknowledgements | Inventory actual fleet and prepare bounded verification procedures |
| Capacity, service targets, alarms | Open | Operations + product owner / unassigned | Owner-approved latency, error, freshness, queue-age, grading-lag and spend targets; measured representative load; assigned alarms | Set targets and alarm ownership before workload acceptance |
| Recovery | Scoped prior restore drill; full recovery open | Operations + product owner / unassigned | Approved RPO/RTO; measured DB/PITR, objects, application secret/key recovery and application attachability | Set recovery targets and prepare an isolated full-application drill |
| Manual accessibility | Automated fixture scopes passed; manual acceptance open | Frontend + accessibility reviewer / unassigned | Supported browser/OS keyboard, native date-control and assistive-technology walkthrough, defects and acceptance | Assign reviewer and record a supported-flow walkthrough |
| Rollout and binary recovery | Hold | Release operator + release approver / unassigned | Candidate/schema/backup binding, drain order, stop criteria, monitoring, forward recovery and binary compatibility; explicit deployment decision | Assemble concrete rollout record after mandatory gates close |

The release packet contains exact gate IDs, evidence references, scope limits, and all 25 package acceptance conditions. Do not replace those obligations with this shorter register. Some evidence references point to temporary execution paths; durable evidence must be retrievable before relying on or pruning those paths.

## Required release decision record

Record candidate commit/tree and any working-tree changes; exact CI and review evidence; observed migration state; backup/restore evidence; named operator and approver; approved service and recovery targets; ordered migration, worker drain/recycle and application rollout steps; stop conditions; binary-compatible rollback or forward-repair procedure; and post-release source, queue, freshness, delivery and grading observations. Record timestamps and environment for each observation.

Production mutation, deployment, paid-provider refresh, scientific promotion, managed-writer activation, and staging creation are separate decisions. This cleanup does not authorize or perform them. Historical forecasts, immutable observations, evaluation revisions and approval states must remain intact.

## Cleanup tracking

Track delivered changes and remaining work in [cleanup progress](cleanup-progress.md). Documentation navigation and artifact inventory are structural improvements. Use the [retention policy](operations/artifact-retention.md) before moving or removing evidence. Scheduler extraction, prediction consumer migration and frontend consolidation need their own behavior-specific verification; they do not inherit the December 1 candidate's passing status.

The follow-on [artifact classification](operations/artifact-classification.md)
accounts for observed files with conservative retention decisions and explicit
unknown ownership; it authorizes no removals. The first sport's
[WNBA consumer migration](operations/wnba-canonical-migration.md) follows selected
native forecasts in reports and administrative diagnostics and prevents legacy
daily AI analysis after canonical reader cutover. These are local source changes;
the [cutover evidence register](operations/first-sport-cutover-evidence.md) retains
the missing production observations and legacy retirement requirements.

The next [NBA consumer migration](operations/nba-canonical-migration.md) extends
selected-source backtests, administrative diagnostics, legacy AI safeguards and
current-evaluation readiness. NBA and WNBA share the canonical report admission
implementation. These local changes preserve scientific status, historical
identities and production switches; their scoped checks do not close the release
gates above.

The separate [artifact disposition](operations/artifact-disposition.md) compacted
two inactive generated checkout bodies into content-addressed local archives,
preserving their control records and verifying restoration before removal. Other
readiness, model and recovery evidence retains its existing holds. These local
archives remain necessary for restoring the historical source checkouts; they
are not an offsite backup.

The third [CBB consumer migration](operations/cbb-canonical-migration.md) adds
selected-source pregame backtests, input-audit coverage, administrative diagnostics
and legacy AI safeguards. Its readiness wrapper uses current official evaluations
through the shared reporting boundary. Historical live replays and tournament
products remain explicitly separate. This is local source work with its own
scoped verification, not deployed source selection or production acceptance.

The [December 6 artifact cleanup](operations/artifact-cleanup-2026-12-06.md)
consolidates 41 exact duplicate objects using independent-inode APFS COW clones,
preserving their paths, bytes and supported metadata. Nine read-only-directory
candidates remain held. The previously held Finder metadata was removed after
new inactivity and recovery checks. Physical disk savings were not measured;
retained evidence and local recovery obligations remain in force.
