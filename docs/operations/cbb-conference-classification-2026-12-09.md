# CBB conference classification repair — December 9, 2026

## Scope and accepted definition

Use the existing CBB team sync, HTTP client and team columns. No tables, migrations, model weights or shared CFB/WCBB resolver changes are included. Database cleanup remains out of scope.

The user's Power conferences are ACC, Big East, Big Ten, Big 12 and SEC. The other 27 Division I conferences include Pac-12 and UAC. The season 2027 provider conference union contains **365 unique team IDs across 32 conferences: 79 Power / 286 Other Division I**.

## Reproduced problem

Production inventory command `comm-a36c5822-c6ea-4df6-a888-80cfb414c72a` succeeded December 9 at 5:01:45 p.m. Central on revision `2ea496a4c0602ad9d71689fdb43e466f14dde029`. All 365 expected team IDs exist. 352 have matching conference labels; all 13 American teams have `conference=NCAA Division I`, `division=NCAA Basketball`.

Example: Memphis (local 163 / ESPN 235). The [general team endpoint](https://site.api.espn.com/apis/site/v2/sports/basketball/mens-college-basketball/teams/235) returns generic group 50, explicitly `isConference=false`. The [season 2027 team record](https://sports.core.api.espn.com/v2/sports/basketball/leagues/mens-college-basketball/seasons/2027/teams/235) references group 62, which is `American Conference`, `isConference=true`, with Division I parent 50. The old shared resolver accepted the general group as the conference.

Production also stores Saint Francis (local 252 / ESPN 2598) as NEC / Division I. Its season 2027 record is inactive and references group 51, explicitly named `Non-NCAA Division I`. This supports removing its stale current conference membership, without identifying a particular lower division or JUCO status. Preserve its team row and historical games.

## Changes in existing code

- [CBB SyncTeams](../../app/Actions/ESPN/CBB/SyncTeams.php) resolves membership through existing `getTeamBySeason()` and reference-fetching methods. It verifies team identity, season reference paths, group identity, the conference flag and the Division I parent. Existing per-action reference caching is reused.
- Missing or malformed evidence excludes both classification attributes from persistence. This is necessary because the DTO itself still serializes generic site group values; merely skipping an override would erase good stored data.
- Verified non-Division-I membership sets `conference=NULL`, `division=Non-NCAA Division I`. It does not infer JUCO or Division II/III.
- [Existing rating consumer](../../app/Services/CBB/CbbScoreMarginRatings.php) recognizes that explicit non-D1 division label alongside its existing supported classifications. No rating formula or weight changes.
- [Existing configuration](../../config/cbb.php) removes Pac-12 from the power list. This is the agreed definition; the setting alone is not a claim that every model/UI consumer displays power tiers.

Before / after example:

```text
Memphis:      NCAA Division I / NCAA Basketball -> American Conference / NCAA Division I
Saint Francis: Northeast Conference / NCAA Division I -> NULL / Non-NCAA Division I
```

## Checks and release acceptance

Regression checks cover the generic-site/season-American mismatch, configured and calendar-derived seasons, unavailable source evidence, wrong team/season/group identities, missing parents, generic nonconference groups, verified non-D1 membership, reference-cache reuse without persistence, the five-conference rule and downstream peer-group recognition. Existing ESPN team sync tests are included in the focused run. Tests use SQLite in memory, not a protected local or production database.

Before deployment, require focused checks, formatting, independent review and the repository-selected release checks. After deployment:

1. Confirm the active release and actual runtime code/configuration.
2. Resolve the 13 American identities and Saint Francis through the deployed resolver. Update only `conference` and `division` on those exact existing rows, with checked expected prior values, in one transaction. Do not run an unrestricted all-team/profile sync or change Elo, logos, names, historical games or timestamps.
3. Read production independently and reconcile all 365 expected provider IDs and their conference/division labels. Require zero missing IDs, duplicates, or mismatches, all 32 conferences, 79 Power / 286 Other Division I, and the verified Saint Francis correction. Check preserved nonclassification row fields.

The [365-team CSV](cbb-conference-team-coverage-2026-12-09.csv) is the initial review inventory until its stored-label/status columns are updated from the final production readback. Conference sources are the [season-specific conference index](https://sports.core.api.espn.com/v2/sports/basketball/leagues/mens-college-basketball/seasons/2027/types/2/groups/50/children?limit=1000) and each referenced membership endpoint, not the raw Division I team index. That root index contains a stale inactive Hartford entry, and must not cause an unnecessary team insertion.

Zero missing team identities does not certify complete game/player/statistical inputs or prediction readiness. Historical membership remains a separately documented limitation: current mutable team profiles must not be represented as season-specific historical membership records.

## Release and production evidence

Pending: record the frozen candidate, checks, deployment and independent production readback here. No production correction is claimed by the initial document.
