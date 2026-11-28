# Release readiness

This page describes the reviewed release candidate in [PR 198](https://github.com/Christbey/picksports/pull/198). Use its [current checks](https://github.com/Christbey/picksports/pull/198/checks) for the actual tested revision and outcome. Source review and passing checks do not establish the current production deployment or waive the gates below.

## Concrete changes

- Legacy Elo writers check current game/target identity, failed saves and stored receipts so partial rating/history publication is refused. CFB also checks its latest predecessor fingerprint. A new additive legacy rollover ledger prevents repeating the same recorded operation; it does not create managed or historical authority.
- NFL local/remote training completion and generic uploads prepare bounded storage work outside SQL, then recheck current attempt/cycle/credential/pointer ownership for the SQL commit. Per-preparation namespaces protect independent prepared NFL calls; object storage and SQL are not one atomic system, and objects are not globally immutable.
- Signed legacy subscription events cannot reopen the same locally canceled subscription or complete a stale acknowledged checkout from that terminal ID. Ordinary scheduled resumption and a different subscription ID remain supported. Broader legacy ordering and historical repair are separate obligations.

See [legacy Elo operations](operations/legacy-elo-persistence.md), [CFB Elo](cfb-elo.md), [NFL training completion](operations/nfl-training-completion.md), [billing recovery](billing-durable-recovery.md), and [model lifecycle](model-lifecycle.md). The legacy Elo guide explicitly retains enabled same-day/unknown-clock and historical-correction limits. Exact model formulas and tuning defaults are not being approved or calibrated by these persistence fixes.

## Remaining operational gates — OPEN / NOT ACCEPTED

| Gate | Owner | Closure required |
| --- | --- | --- |
| Staging | PickSports operator | Staging creation was explicitly declined; no staging deployment or runtime acceptance is claimed. Revisit only if the user changes that decision. |
| Manual accessibility | Accessibility/release reviewer | Complete supported assistive-technology and native keyboard checks; [automated fixture scope](operations/accessibility-fixtures.md) is narrower. |
| Capacity/SLO/headroom | PickSports operator | Verify current-target workload, latency, resource and storage headroom. Code quotas or a provider storage alert are not benchmarks. |
| Populated upgrade and writer drain | Database/release reviewer | Qualify the final migration set against the actual populated baseline and coordinate old writers; earlier isolated schema results are dated evidence. |
| Complete recovery | Database/storage operator | Prove current full PITR, objects/keys and RPO/RTO. Earlier partial restore evidence does not close this gate. |
| Enabled runtime and delivery | Application/operator owner | Verify the actual deploy recipe and enabled workers, mail/push, billing/provider and model-process configuration. Do not enable new unqualified processes/features or change the current recipe on the strength of CI alone. |
| Controlled release | Release reviewer | Review the exact candidate, authorize rollout/rollback and perform post-rollout checks. No deployment is authorized by this document. |

## Feature and compatibility obligations

Report-only CSP is not enforced CSP. Long push endpoints remain bounded/unsupported where documented. [Token policy](operations/api-token-policy.md), [native session epochs](operations/native-device-sessions.md), [billing entitlement provenance](operations/billing-entitlements.md), and durable billing need compatible fleet, policy and historical-origin decisions; source defaults do not prove effective production flags. Representative non-basketball provider layouts/history and enabled legacy Elo chronology/correction limits also remain explicit obligations. They are not implicitly accepted deviations or silently closed by a green build.

The full dated audit history is retained separately; it is not required to navigate this tracked release source.
