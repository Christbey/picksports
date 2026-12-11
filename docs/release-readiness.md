# Release readiness

## Current local NFL follow-up — December 11, 2026

The [local data-confidence candidate](operations/local-data-confidence-plan.md#combined-candidate-release-result--december-11) is reviewed locally on the last verified production base. It is separate from the older PR scope below. No migration, dependency, frontend, workflow or configuration file changed in this NFL stack. No push or deployment is authorized by this review.

- The scheduled PBP import's new QB-role step is preview-only. Explicit reviewed single-game application is the sole postgame role writer, preventing deployment from clearing labels before the eight assertions are supplied.
- Combined focused checks cover389distinct cases; the one missing-test-key setup failure passed on targeted rerun. Changed PHP formatting and generated OpenAPI comparison pass.
- All thirteen starter conclusions, eight unchanged source assertions and twelve command/service previews pass on the retained production field projection. Exact case/source/file hashes remain in the private dated evidence. Three finishing roles remain unknown; no personnel guess was added.
- Local review is complete; production data application and post-release verification remain pending. Before any future push, reconcile the then-current upstream/serving revision. After a separately directed release, verify serving code and ordinary feed/queue/API behavior. Only separately authorized single-game application may persist the prepared starter conclusions, revalidating native source hashes and excerpts.
- Research prompts/catalog changes are locally checked, but no new paid generation was run and old partial reports were not upgraded. Native concurrency and actual production/API/browser outcomes are not certified by these local checks.

## Earlier release reference

This page describes the reviewed release candidate in [PR 198](https://github.com/Christbey/picksports/pull/198). Use its [current checks](https://github.com/Christbey/picksports/pull/198/checks) for the actual tested revision and outcome. Source review and passing checks do not establish the current production deployment or waive the gates below.

## Concrete changes

- Forecast, snapshot, run and supporting evidence writers verify prepared row cohorts and transaction ownership through the final commit boundary. Changed PDOs, callback managers, earlier-row corruption and unresolved failed commits refuse publication; committed external effects and ambiguous network acknowledgments still require reconciliation.
- Initial legacy Elo writes fence participant Game and selected MLB starter sources before entity/history publication. Unrecorded predecessors and ambiguous same-day ordering refuse; genuinely earliest and established no-write paths remain supported. Existing unreceipted history still requires reviewed cutover. Managed WNBA retains its protocol and disabled-by-default gate; neither mutable ratings nor migrations invent historical authority. Scoped regressions pass; final native and whole-candidate checks remain required.
- CFB publication checks bounded source and retained-row cohorts, target-aware predecessors, candidate projection and source digests. Prospective UTC observation receipts bind their facts; retained rows receive null receipts, and older model provenance is not silently upgraded. New calculation versions remain drafts without scientific approval.
- Additive migrations introduce the disabled WNBA gate and nullable CFB receipt fields. The final populated synthetic upgrade and native concurrency profiles must pass on the actual candidate; no production schema change is claimed.
- Matchup headers, labels and filters wrap under enlarged text. Fresh built-browser acceptance, exact date-control measurement and formatting checks remain required on the final source.
- Training attempt/cycle transitions require checked acknowledgments and bounded stored postconditions so observer vetoes or callback corruption cannot silently split the pair.
- NFL local/remote training completion and generic uploads prepare bounded storage work outside SQL, then recheck current attempt/cycle/credential/pointer ownership for the SQL commit. Per-preparation namespaces protect independent prepared NFL calls; object storage and SQL are not one atomic system, and objects are not globally immutable.
- Durable billing freezes intended User, subscription/item and role/provenance cohorts, then verifies them on the captured write PDO after synchronous writer callbacks. A mismatch rolls back business rows; legitimate retry bookkeeping remains separate. This checkpoint precedes coordinator success handling and does not intercept arbitrary later commit hooks. Signed legacy terminal protections and the documented refusal of unsafe mutable events remain in force; durable fleet cutover and historical provenance still require qualification.

See [legacy Elo operations](operations/legacy-elo-persistence.md), [CFB Elo](cfb-elo.md), [NFL training completion](operations/nfl-training-completion.md), [billing recovery](billing-durable-recovery.md), and [model lifecycle](model-lifecycle.md). The legacy Elo guide explicitly retains enabled same-day/unknown-clock and historical-correction limits. Exact model formulas and tuning defaults are not being approved or calibrated by these persistence fixes.

## Remaining operational gates — OPEN / NOT ACCEPTED

Use the [release and recovery procedure](operations/production-release-procedure.md) to assemble the source-bound execution decision. It is preparation, not deployment authorization.

| Gate | Owner | Closure required |
| --- | --- | --- |
| Qualification environment | Engineering/release reviewer | Staging creation is excluded by the user. Use existing hosted isolated services and authorized read-only production observations; close the actual rollout, capacity and recovery gates below through concrete approved procedures. No staging deployment is claimed. |
| Manual accessibility | Accessibility/release reviewer | Complete supported assistive-technology and native keyboard checks; [automated fixture scope](operations/accessibility-fixtures.md) is narrower. |
| Capacity/SLO/headroom | PickSports operator | Verify current-target workload, latency, resource and storage headroom. Code quotas or a provider storage alert are not benchmarks. |
| Populated upgrade and writer drain | Database/release reviewer | Qualify the final migration set against the actual populated baseline and coordinate old writers; earlier isolated schema results are dated evidence. |
| Complete recovery | Database/storage operator | Prove current full PITR, objects/keys and RPO/RTO. Earlier partial restore evidence does not close this gate. |
| Enabled runtime and delivery | Application/operator owner | Verify the actual deploy recipe and enabled workers, mail/push, billing/provider and model-process configuration. Do not enable new unqualified processes/features or change the current recipe on the strength of CI alone. |
| Controlled release | Release reviewer | Review the exact candidate, authorize rollout/rollback and perform post-rollout checks. No deployment is authorized by this document. |

## Feature and compatibility obligations

Sensitive account and billing HTML now uses request-bound enforced CSP; public pages retain report-only policy. Fresh built-browser verification remains required; see [browser security policy](operations/browser-security-policy.md). Long push endpoints remain bounded/unsupported where documented. [Token policy](operations/api-token-policy.md), [native session epochs](operations/native-device-sessions.md), [billing entitlement provenance](operations/billing-entitlements.md), and durable billing need compatible fleet, policy and historical-origin decisions; source defaults do not prove effective production flags. Representative non-basketball provider layouts/history and enabled legacy Elo chronology/correction limits also remain explicit obligations. They are not implicitly accepted deviations or silently closed by a green build.

The full dated audit history is retained separately; it is not required to navigate this tracked release source.
