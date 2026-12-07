# Dashboard health observation status

The November28 private candidate reads healthcheck status observations in the inclusive interval from one hour ago through the current captured query instant. Future-only, stale-only, absent or unrecognized evidence does not imply passing. Any fresh failing result remains dominant for the whole interval, even after a newer passing result. Otherwise any unrecognized status makes the summary unknown; recognized warning takes precedence over passing.

The query projects only scalar SQL aggregates, not healthcheck messages or metadata. This bounds its PHP result shape, not database rows scanned, storage or execution capacity. Dashboard cache TTL, date selection, permissions, sports and prediction payloads retain their existing behavior. The existing component displays the raw status and reserves passing styling for passing; no JavaScript change was required.

Actual authenticated synthetic SQLite HTTP controls demonstrated seven misclassifications with four positives. Future failing previously appeared failing, while the other six misclassified cases appeared passing. The final thirteen boundary cases plus existing dashboard contracts passed74 tests/1534 assertions at256MiB; exact two-file Pint passed. SSR is disabled only in these synthetic HTTP fixtures, with stray provider requests prevented. An earlier blocked local SSR render setup failure is preserved separately.

See the private adoption (private verification record retained separately), independent Root peer (private verification record retained separately), and source/evidence report (private verification record retained separately). No healthcheck command, provider, job, deployment or native database test was executed for this repair. It does not certify all healthcheck scopes, source completeness, live scheduler liveness, an SLO, every driver, or production. The successful frozen Full9 result remains bound to its older source; this later change does not inherit its full-suite pass.

## Pipeline heartbeat assessment

`HeartbeatHealthService` assesses execution evidence separately from the dashboard's one-hour observation aggregation. A failure newer than the corresponding successful execution remains failing until a later successful recovery. A recent metric calculation does not certify an independently missing or failed Elo stage.

In-season model checks require each scheduled model dependency. NBA uses the complete hourly `sports:ensure-basketball-predictions nba --refresh-existing` receipt, with a 75-minute bound, and retains later Elo or metric failures. Its receipt is written only after Elo, both season-type metric rebuilds, and eligible forecast refresh complete. CFB canonical mode checks the completed worker pipeline (`source=worker`, `metadata.state=complete`) rather than the retired standalone model command; dispatch alone does not qualify.

When the same season guard disables a scheduled pipeline, its check reports that work is not required with `applicable=false` and `data_freshness_assessed=false`. This does not certify retained offseason data as current. Active-season jobs retain their existing freshness bounds, and required-data holds remain separate from execution health. No failed-job history is deleted or threshold raised to claim recovery.
