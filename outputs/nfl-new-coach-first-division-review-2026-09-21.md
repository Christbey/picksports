# New head coach: first divisional matchup, no week filter

Read-only production analysis, extracted 2026-09-21T21:51:30-05:00. Replaces the Week 3 situational filter for this analysis only. No application/model changes, deployment, bets or production database writes.

## Definition

A head coach **new to the team**, not necessarily a first-time NFL head coach, making that tenure's first divisional regular-season appearance. Main cohort: a season-opening coach who did not coach that team in the preceding regular season. Require a complete current and previous regular-season schedule, known preceding coach identities, and uninterrupted same-coach identities through the first divisional game. Midseason/interim changes are not pooled; a retained interim or return after a temporary substitute is not a new tenure.

Seasons **2010–2025**. The archive begins in 2009, which supplies the prior-season baseline; treating every 2009 coach as new would be incorrect. No week-of-season restriction. Division identity uses imported flags or the codebase's NFL alignment fallback. Signed archive lines come from original nflverse closing-line context; never from mutable live/postgame odds.

This detects offseason changes from the game-coach sequence. It is not an independently verified registry of every hiring date, nor does it isolate the causal effect of coaching from team quality, injuries and other changes.

## Historical results

| Cohort | ATS W–L–P | Cover rate excluding pushes | Coach-team appearances |
| --- | --- | ---: | ---: |
| All qualifying coaches, first divisional game | 43–62–2 | 41.0% | 107 |
| At home | 23–32–1 | 41.8% | 56 |
| On the road | 19–30–1 | 38.8% | 50 |
| Underdogs, any venue | 30–40–1 | 42.9% | 71 |
| Home underdogs | 12–19–0 | 38.7% | 31 |
| Home underdogs of exactly +3.5 | 3–2–0 | 60.0% | 5 |

There are 107 coach-team appearances in **103 unique games**; four games involve two qualifying new coaches. One appearance is at a neutral site. Nested rows are overlapping, not independent evidence. All qualifying games have usable closing lines. The source contains 4,431 regular-season games and lines. Four team-seasons were conservatively excluded by complete-schedule checks: Cincinnati/Buffalo in 2022 and 2023, due to the canceled 2022 meeting and its effect on the adjacent-year completeness requirement.

The five exact home +3.5 examples are:

| Season | Coach and team | Opponent | Final margin | ATS |
| --- | --- | --- | ---: | --- |
| 2010 | Mike Shanahan, Washington | Dallas | +6 | W |
| 2018 | Mike Vrabel, Tennessee | Houston | +3 | W |
| 2021 | David Culley, Houston | Jacksonville | +16 | W |
| 2024 | Mike Macdonald, Seattle | San Francisco | -12 | L |
| 2025 | Pete Carroll, Las Vegas | LA Chargers | -11 | L |

McCarthy himself has one qualifying earlier start in this archive: Dallas in 2020, vs NYG, Dallas -7.5, won by 3 and failed to cover. His 2006 Green Bay start is outside the source window. This is not a complete career record or useful standalone sample.

## Applicability to the upcoming divisional games

- **Pittsburgh qualifies.** [Mike McCarthy is new to the Steelers](https://www.steelers.com/team/coaches-roster/mike-mccarthy). Its first two 2026 opponents were Atlanta and New England, neither divisional. Cincinnati is his first AFC North opponent as Pittsburgh head coach.
- **Arizona does not qualify vs SF.** Mike LaFleur already faced Seattle in Week 2. The [official Cardinals schedule](https://www.azcardinals.com/news/arizona-cardinals-release-official-2026-schedule) confirms that home divisional opener. Do not tag his second divisional game as his first.
- Houston, Indianapolis, Cincinnati and San Francisco have returning head coaches, not new-team coaching tenures for these matchups.

## Price and interpretation

Presented saved line: **Pittsburgh +3.5 (-105), Cincinnati -3.5 (-115)**; source production DraftKings snapshot 23633, captured September 21 at 21:40:12 CDT. Recheck before wagering; this audit did not refresh paid provider data.

With the Week 3 angle removed, the relevant all-week divisional home +3.5 cohort is 32–35 ATS. Adding the coach condition yields different nested samples: new-coach home underdogs are 12–19, but exactly home +3.5 is 3–2. The latter five-game subset is too small to override broader counterevidence with confidence.

Pittsburgh's previous 5–1 H2H ATS and 13–5 divisional ATS results came under Mike Tomlin; they cannot be claimed as McCarthy's record. Current production projects Cincinnati by 3.3, just 0.2 points inside +3.5. Thus the new angle **weakens the clean Pittsburgh case**, but does not automatically establish a Cincinnati bet. The appropriate conclusion is mixed evidence/pass pending stronger support—not a forced side.

No historical ATS percentage here is a calibrated forecast probability. Coaching/QB transitions and overlapping samples must remain visible.

## Verification

The pure audit is in scripts/audits/NflNewCoachDivisionAudit.php. Tests cover first-division selection independent of week, archive boundaries, retained interims, temporary substitutions, missing histories/lines, interruptions before the first division game, pushes and home/road symmetry. Companion JSON includes every qualifying game, coach, handicap, score margin and source snapshot ID.
