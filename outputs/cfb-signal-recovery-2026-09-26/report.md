# CFB signal contribution recovery — September 26, 2026

## Verified failure

The production audit at 10:14 AM Central found no historical signal artifact for the selected production release. Forecasts used a small frozen-outcome set and reported insufficient training evidence. Production had final games and FPI rows for seasons 2021–2026; lack of stored football history was not the explanation.

The training command used the in-code release configuration, while prediction generation selected the frozen approved release. The former included a scoring-challenger configuration absent from the latter, creating different artifact and baseline hashes. Artifacts were cache-only. Training command attempts also ended prematurely without useful returned errors; an out-of-memory cause was not established. A diagnostic reconstruction completed 3,064 games using approximately 96 MB peak memory.

## Repair

Commit f3ba5b082c4d903f6af807f0d9215fcb1a34b229 selects the production release for training, persists completed artifacts on durable source storage before caching, restores artifacts after cache loss, rejects empty training overwrites, clears derived evidence after training, saves restart checkpoints every 100 games with a fixed cutoff, and checks hourly for missing evidence. The daily report includes each game's frozen signal summary and an explicit historical-training status. Fourteen targeted tests passed with 60 assertions.

## Diagnostic validation

The completed in-code configuration reconstruction used 2,143 training games and 920 later validation games, with one game excluded at the date boundary. The spread model passed the existing validation test: margin MAE 13.961739 → 13.516413, a 0.445326-point improvement (standard error 0.057717), with 75 nonzero coefficients. The total model failed: MAE 12.718696 → 12.727609. This is retrospective residual validation using prior-season FPI, not calibrated cover probability or proof of live profitability. Production-release reconstruction and refreshed forecast verification are recorded below when complete.

## Verified production outcome

Core repair deployed at 10:25:43 AM Central (f3ba5b082c4d903f6af807f0d9215fcb1a34b229). Bounded worker follow-up deployed at 10:35:52 AM Central (f491277ee9f5e2ed71421617c212067ad261c932). Final regression run: 16 tests, 71 assertions. Scheduled daily and hourly recovery now dispatch 250-game sync-worker batches. Completed training uses production release 13, version 1.6.3, with 3,064 historical games and observations for 91 catalog rules. The automatic recovery command subsequently returned ready, release 13, games 3064, exit 0.

All 94 of today's linked scheduled games were regenerated successfully, zero failures, between 10:36:40 and 10:38:57 AM Central. Fifty-three forecasts now have nonzero applied signal contributions. Thirty-nine use the independent result-rating baseline; the FPI residual weights are deliberately not transferred to that different model. Norfolk State–Chicago State and Presbyterian–Marist still have zero applied contributions because required input/rating evidence is missing. This repair does not claim complete signal coverage for those 41 games.

The live combined historical/frozen evidence fit uses 2,149 training games and 930 validation games. Spread mean absolute error improved from 13.782581 to 13.378387 (0.404194 points). The totals model worsened from 12.836129 to 12.850323 and remains inactive. These are retrospective point-error tests, not betting ROI or calibrated cover probabilities.

### Before and after

| Matchup | Previous projection | Refreshed projection | Applied signal contributions |
|---|---|---|---:|
| UCLA at Maryland | Maryland by 0.4 | Maryland by 2.4 | 43 |
| Oklahoma at Georgia | Georgia by 12.9 | Georgia by 14.9 | 38 |
| Colorado State at UTSA | UTSA by 5.2 | UTSA by 3.2 | 46 |
| App State at NC State | NC State by 8.1 | NC State by 6.0 | 44 |
| Hawai‘i at Wyoming | Hawai‘i by 8.6 | Hawai‘i by 6.6 | 34 |
| Georgia Tech at Stanford | Georgia Tech by 8.1 | Georgia Tech by 6.2 | 34 |

Counts are applied team-oriented rule contributions, not necessarily distinct rule IDs. Forecasts also refresh ordinary inputs, so the whole before/after difference need not equal only the signal adjustment. The configured spread correction is capped at two points.

Completed-game forecasts, including Clemson–California, were preserved unchanged; their original zero-contribution records remain historical evidence. No bets were automatically placed. The refreshed daily report is saved in production durable storage at cfb/reports/2026-09-26/daily-board.json and includes 94 forecasts and five eligible player props.

[Verified per-game contributions](verified-forecasts.json) · [Combined forecast and prop board](daily-board.json) · [Production training validation](production-training.json)
