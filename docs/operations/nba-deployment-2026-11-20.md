# NBA foundation deployment — November 20, 2026

**Deployment succeeded at 10:40:58 p.m. Central.** Laravel Cloud production now runs reviewed candidate `75946b9a8630eb0e229637a215bae65877b94bdc`, deployment `depl-a346984c-bcec-478a-9555-edd99b075827`, at `https://picksports.app`. The prior release was `b176298f6e39b20f0f64dc5cd236af3f0331da69`.

The authorized action was a fast-forward push of the exact clean candidate to `main`. Existing push-to-deploy and `php artisan migrate --force` performed the build and additive schema deployment. No environment variables, worker definitions, source records, review ownership or activation settings were changed. The original dirty workspace/index was preserved.

## Verified after deployment

| Check | Result |
| --- | --- |
| Candidate provenance | All 104 reviewed source hashes match production |
| Migration ledger | Both reviewed migrations applied; no pending migrations |
| Shared schema | Five tables, all nine FKs and five required unique-key contracts verified |
| Disabled state | All new research, review, schedule and publisher flags false; all five new tables empty |
| Application smoke | Read-only research result is `research_disabled`; reconcile/review dry runs dispatch nothing; coverage report succeeds |
| HTTP and assets | Homepage and `/up` return 200; six referenced JS/CSS assets return 200; protected NFL/NBA APIs return expected unauthenticated 401 |
| Authorization | Registered admin middleware retained; anonymous access service check returns 403; no credentials minted or user impersonation |
| NFL ownership | Existing research, AI daily review and canonical reader/writer settings preserved; NFL-specific candidate code/config unchanged |
| NFL runtime | Post-release scoreboard sync succeeded at 10:43:04 p.m.; prop-shadow snapshot succeeded at 10:45:08 p.m. Central |
| Queue/failed jobs | Default queue had no pending/reserved jobs at the post-release observation; no new failed-job records after release |
| Existing NFL readiness | Exactly matches pre-release warnings: all 11 partial, one stale/unlinked and one held; no near-kickoff blocking or stale markets |

The production schema check ran in a read-only transaction. Application smoke commands used read-only transactions and dry runs; they did not admit source documents, create review work or call providers. Existing scheduled NFL/background operations retained their original ownership.

## Recovery point

Fresh scheduled snapshot `db-snapshot-a34696f4-669c-486d-9f7a-48903f962e57`, created at 10:35:56 p.m. Central, was confirmed **available before the push**. Cloud retains scheduled snapshots for seven days. The attempted named manual snapshot was not created: installed CLI lacked its noninteractive name input, and a direct API request returned 403; the fresh scheduled snapshot supplied the recovery point. No snapshot was restored, and no PITR/restore drill was performed.

Feature rollback retains the additive tables and all evidence. Follow the [rollout procedure](nba-research-rollout.md); never run migration downs as feature rollback or purge shared queues/circuits.

## Bounded log observations

There were no application exception records or new-feature error matches in the reviewed post-release Cloud log window. One system message, `error waiting on adopted process`, appeared ten seconds after deployment completion. Subsequent checks showed no new failed jobs and successful original NFL scheduler work. Three access warnings were the deliberate unauthenticated API smoke requests; one slow-request warning accompanied the initial smoke window. These are bounded observations, not a guarantee of future health.

Authenticated browser/admin HTTP was not tested because no approved application token/session was available. Instead, production checks verified protected HTTP boundaries and deployed read-only services/routes; local candidate authorization/API tests had already passed. No authentication was bypassed.

## Activation remains separate

NBA research, shared AI review, automatic reconciliation and publisher hooks remain disabled. No NBA source packet was ingested in production and no new paid review call was made. The reviewed MIL–PHI packet expires at **11:45 p.m. Central on November 20**; revalidate its game identity and freshness or acquire a newer report before research-only activation. Paid review ownership and automation retain their separate rollout gates.

[Detailed redacted execution evidence](nba-deployment-2026-11-20.json) includes Cloud command IDs, schema metadata, source hashes, runtime observations, smoke results and existing NFL readiness. This report was written locally after deployment; it was not pushed as a second deployment.
