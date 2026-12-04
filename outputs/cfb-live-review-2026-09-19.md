# CFB live prediction review — September 19, 2026

## Findings and corrections

- Live predictions froze legacy rules-v1 values instead of published canonical forecasts. Live v2 now freezes the latest qualified canonical prediction published before kickoff, with canonical ID and version. Earlier snapshots remain intact.
- Incomplete FCS/QB evidence no longer forces the live model to use arbitrary legacy defaults. The explicit fallback is the last stored prekickoff spread and total, identified as a closing-market prior, never an independent pregame model edge.
- Quarter/halftime status was monotonic: fourth-quarter games remained labeled halftime. CFB in-progress, halftime and end-period now share the same lifecycle rank. Stale scheduled updates cannot overwrite live scores.
- Live totals extrapolated early scoring too aggressively and capped totals at 100. The new remaining-rate estimate is (pregame total + observed points) / (1 + elapsed fraction), multiplied by remaining fraction, plus points already scored. There is no arbitrary 100-point ceiling.
- The existing margin estimator remains, bounded by feasible home/away scores. Team-point estimates are exposed in the live card. Spread equals home minus away; total equals their sum.
- A candidate replacement probability formula increased historical Brier error and was rejected. The existing uncalibrated probability heuristic remains; its output is not ATS probability.
- Spread/total comparisons require valid paired prices. Equivalent numeric total lines compare numerically. Quote cutoff comparisons normalize the application timezone.
- The API selects the newest snapshot. Fresh odds cannot renew the timestamp of an older score projection. Partial box scores cannot erase player statistics or trigger final prop grading. Live stat lookups use this capture's timestamps.
- In-progress games receive priority over pending final box-score retries; old final retries do not monopolize the live capture batch.

## Evidence

Exact final scoring formula replay: 623 stored states, sampled once per game per ten-minute bucket, from 113 completed games. The same frozen prior was used for both formulas.

| Metric | Old | Revised |
|---|---:|---:|
| Margin MAE | 12.0045 | 12.0066 |
| Total MAE | 10.6679 | 9.6592 |
| Moneyline Brier | 0.1390 | 0.1390 |

This is a retrospective diagnostic; multiple states share game outcomes. It is not an independent forward profitability validation. The 0.0021 margin difference reflects score rounding/feasibility handling, not a claimed margin improvement.

Production verification after main deployment: 20 live games, 14 canonical baselines and 6 closing-market baselines; all 20 produced coherent score projections, zero exceptions, and all legacy pregame fields remained unchanged.

Validation: final broad CFB/ESPN/NFL regression run passed 298 tests / 2,543 assertions; frontend typecheck also passed. Regression tests cover score-age preservation, partial box scores, and same-minute snapshot deduplication.

## Remaining evidence limitations

- New Mexico's last game contains two QBs with nine passing attempts each (Toa Fa’avae and Luke Moga). This is genuine ambiguous evidence, not a duplicate or an injury flag. No starter confirmation was invented.
- Several non-FBS opponents have zero or one stored game. Their independent pregame rating inputs remain incomplete. A closing-market live baseline supplies live tracking without pretending those missing metrics exist.
- ATS and live moneyline probability calibration is not established. The tested replacement probability formula failed the replay and was not activated.
- Possession-based college overtime, possession/field-position effects, and player workload redistribution are not modeled by this score/clock implementation. Overtime forecasts remain explicitly unavailable.

Final deployment: `9dd7f273deba3099bb0734780c2a8ac7afaa4af0`, Laravel Cloud deployment `depl-a2c970b7-496c-43a8-9eca-56be488542fb` succeeded. End-to-end production smoke test on Troy–Missouri captured snapshot 25589 with six game markets and five player projections, zero failures. The provider returned no live player-prop quotes; projections are not executable player-prop bets.
