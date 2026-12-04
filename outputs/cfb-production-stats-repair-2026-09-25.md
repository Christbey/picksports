# Production CFB statistics repair — September 25, 2026

Completed the current-season production backfill for all 311 games that were final when the repair began, including 262 games involving an FBS team.

| Verification | Result |
|---|---:|
| Games with both team box scores and yardage | 311 / 311 |
| Games with player-stat records for both teams | 311 / 311 |
| Games with play-by-play | 311 / 311 |
| Team box-score rows | 622 |
| Player-game stat rows | 22,743 |
| Play records processed for EPA | 55,133 |
| EPA-eligible plays | 47,211 |
| Completed-game plays left unprocessed | 0 |
| Missing player identities restored from ESPN box scores | 5,132 |
| FBS team metrics recalculated after repairs | 138 / 138 |

Indiana’s Western Kentucky box score was corrected from 39 to 513 total yards. Northwestern’s Colorado box score was corrected from 171 to 423 yards. Their rebuilt season averages are 461 and 460 yards per game, respectively.

The routine importer skips athletes whose ESPN IDs are absent from the roster. This repair created only missing player identities supported by an ESPN box-score ID and name, then reran the existing player-stat importer inside database transactions. Existing player identities were preserved. One transient empty player response succeeded on retry. All 311 player imports ultimately passed.

Individual passing yards reconcile exactly to team passing yards for all 622 team-game pairs. Team-attributed statistical entries are not individual players: source checks confirmed TCU’s one rush for −31 yards and UNLV’s one incomplete pass were credited to “Team.” Accordingly, individual rushing/attempt sums can differ from team totals. Those differences were not filled with invented players.

Tonight’s Indiana–Northwestern pregame prediction was regenerated at 6:56 p.m. Central, before kickoff. Clemson–California was regenerated again at 7:44 p.m. after the final repair. The stored projections are Indiana −16.9 / total 52.6 and Clemson −4.3 / total 51.6. These are model projections, not newly validated betting recommendations.

The separate odds refresh matched 43 of 95 upcoming actionable games (45.3%), below the command’s 80% requirement, and exited with a coverage warning. That market-data gap remains. It did not prevent the statistics and metric repairs from completing.

This run repaired production records using operational commands; it did not deploy application or scheduler changes. Coverage checks establish team, individual offensive-stat, and play-by-play availability, not completeness of every optional field, injury feed, or external rating source. The external WEPA endpoint returned no 2026 data during the rebuild.

Machine-readable evidence is saved alongside this report in `cfb-production-stats-repair-2026-09-25.json`.
