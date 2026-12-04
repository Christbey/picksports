# Expanded NBA research canary — November 21, 2026

**The rerun passed for SAC and BOS only.** Production now serves `2dbf544ce016b7294c88e03b64a428671b16a0b8` on deployment `depl-a348423b-b721-46d2-9b71-57fe7fad0212`. Research/review automation is off, all **145 environment values are unchanged**, and the existing scope still expires at **7:55:04 p.m. Central on November 21**. No teams or time were added to the canary.

The repeated assessment is **current / partial**, report **2608**, with **12 findings**. Both teams now have contextual coverage for availability, lineup, rotation and rest/travel. Coverage is not confirmation of a starting five or approval of a bet.

| Topic | Grounded evidence now available | Remaining limitation |
| --- | --- | --- |
| Availability | Complete ESPN injury collections for the two selected teams | Team-level reports, not league-official game availability |
| Lineup | Fresh current-season, roster-mapped depth-chart projections | ESPN's event summary has no explicit five-player starter flags; projections remain unconfirmed, with reported availability conflicts retained |
| Rotation | Latest three completed raw box scores per team, labeled MIN values and explicit DNP flags, verified event/team/date/final status and team minute totals | Historical usage, not tonight's allocated minutes |
| Rest/travel | Stored prior-game spacing, Central-calendar rest days, and venue-city sequence | Hours between tipoffs are not recovery hours; venue sequence is not an actual flight or itinerary |

For this stored matchup, the schedule-derived context is 0 full rest days / 24 hours between tipoffs / Los Angeles → Sacramento for SAC, and 2 full rest days / 72.5 hours / Denver → Sacramento for BOS. These are descriptive stored/provider facts with record references, not numerical model adjustments.

## Data gap found and fixed

The first strict rerun correctly stopped at rotation coverage. Legacy normalized box scores had null-minute rows without retained DNP provenance, and SAC's latest completed game had no player-stat rows. We did not relabel null as zero, backfill those normalized tables, skip that latest game, or alter an approval to make the canary pass.

The research-only capture now archives the latest three raw game summaries per selected team along with the current summary and two current-season depth charts: at most **nine JSON requests**, 2 MiB per response and **4 MiB total retained envelopes**. Explicit `didNotPlay=true` is the only raw-DNP zero-minute rule; missing or malformed played minutes still fail completeness. A bounded per-game lease prevents overtaking captures. Raw event/team/kickoff identity and final status are checked before historical evidence is used.

The successful rerun made **9 provider requests**, all for NBA context. Availability reused the existing original network observations through the normal five-minute cache. All nine context response envelopes were successful. Immutable context snapshot **2** retains the raw body and original observation time for each endpoint. Cached availability replay reused snapshots and did not freshen their timestamps. Capture/assessment remain explicit manual commands; no refresh schedule was added.

## Why research remains partial

Lineup projections must not be mistaken for reported game starters. Both sides retain `game_starting_five_not_confirmed`; projected BOS starters also have availability conflicts. These remain visible open questions. Two-sided research evidence is still incomplete, and no supporting betting argument was manufactured to clear that requirement. No AI interpretation, numerical adjustment or betting approval was produced.

The preserved original canary scope ends at 7:55:04 p.m. Central, even though an individual source/assessment may have a later intrinsic two-hour expiry. Once the scope expires, structured admission is denied and stored research cannot remain applicable solely because its source TTL is unexpired.

## Production preservation and validation

- The new immutable context table was added by exactly one migration: `2026_11_22_001000_create_nba_research_context_snapshots`. Ledger **354 → 355**, no pending candidate migrations. The follow-up raw-boxscore parser required no additional migration.
- **129 tests / 628 assertions** pass on SQLite. The initial context expansion also passed **128 / 625** on disposable MySQL 8.4.6, including schema rollback/reapply; the final raw-DNP/missing-normalized-input fixture passes. The disposable database was removed. Six frontend tests, asset build, Vue/TypeScript, scoped ESLint/Pint and whitespace checks passed.
- The successful production canary guard verified no forecast/approval changes, no attempted normalized player-stat/depth-chart/NFL writes, no new NBA AI work and no queued dispatches. No PDFs or OpenAI requests were made.
- Effective scope remains exactly team IDs **2 and 26**. Observation/state rows belong only to those teams; context packets belong only to game **1710**. The third approved structured source is event context `espn-nba-context:401910028`, not a new team admission. An unselected game was refused.
- **37 NFL schemas** and protected NFL/shared runtime code remained unchanged. NFL readers keep their canonical source, schema and compatibility policy. Existing NFL artisan generation runs on unchanged release **27** advanced the sampled prediction IDs before the context release was pushed; those were not initiated by this canary. The two subsequent readbacks match, with zero verification writes, provider calls or jobs. Preserving NFL behavior does not freeze its normal forecast pipeline.
- All **145 staged and running environment settings** match the pre-release keyed comparison. Capture/research stay bounded to the original two-team window; analysis scheduler and publisher remain false. Public health returned HTTP 200 after deployment.

See [redacted production evidence, source references, command IDs and diagnostic history](nba-expanded-context-canary-2026-11-21.json), [implementation contract](nba-expanded-context-research.md) and the [original limited-canary record](nba-limited-production-canary-2026-11-21.md).

## Review and recovery

Review the projected/unconfirmed lineups, availability conflicts and remaining two-sided evidence before any automation change. The canary window was not extended. Expiry automatically denies subsequent new capture/research admission while retaining all evidence. Immediate operator rollback remains setting only `NBA_RESEARCH_SOURCE_REFRESH_ENABLED=false` and `NBA_INJURY_OBSERVATIONS_ENABLED=false`, then applying configuration through the normal Cloud deployment. Keep all NFL and existing ingestion settings unchanged.

If expanded code rollback is needed, the prior `41d2ab41` availability-only release is compatible with the additive context table. Retain raw packets, sources, assessments and accounting; do not run migration down or restore/delete normalized stats, forecasts or approvals. Legacy normalized DNP ingestion and the missing latest-game stat refresh can be reviewed separately; this work deliberately supplied research evidence without changing that pipeline.
