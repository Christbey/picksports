# NFL pregame eighth-day schedule repair — December 9, 2026

## Failure and evidence

The latest inspected normal pipeline worker, heartbeat **605566** at **7:20:56 p.m. Central**, failed after publishing games 1899–1913. Game **1914**, San Francisco at Los Angeles Chargers (ESPN `401873124`, canonical event `9722`), had no calculation run or prediction. Production inspection receipt: `comm-a36c8f48-99b0-41b0-a513-59c18fc59f26`.

The quotes were present and fresh. Snapshot **104413**, observed at **6:10:24 p.m. Central**, contained both sides of spread and total. But the game/event kickoff and market kickoff disagreed:

| Source | Observed kickoff |
| --- | --- |
| Stored game before repair | UTC fields `2026-12-17` / `19:15:00` |
| Canonical event before repair | December 17, **1:15 p.m. Central** |
| Retained market snapshot/quotes | December 17, **7:15 p.m. Central** |
| [Current configured ESPN summary](https://site.api.espn.com/apis/site/v2/sports/football/nfl/summary?event=401873124) | `2026-12-18T01:15Z` = December 17, **7:15 p.m. Central** |

The existing [market snapshot selection](../../app/Services/Predictions/PregameMarketSnapshot.php) requires an exact kickoff match. It correctly refused the mismatched schedule rather than blending quotes for a different event time. Its generic missing/stale result did not identify the mismatch by itself. Production metadata evidence: `comm-a36c8f91-f45e-40d8-b80e-295ef7a4540c`.

The ongoing coverage gap was specific: the existing daily NFL refresh included **seven** future calendar days, while the forecast and odds pipelines included **eight**. The December 9 refresh therefore omitted December 17. The original historical writer of the incorrect timestamp has not been identified; this repair does not pretend otherwise.

## Minimal existing-code fix

[SyncCurrentWeekCommand](../../app/Console/Commands/ESPN/NFL/SyncCurrentWeekCommand.php) now changes its inherited `days-forward` option default to **8**, using the existing command definition. It still uses the same calendar iterator, 31-date bound, unique scoreboard jobs, worker routing, season/month guards and optional team refresh. Explicit day overrides still work. Other sports' defaults are unchanged.

The existing scheduled `espn:sync-nfl-current --skip-teams` now covers seven days back through eight days forward: **16 calendar dates**. The pipeline registry receives the same corrected default. No second schedule-fetch stage, provider integration, table, migration, model formula, approval change or quote-guard bypass was added. The existing [scheduler map](../../SCHEDULER_REFERENCE.md) is updated.

## Production recovery through existing code

Receipt `comm-a36c9236-22e6-40ca-b2b6-4d8f818176bd` ran the existing one-date scoreboard command at **7:44:09 p.m. Central**:

```text
espn:sync-nfl-games-scoreboard --from-date=2026-12-17 --to-date=2026-12-17 --sync
```

It synced exactly **one game**. The existing UTC parser and canonical identity coordinator corrected game 1914 to UTC date/time `2026-12-18 01:15:00` and the event to December 17 at **7:15 p.m. Central**. A read-only call to the existing market selector immediately accepted retained snapshot **104413** with complete paired spread/total coverage. No odds refresh or replacement quote was needed; retained history was preserved.

One normal unique `NFL: Pregame Pipeline` job was then requested through `RunScheduledCommand`, with the sync queue empty at dispatch. Actual worker heartbeat **605671** succeeded with exit 0 at **7:44:47 p.m. Central**. Independent readback `comm-a36c92a1-6e4e-4b44-8568-9434b9f3ce0c` at **7:45:19 p.m. Central** found **16/16 published forecasts**. Game 1914 now has prediction **109106**, successful calculation run `be802119-d4f5-44a5-a259-efbe3d90156e`, and retained market snapshot **104413**. This recovery used the already-deployed existing producer, before the preventive default change was deployed.

## Focused qualification and verification

**38 tests / 121 assertions passed in 2.97 seconds**, using SQLite in memory: NFL current-window/calendar bounds, pipeline command and runner, market safety, and stale game-state preservation. Regression coverage includes the December 9 eighth-day boundary, explicit shorter windows, postseason timing and scheduled season guards. Pint and diff whitespace passed. Push-triggered full tests remain disabled per the user's instruction.

After source deployment, verify the actual command default is 8, the scheduled command/worker contract remains intact, and the current full eight-day slate has fresh published canonical forecasts. Retain the actual worker, game/prediction/run/snapshot identifiers and source revision in the existing operational checkpoint; do not claim queued work completed or full-suite qualification.
