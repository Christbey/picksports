# Limited NBA production canary — November 21, 2026

**Production canary passed and remains admitted only for BOS and SAC until November 21 at 7:55:04 p.m. Central** (`2026-11-22T01:55:04+00:00`). New research/review automation remains off; existing provider ingestion schedules and NFL operation are unchanged. The expiry denies subsequent capture/research admission without a scheduled task or another deployment. Global feature flags remain configured true, but cannot admit any team after expiry.

## Subsequent expanded research

The [expanded canary rerun](nba-expanded-context-canary-2026-11-21.md) adds grounded lineup projections, raw historical rotation and rest/travel while preserving this exact team scope and expiry. The original availability-only results below remain historical.

## Exact scope and release

- Production commit: `41d2ab41faff6ae7692ebbe9bb07a2a6235d4a4b`; active deployment `depl-a348358c-d81e-4138-9113-f8d2ef1a1f0a`.
- Internal NBA team IDs **2 (BOS)** and **26 (SAC)**; ESPN IDs **2** and **23** respectively.
- Game **1710**, canonical event **13368**, ESPN event **401910028**; stored kickoff November 21 at **9:00 p.m. Central**.
- Four authorized Cloud additions: `NBA_INJURY_CANARY_TEAM_IDS=2,26`, `NBA_INJURY_CANARY_EXPIRES_AT=2026-11-22T01:55:04+00:00`, `NBA_INJURY_OBSERVATIONS_ENABLED=true`, `NBA_RESEARCH_SOURCE_REFRESH_ENABLED=true`.
- All **141 pre-existing settings** matched before/after using private keyed comparisons, including NFL configuration and both false analysis scheduler/publisher flags. Total configured variables are now 145.

The tested scope code was first deployed with both feature flags off and the empty policy verified to admit no teams. Only then were the four canary settings staged and the same code redeployed. No migrations were added; the ledger remains at 354. The isolated gate release passed **117 tests / 587 assertions**, scoped Pint and the production asset build.

The [scope contract](nba-team-canary-scope.md) admits at most two positive internal team IDs and requires an explicit future expiry with timezone. Unselected teams and expired policies use the prior NBA injury path without creating observations or reserving sequences. A structured research game requires both teams admitted; other games retain their manual-document research behavior. The source-only command rejects games outside scope.

## Production canary result

Two explicit `structured_espn` source registrations were created: source **3** (`espn-nba-injuries:2`) and source **4** (`espn-nba-injuries:23`). No PDF acquisition/extraction or official-source relabeling was involved.

| Team | First receipt / snapshot | Outcome | Entries | Original observation (Central) |
| --- | --- | --- | --- | --- |
| BOS | 1 / 1 | complete | 3 | November 21, 5:57:14 p.m. |
| SAC | 2 / 2 | complete | 3 | November 21, 5:57:14 p.m. |

The bounded run made **8 ESPN NBA GET requests**. Cached repeats appended receipts, reused the original snapshots and observation times, and made no further requests. Source-only assessment was run explicitly after capture and replay; the latest report is **2605**.

Stored research is **current / partial**, with **six descriptive availability findings** and both teams covered for availability. Lineup, rotation and rest/travel remain unavailable; two-sided research evidence is incomplete. No betting approval or numerical forecast adjustment was inferred from the injury evidence.

## Preservation and negative checks

- Unselected game **1707** was refused by the source-only command. No observation/state rows or structured source registrations belong to teams outside IDs 2 and 26.
- Canonical forecasts, market projections, legacy forecasts and approvals for the selected matchup were unchanged across the canary. Query logging confirmed no protected forecast/approval/NFL write was attempted.
- No new NBA AI work or queued dispatch occurred. The canary HTTP guard allowed only ESPN NBA hosts/paths, bounded requests and prohibited an OpenAI call. No paid review was run.
- Sampled NFL production reads for games **1867 and 1857** match their fresh pre-canary canonical prediction IDs, research revisions, compatibility policy and active injury counts exactly. The NFL verification used read-only transactions and made zero writes, provider calls or queued dispatches. Existing outdated NFL research statuses were preserved, not refreshed or changed to appear ready.
- Effective production capture/research admission includes only the selected two teams, while analysis scheduler and publisher are false. Public health returns HTTP 200.

Evidence, original timestamps, source URLs, receipts, command IDs and setting comparisons are retained in the [redacted verification artifact](nba-limited-production-canary-2026-11-21.json). The canary source material is dated evidence and must not be treated as permanently fresh.

## Review, expiry and rollback

Leave the two-team scope in place pending review; do not widen it or enable analysis automation. Existing NBA provider jobs may continue recording these two teams through the unchanged acquisition schedule while the window is valid. There is no new scheduled assessment, review, publisher or PDF worker.

At **7:55:04 p.m. Central**, the time predicate automatically denies subsequent new capture and structured research admission. Existing in-flight acquisition evidence can finish, but expired scope is not research-admissible. Snapshots, receipts, sources, assessments and corrected current rows remain retained. The configured true feature flags alone do not override the expired scope.

For an immediate operator rollback before expiry, set `NBA_RESEARCH_SOURCE_REFRESH_ENABLED=false` and `NBA_INJURY_OBSERVATIONS_ENABLED=false`, then apply configuration through a normal Cloud deployment/restart. Leave all other settings, selected IDs and evidence untouched. Do not delete sources/receipts, reset sequence heads, drop tables, purge queues/budgets or change NFL settings. No rollback was needed for this successful run.

Before extending or automating this pilot, review the incomplete research topics, material review deduplication/original paid validity, retention/storage and overnight freshness/capacity. No such automation change is authorized by this canary.
