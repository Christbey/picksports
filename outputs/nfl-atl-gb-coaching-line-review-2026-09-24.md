# Falcons–Packers: coaching and exact-line history

Read-only production query completed September 24, 2026, 14:49 CDT. No forecasts, settings or data were changed.

Latest quoted production line: DraftKings GB -4.5 (-115), ATL +4.5 (-105), fetched 14:10 CDT. The historical comparison below is at exactly that signed handicap and venue; it is not a nearby-line bucket.

## Method

- 2009–2025 completed regular seasons; 4,431 games, all with verified archived lines; no week-number filter.
- Source: production nfl_games and game_odds_snapshots, source=nflverse, bookmaker=nflverse_closing, market_context source=nflverse_schedules and line_type=closing.
- Historical home handicap = negative original market_context.spread_line. Do not use the legacy reversed sportsbook payload.
- All archive snapshots for a game must contain a valid numeric source line and agree; otherwise exclude the game. Each game counts once per selected side.
- ATS outcome = final team scoring margin + its actual historical closing handicap. Outright = final winner, not moneyline ROI.
- Exclude neutral/unknown venues from home/road cohorts. Historical coach identities use the game record, not today's team coach.
- All 8,862 side observations had a nonblank coach identity. Current coach identities corroborated with official team sources below; this does not independently validate every historical identity.
- Completed 2026 games are outside this closing-line archive audit. Current lineup and old QB/roster eras differ. Nested and opposite-side records overlap.

## Exact line and venue

| Cohort | ATS W–L–P | Outright W–L–T | Games |
| --- | --- | --- | ---: |
| League home favorites -4.5, 2009–2025 | 46–53–0 | 64–35–0 | 99 |
| League road underdogs +4.5, 2009–2025 | 53–46–0 | 35–64–0 | 99 |
| League home favorites -4.5, 2020–2025 | 15–20–0 | 23–12–0 | 35 |
| League road underdogs +4.5, 2020–2025 | 20–15–0 | 12–23–0 | 35 |
| Green Bay home -4.5 | 3–0–0 | 3–0–0 | 3 |
| Atlanta road +4.5 | 1–1–0 | 1–1–0 | 2 |

Green Bay's three games were September 8, 2011 (+8 final margin), November 16, 2014 (+33), and September 28, 2015 (+10), all under Mike McCarthy. No exact home -4.5 sample for Matt LaFleur in this archive.

Atlanta's games were September 27, 2009 (-16 final margin) and October 23, 2011 (+7), both under Mike Smith. No exact Atlanta road +4.5 sample for Kevin Stefanski in this archive.

## Coaching cohorts

| Cohort | ATS W–L–P | Outright W–L–T | Games |
| --- | --- | --- | ---: |
| LaFleur home favorite, 2019–2025 | 29–19–0 | 37–11–0 | 48 |
| LaFleur home favorite, 2023–2025 | 10–8–0 | 12–6–0 | 18 |
| Stefanski road underdog, 2020–2025, Cleveland | 13–21–1 | 9–26–0 | 35 |
| Stefanski road underdog, 2023–2025, Cleveland | 5–13–1 | 4–15–0 | 19 |
| Stefanski road +4.5, Cleveland | 0–1–0 | 0–1–0 | 1 |
| LaFleur vs Stefanski | 0–2–0 | 1–1–0 | 2 |

Stefanski's one road +4.5 game was December 11, 2022 at Cincinnati, a 13-point defeat. This one observation is not a useful standalone trend.

Coach head-to-head games: December 25, 2021, Cleveland +7.5 lost by 2 at Green Bay; September 21, 2025, Cleveland +8.5 beat Green Bay by 3. Stefanski is therefore 2–0 ATS, 1–1 outright in those two games. Neither involved Atlanta or tonight's +4.5 line.

## Interpretation

Broader coaching situations support Green Bay. Exact-line league history modestly favors Atlanta covering, and the tiny coaching head-to-head also favors Atlanta ATS. They do not agree sufficiently to upgrade Green Bay -4.5 to a strong pick. A Green Bay outright lean remains compatible with Atlanta covering.

Stefanski is new to Atlanta, not a rookie NFL head coach. This is not a divisional matchup, so a first-divisional-game/new-coach trend does not apply. Coaching continuity and short-week preparation are qualitative considerations, not an independently measured ATS edge in this report.

Official corroboration:
- [Packers game preview: current coaches and 1–1 head-to-head](https://www.packers.com/news/packers-host-falcons-in-home-opener-week-3-2026)
- [Stefanski biography: prior Cleveland tenure and 2026 Atlanta appointment](https://www.atlantafalcons.com/team/coaches-roster/kevin-stefanski)
