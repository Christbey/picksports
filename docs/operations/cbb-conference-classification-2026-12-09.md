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

For this focused repair, qualification used the relevant ESPN/CBB tests, updated resolver and peer-group checks, formatting, full quality checks, all 365 provider inputs, application replay and independent review. The user explicitly directed expedited deployment instead of waiting for unrelated full-suite lanes. Main has no protected status-check requirement. The broad suite was not claimed green. Postdeployment acceptance:

1. Confirm the active release and actual runtime code/configuration.
2. Resolve the 13 American identities and Saint Francis through the deployed resolver. Update only `conference` and `division` on those exact existing rows, with checked expected prior values, in one transaction. Do not run an unrestricted all-team/profile sync or change Elo, logos, names, historical games or timestamps.
3. Read production independently and reconcile all 365 expected provider IDs and their conference/division labels. Require zero missing IDs, duplicates, or mismatches, all 32 conferences, 79 Power / 286 Other Division I, and the verified Saint Francis correction. Check preserved nonclassification row fields.

The [365-team CSV](cbb-conference-team-coverage-2026-12-09.csv) now records the independently verified production conference/division labels; all 365 rows match. Conference sources are the [season-specific conference index](https://sports.core.api.espn.com/v2/sports/basketball/leagues/mens-college-basketball/seasons/2027/types/2/groups/50/children?limit=1000) and each referenced membership endpoint, not the raw Division I team index. That root index contains a stale inactive Hartford entry, and must not cause an unnecessary team insertion.

Zero missing team identities does not certify complete game/player/statistical inputs or prediction readiness. Historical membership remains a separately documented limitation: current mutable team profiles must not be represented as season-specific historical membership records.

## Release and production evidence

- Source release: `3772f08c0314bc639a07d4964cd2e08f43ea2a13`, [PR 245](https://github.com/Christbey/picksports/pull/245). Cloud deployment `depl-a36c81eb-bb21-4ddb-8cef-fcea2313270d` succeeded December 9 at **7:00:39 p.m. Central**.
- Relevant checks: 850 existing ESPN/CBB cases passed / 3,405 assertions; final updated resolver checks 11 / 34; updated peer-group case 1 / 14. These focused runs overlap; do not sum them as unique coverage. [Quality run](https://github.com/Christbey/picksports/actions/runs/48441510491) passed. Formatting, whitespace and documentation checks passed; independent review found no remaining blocker.
- All 365 live season-team records matched their expected conference references; zero unavailable/mismatched/inactive records. A no-network/no-write replay through the actual candidate resolver matched all 365 recorded provider field projections.
- One production correction: `comm-a36c82d0-7bb3-46fa-8180-5e86b1e906c3`, successful exit 0 and `committed=true`, changed exactly **14 rows**. Only conference/division were updated; the whole postimage check preserved timestamps and all other inspected team fields. No new tables or migrations.
- Independent read-only verification: `comm-a36c82f9-b6ce-4a6b-a977-469b582af105`, successful exit 0 and **`passed=true`**, December 9 at **7:01:32 p.m. Central**. **365/365 matched, 32 conferences, 79 Power / 286 Other Division I; zero missing IDs, duplicate provider IDs, classification mismatches or extra D1 profiles.** Saint Francis correctly has no conference and the verified non-D1 level. Classification digest: `dc5cee4d97c1ba133779eaa224faf5d6d7287cff30353a2d6a52dbea392eb42d`.
- The broad [full-suite run](https://github.com/Christbey/picksports/actions/runs/48441510550) remained incomplete and was canceled under the user's subsequent instruction to stop slow automatic tests. It is not represented as passing. The duplicate main-push suite was also canceled; unrelated runs were untouched.

## Temporary automatic test policy

On December 9 the user explicitly requested disabling tests on push to allow focused work tonight. The `tests` and `SDK Contracts` workflows no longer have a push trigger. Pull-request runs remain enabled; both workflows can run manually, and the existing scheduled full-suite run remains enabled. The fast `quality` workflow still runs lint, formatting and type checks on push. Application push-to-deploy remains enabled. Restore push triggers by explicit follow-up; no automatic restoration time was inferred.


## WCBB uses the same seasonal membership contract

CBB and WCBB now reuse the existing resolver through `App\Actions\ESPN\Concerns\ResolvesCollegeBasketballMembership`; each selects its own configured ESPN league and season. WCBB enables the existing core `team_by_season` route and its single-team sync command is bound to the existing WCBB action. Use `espn:sync-wcbb-teams --espn-id=<verified-provider-id>` for a targeted authorized refresh. These commands write team metadata; they are not read-only analysis requests.

The site response's `groups.id=51` is not a conference. A matching seasonal team reference resolving to `id=51`, `name=Non-NCAA Division I`, `isConference=false` produces `conference=null`, `division=Non-NCAA Division I`. For example, Mobile's provider ID2920 resolves through the women's 2027 group51, not a men's group or a guessed school-name match. This broad classification does not distinguish DivisionII, DivisionIII, NAIA, NJCAA or other governing bodies. Preserve that uncertainty. Missing evidence, mismatched provider identity, wrong season/league, or incomplete conference ancestry preserve stored membership.

Classification does not establish game-history coverage or authorize default efficiencies. A confirmed non-DivisionI opponent with zero observed completed games remains held under the existing WCBB metric-source policy. The repair adds no tables, schema, metrics defaults, Elo changes or cleanup.
