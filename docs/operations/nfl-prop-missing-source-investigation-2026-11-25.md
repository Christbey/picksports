# Missing prospective NFL prop actuals: source investigation

Production inspected November 25, 2026, 9:28 p.m. Central. Aggregate receipt: `outputs/nfl-prop-missing-source-audit-2026-11-25.json`. This continues the [initial calibration experiments](nfl-prop-calibration-experiments-2026-11-25.md).

## Findings

The same 175 completed-game captures remain pending across 103 distinct player-games:

| Market | No player-game stat row | Required value/participation unavailable | Total |
| --- | ---: | ---: | ---: |
| Receiving yards | 34 | 24 | 58 |
| Receptions | 33 | 23 | 56 |
| Rushing yards | 3 | 20 | 23 |
| Rushing attempts | 2 | 3 | 5 |
| Anytime touchdown | 12 | 21 | 33 |
| Total | 84 | 91 | 175 |

- No alternate stored player-stat identity was found using the same ESPN ID or normalized full name on the frozen team in that game. This is a diagnostic check, not authorization to relink names automatically.
- All 175 have an exact current-season/team ESPN-to-GSIS roster mapping, but none has a matching stored nflverse weekly-stat row. The weekly-stat table is empty across seasons; this is not merely a failed join or null game ID on these matches.
- No NFL ESPN box-score source archives exist in the source registry. The previous NFL summary retrieval path bypasses caching and does not retain its response as a replayable source artifact.
- Stored nflverse play rows exist for affected games. Their inline raw payloads were omitted, with provider archives retained separately. Row counts alone do not prove a complete scoring/participation ledger or authorize reconstructing a player box score. No player values were inferred from play text, depth charts, roster membership or category absence.
- The 106 malformed-fingerprint captures remain excluded from the pending investigation.

The 84 missing rows cannot be classified as DNP from the available box-score absence. Among the 91 missing-value cases, having a reported rushing or receiving performance in another category proves activity only in that category. It does not supply an omitted receiving/rushing total. Anytime-TD settlement additionally needs sufficient scoring/participation evidence; a missing touchdown category is not a reported zero.

## Verified gap fixed in code

`NflBoxscoreSourceArchive` now records usable final NFL box scores through the existing `ProviderSourceStorage` registry and private provider disk. The NFL `SyncGameDetails` action invokes it before changing metadata or replacing player/team stats.

- Requires confirmed final completion and matching event, season and both team ESPN IDs. An already-final game with ambiguous completion is rejected rather than silently processed without evidence.
- Stores the source header and box score, excluding plays/news. Explicit zero strings and missing categories are preserved exactly; the archiver does not create any stat observations.
- Compresses JSON and enforces bounded sizes. No new database schema or inline JSON columns are added.
- Uses the existing content hash deduplication. Observation time lives in metadata rather than the hashed payload, so unchanged repeated fetches do not produce a new object just because they were retrieved again.
- Stops the import if archive creation/verification fails, leaving existing stats available for retry.
- Provides checksum/size-verified replay tied to the requested game, event and season. Retained sources are postgame evidence, not original pregame features.

This code is local and tested; it has not been deployed. It affects the normal sync's already-fetched summary and does not add provider calls or trigger a historical refresh. Historical sources were not invented or backfilled. No historical stats, evaluations, snapshots or predictions were changed by this investigation.

## Repeatable source audit

`NflPropMissingActualAudit` checks eligible final-game snapshots, existing stat identities, exact roster/weekly joins and registered NFL box-score coverage. It emits aggregates only and performs no grading, provider refreshes, writes or name-based repairs.

```sh
bash scripts/php85.sh artisan nfl:audit-missing-prop-actuals --season=2026 --output=/tmp/nfl-missing-actuals.json
```

Verify the configured target before running. A source candidate is not automatically a verified correction: replay must pass checksum and identity validation, and repairs must use explicit observed values. Future repair code should fill only confirmed missing fields with an append-only before/after/source receipt; conflicting current observations require separate review.

## Remaining historical recovery boundary

There are zero verified source-backed corrections to apply from the inspected stored evidence. All 175 remain pending. Recovering them requires an authoritative historical box score or explicit game participation/scoring evidence not currently retained in the checked tables. The next bounded acquisition should target the affected player-games, retain the original source first, and distinguish reported zeros, nonparticipation and unavailable fields. It must not regenerate pregame forecasts, overwrite quarantined evidence or turn unknown participation into zero.

The initial attempt to request a raw play payload sample was rejected by automatic approval review for production-provider-data egress. The successful follow-up returned aggregate coverage only; raw play payload export was not needed for these findings.

## Validation

Focused run: **28 tests passed, 123 assertions**, with Pint passing and the changed import action passing `git diff --check`. Coverage includes source retention/replay, deduplication, explicit-zero preservation, absent categories, wrong event/season/team, corrupt objects, cross-game replay, ambiguous final completion and import interruption before stat replacement. Existing pending-data audit, prospective capture/calibration and NFL metadata tests are included.

External ESPN source research for the 51 affected games has been requested, not assumed. AGENTS.md requires explicit external-research authorization before using provider APIs to supply missing sports facts. No such acquisition or historical repair ran during this stored-data investigation.
