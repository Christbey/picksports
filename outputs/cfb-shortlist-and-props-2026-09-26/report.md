# CFB shortlist and player props — September 26, 2026

> Updated at 10:39 AM CT: these earlier projections were superseded after signal-training recovery. See [verified refreshed forecasts](../cfb-signal-recovery-2026-09-26/report.md).

Verified production daily board at 10:04 AM Central. Spread quotes were refreshed at approximately 9:58 AM; player props at approximately 10:01 AM. Forecasts are existing published projections, not a newly calibrated model. The five spread choices below are a judgment-based shortlist among forecasts with qualified input evidence and no recorded input-quality risk flags. Their cover probabilities remain uncalibrated, and this report does not approve bets.

| Rank | Spread lean | BetMGM price | Matchup | Model-versus-line points |
|---|---|---:|---|---:|
| 1 | Georgia -5 | -110 | Oklahoma at Georgia | 7.9 |
| 2 | Colorado State +14.5 | -112 | Colorado State at UTSA | 9.3 |
| 3 | App State +13.5 | -110 | App State at NC State | 5.4 |
| 4 | Hawai'i -2 | -110 | Hawai'i at Wyoming | 6.6 |
| 5 | Georgia Tech -3 | -110 | Georgia Tech at Stanford | 5.1 |

## Eligible player props

All five below pass the live board's eligibility checks. All are FanDuel quotes. Their games start at 6:30 PM Central. Historical averages are observations, not a new projected yardage or probability. Four props share Oregon–USC and are correlated.

| Player | Market | Lean | Price | 2026 average | 2026 sample | Last-five average |
|---|---|---|---:|---:|---:|---:|
| Dierre Hill Jr. | player_rush_yds | Under 57.5 | -112 | 40.3 | 3 | 35.6 |
| Jayden Maiava | player_pass_yds | Over 263.5 | -114 | 293.3 | 4 | 286 |
| King Miller | player_rush_yds | Over 72.5 | -114 | 84.5 | 4 | 92.4 |
| Marcel Reed | player_rush_yds | Over 27.5 | -118 | 39 | 3 | 38.4 |
| Jordon Davison | player_rush_yds | Under 69.5 | -114 | 64.7 | 3 | 53.6 |

## Automatic operation verified

Production commit `90f91a449c9be80702060623b6a1702ccdd16819` deployed at 10:01:10 AM Central. Targeted validation passed 17 tests with 79 assertions. The deployed full command completed with exit code 0: 63 mapped upcoming games checked, 351 quotes imported, 31 games with no supported quotes, 64 teams prepared, 333 quotes linked, five eligible recommendations and zero reported failures. Eighteen quotes remain unmatched; no player identities were invented.

The existing hourly :15 prop refresh now runs in the background with monitored success/failure, logs, and isolated preparation bounded to 512 MB and 15 minutes. A new independent :35 combined report automatically includes forecasts, player props, timestamps, and coverage gaps. Both run 07:00–23:00 Central during August–January. Verified both schedules in production, with no stale overlap mutex. The complete combined report was successfully saved to durable provider-object storage at `cfb/reports/2026-09-26/daily-board.json`.

The initial combined import/preparation run exited 1 after importing quotes. A dedicated preparation process and then the deployed isolated preparation both completed successfully. An out-of-memory root cause was not proven. This change provides a tested operational recovery and visible failure reporting; it does not assert that every historical-data or model-calibration limitation is solved.

The combined report contains 91 forecasts for 94 system-listed games and current props for 32 games. Empty or held markets remain explicit. No wagers were placed. Saved reports are snapshots; current eligibility and prices should be reread before using later snapshots.

[Full combined board](daily-board.json) · [Spread evidence and quotes](spread-evidence.json) · [Verified deployment](deployment.json)
