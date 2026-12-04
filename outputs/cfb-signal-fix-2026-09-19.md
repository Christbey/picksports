# CFB signal fix — production verification, September 19, 2026

Release **1.6.2** is the sole approved CFB pregame calculator. Final deployed commit: `7217aaa7a6f49bd15d4145ecebe4a3d761d4aeb6`.

## What changed

The learner no longer requires the new signal fields to have existed in old published forecasts. It replays eligible saved inputs across calculation versions and reconstructs prior-game trends from historical results and box scores. Target-game, same-day, and future outcomes are excluded from reconstructed inputs. Historical ratings use the previous season rather than the target season's final ratings.

Small current-season samples use an explicitly labeled prior-season blend. Recent-form and venue requirements remain distinct; missing observations are not fabricated.

A joint ridge model learns correlated football conditions together. Its fixed penalty is 100. It requires at least 100 training games, 50 validation games, and 20 training exposures for a weighted condition. The chronological holdout tests the capped combined adjustment, replacing 200 separate standalone significance gates.

Learned statistics are rounded before immutable JSON storage to preserve input and output hashes. Evidence is cached by release for fifteen minutes; live matchup inputs still refresh per forecast. Historical reconstruction runs daily at 03:15 through the existing scheduler. CFB slate generation now uses sequential isolated workers with per-game timeouts, preserving single-game behavior and reporting individual failures.

## Measured results

- **200** distinct executable football conditions evaluated per game (400 team orientations).
- **3,064** reconstructed games from 2022–2025; **91** rules had historical observations.
- Spread model: **75 learned weights**, 2,143 training games, 920 held-out games, one boundary-date training game excluded.
- Held-out margin MAE: **13.961739 → 13.516413 points**, a **0.445326-point / 3.2%** reduction.
- Totals candidate MAE: **12.718696 → 12.727609**; its adjustment is **disabled**.
- Same 37-game comparison: missing rule evaluations **6,820 → 2,137**, approximately **69% fewer**.
- Final complete generation batch: **33 succeeded, zero failed**. Four additional forecasts had published earlier before their games started.
- All **37** currently published release-1.6.2 forecasts passed exact output replay and saved-input hash verification.
- **28** of those forecasts changed their rounded projected margin through learned signals; **945** team-rule evaluations contributed points.
- **Zero** eligible upcoming games lack a published release-1.6.2 forecast.
- **Zero** new decisions were flagged as tracking bets; no wagers were placed.
- **277 tests passed, 2,500 assertions**, including known-answer regression math, chronological validation, data leakage exclusion, storage round-trip hashing, and worker isolation/failure handling.

## Concrete examples from published outputs

Positive margin means the home team is projected to win. These are system projections, not betting recommendations.

| Game | Baseline home margin | Adjusted home margin | Contributing team-rule evaluations |
| --- | ---: | ---: | ---: |
| East Carolina at Old Dominion | 0.0 | +2.0 | 19 |
| Florida International at Florida Atlantic | +0.1 | -1.9 | 29 |
| Charlotte at App State | +14.8 | +16.8 | 46 |
| Marshall at Missouri State | +4.3 | +6.3 | 30 |
| Troy at Missouri | +21.4 | +23.4 | 35 |

## Material limits

There are 200 candidate conditions, not 200 proven independent edges. Currently 75 carry accepted spread weights. The remaining conditions do not receive invented coefficients. Some lack archived personnel, weather, market, or sufficient game evidence; the totals model failed validation. Current-season WEPA remains unavailable from the upstream provider.

Historical reconstruction uses revised historical box scores and prior-season FPI. Availability at the original historical kickoff is not proven, and prior-season FPI differs from the weekly FPI used in live predictions. These results establish retrospective holdout improvement, not live betting profitability or calibrated cover probabilities. Spread corrections remain capped at two points; a totals correction would be capped at three points if validated.

## Audit references

- Successful training: `comm-a2c947a7-54b7-4a03-b995-e78183e09910`.
- Final release activation: `comm-a2c94f64-d2bd-4608-874a-16c2c9dd7fc6`.
- Successful full generation: `comm-a2c95c9e-75b4-4f88-b78b-c82c16bd04cb`.
- Final replay and coverage: `comm-a2c95cee-5af8-4df2-8d8d-678e5578eb6c`.
- Earlier failed publication attempts remain unpublished; their integrity checks were not bypassed.

Full rule definitions: `docs/cfb-football-signals.md`. Machine-readable evidence: `outputs/cfb-signal-fix-2026-09-19.json`.
