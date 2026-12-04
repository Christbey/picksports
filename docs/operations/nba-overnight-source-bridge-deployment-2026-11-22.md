# NBA overnight source bridge deployment — November 22, 2026

**Deployed `611581146f240c5e038d47a8faa76bd08b0c0c22` with the overnight bridge disabled.** Laravel Cloud deployment **`depl-a34a202a-1759-4702-909e-da7fa99ef9cd`** completed successfully at **4:48:21 p.m. Central**. The clean candidate included both the NBA context identity fix (`94d787a4`) and the disabled source acquisition/assessment bridge. The unrelated shared-workspace edits were not deployed.

No production settings were changed. All **146 staged and running environment values** matched the private keyed pre-deployment baseline. The new flag is effectively **`NBA_OVERNIGHT_SOURCE_BRIDGE_ENABLED=false`** through its deployed default; no additional key was needed. `GAME_ANALYSIS_SCHEDULE_ENABLED` and `GAME_ANALYSIS_PUBLISHER_ENABLED` remain **false**. Existing NFL, NBA capture/adapter and manual review/reuse settings were preserved. No worker was provisioned, source window renewed, source acquired or AI review run.

## Verified after promotion

At **4:49:57 p.m. Central**, authorized Laravel Cloud read-only verification confirmed:

- **Migration ledger remains 356**, with no candidate migrations pending. This release adds no schema migration.
- **All 37 NFL schemas** match the baseline. Protected NFL ingest/research/config files are unchanged; the shared console schedule matches the reviewed candidate with only the new gated NBA job added.
- NFL game samples **1867** and **1857** retain canonical prediction IDs **77510** and **76862**, research revision IDs **18804** and **18777**, canonical read source, schema, compatibility policy, game status and active-injury counts. The existing outdated/archived research states remain visible. The read-only smoke made zero writes, provider calls or queue dispatches; it did not refresh NFL evidence or freeze its normal pipeline.
- The deployed context producer is **`nba-context-v2`**. New source bridge, strict NBA capture mode, source-specific bounded client, command, worker and schedule files match the tested candidate byte-for-byte.
- Running `nba:refresh-overnight-sources` inside a read-only transaction returned **`disabled`**, exit 0. Invoking the queued job's disabled entry point also returned without execution. Verification detected **zero provider/AI calls, writes, job dispatches or new bridge health records**. HTTP and dispatch were blocked during the smoke.
- The new schedule exists at **:12/:42**, America/Chicago, and its filters reject execution. The job targets Redis **`nba-sources`**, timeout **600 seconds**, one attempt, uniqueness lease **720 seconds**. Its deployed configuration was inspected; no worker was started. Actual Redis redelivery is **2100 seconds**, longer than the job timeout. Dedicated worker capacity still requires a separate reviewed setup.
- Source admission still lists internal teams **2 and 26** with the original **November 21, 7:55:04 p.m. Central expiry**. That window is expired and effective admission is empty. Deployment did not extend it or select new teams.
- Public **`/up`**, **`/api/v2/sports`** and **`/nfl`** each returned **HTTP 200**.

Pre-release verification passed **320 tests / 2,097 assertions on both SQLite and disposable MySQL 8.4.6**, including full-context reuse, changed-content invalidation, strict admission, acquisition races, overnight/DST behavior and NFL compatibility. Scoped Pint and whitespace checks passed. Production verification exercised disabled behavior only; it is not evidence of a live overnight acquisition cycle.

## Review before activation

Keep the bridge and both analysis automation flags off until these results are reviewed. The [release candidate contract and rollout steps](nba-overnight-source-bridge-rc-2026-11-21.md) describe the required dedicated worker, explicitly approved future team/event scope and expiry, source approvals, dry-run, and genuine evening-to-morning source-only trial. No real overnight coverage is certified yet, and the old window cannot authorize one. Paid review/analysis activation remains a separate gate.

Existing v1 research can correctly become outdated under the new v2 producer. Old reports, source packets, reviews, provenance and billing were not relabeled or overwritten. The source-only bridge cannot buy a replacement interpretation, generate a forecast or grant an approval.

## Recovery

No rollback was required by these checks. To stop any later source-bridge activation, set only `NBA_OVERNIGHT_SOURCE_BRIDGE_ENABLED=false` and apply configuration through the normal Cloud deployment. It is already effectively false. Preserve analysis automation=false and all NFL/source settings. No dedicated worker needs stopping from this deployment because none was provisioned.

If code recovery is needed, redeploy prior successful **`4df92d68`**, deployment **`depl-a3485047-ec10-4722-8c72-7733e8d95827`**, through Laravel Cloud. No migration down or data restore is needed. Retain source packets, observations, reports, reviews, lineage, health and accounting.

[Redacted deployment, settings, runtime hashes and NFL evidence](nba-overnight-source-bridge-deployment-2026-11-22.json).
