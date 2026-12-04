# Atlanta–Green Bay: production forecast driver audit

Game: NFL 1738, September 24, 2026. Read-only production review September 25, 2026.

## Source and scope

Frozen prediction feature snapshot **191514**, generated **2026-09-24 18:20:11 CDT**. Latest recorded decisions: **84016** (moneyline), **84017** (spread), **84018** (total). This explains the saved legacy model, not the separate canonical or research-preview forecasts. The deployed injury method was read directly from production; newer local code was not substituted. No forecast was regenerated and no production data or settings were changed.

All three records were tracking-only `model_no_bet` selections. They still have W–L outcomes, but should not be presented as approved wagers. The snapshot had no challenger outputs and used the baseline forecast.

## Numerical path

Positive margin means Green Bay's projected winning margin, not its sportsbook handicap. Values below are rounded for display.

| Stage | GB projected margin | Combined total |
| --- | ---: | ---: |
| Elo plus home field | 6.84 | 46.23 |
| EPA blend | 4.77 | 45.10 |
| Two-game scoring/efficiency environment | 4.77 | 43.70 |
| Quarterback profile | 4.98 | 43.70 |
| Sack-rate/rushing matchup | 5.23 | 43.16 |
| Historical/schedule context | 6.24 | 42.76 |
| Injury penalties, including stage rounding | 4.90 | 35.10 |
| Historical residual calibration | 4.92 | 35.50 |
| Market blend | 4.71 | 38.70 |
| Published precision | 4.7 | 38.7 |

Snapshot win probability after calibration/shrinkage: **64.9047%**; decision model probability: **65.0%**. Those are model estimates, not established calibration quality.

## Why the sides were selected

- Moneyline: positive home margin and approximately 65% home-win estimate.
- Spread: unrounded margin 4.712 versus market-implied GB margin 4.5; only **0.212 points** of modeled edge.
- Total: projection 38.6983 versus market 43.5; **4.802 points** toward the under.
- Model eligibility explicitly said `eligible=false`, `model_approved=false`; data was marked complete, but general/specialist approval thresholds were not met.

## Inputs and limitations

### Elo and EPA

GB Elo **1512**, ATL **1461**, home bonus **25** Elo; adjusted difference **76** multiplied by **0.09** gave **6.84** points. EPA net difference **0.066** with **35%** blend weight pulled the margin down to **4.7694** and total to **45.103**. EPA did not create the larger GB margin; it moderated the Elo forecast.

### Quarterbacks versus team-level data

The QB component correctly identified **Michael Penix Jr.**, not a backup. It compared Love's **57 prior games / 1,597 attempts / 7.556 yards per attempt / 5.45% TD rate** with Penix's **14 / 381 / 7.236 / 3.15%**. Scores **1.883 vs 0.924**, blended at **22%**, added about **0.211 points** to GB.

Other components still used each team's first **two 2026 games**. Atlanta's profile contained **8 points per game**, **4.222 yards per play**, **23.7% third-down conversion**, **0% red-zone rate**, and **12.96% sacks allowed per pass attempt**. Those games were played before Penix's return. Identifying the returning starter did not reweight these team-level profiles to his expected offense.

GB's two-game profile had **21 points per game**, **5.117 yards per play**, **10.77% defensive sacks per opponent pass attempt**, versus ATL's **5.19%**. The trench calculation used sacks and rushing efficiency, not measured pressure rates or blocking charting. It recognized an ATL rushing advantage, but its combined score still gave GB about **0.248 points**.

### Historical context

Context added **1.007 points** toward GB: recent division/conference record heuristics **+0.470**, same-week historical records **+0.604**, and head-to-head **−0.067**. These were not historical ATS-at-this-line evidence. The same-week component remained active. Coaching contributed **zero numeric points**; the new coach was uncertainty/context, not a validated coach ATS adjustment. Prior playoff pedigree also contributed zero numeric points.

### Total reductions

The team-efficiency stage removed **1.4 points** after weighting (raw adjustment −6.256 capped at −4, weighted 35%). Trench proxies removed **0.54**, short-rest context **0.40**. Actual weather removed **zero**: **62°F, 4.5 mph wind, no precipitation**.

The largest single decrease was **7.70 injury points**. Weighted injury totals were GB **13.75 out / 1.10 questionable**, ATL **11.55 out / 0 questionable**. These are impact-weighted counts, not literal player counts.

Deployed calculation:

```text
total adjustment = -[(13.75 + 11.55) × 0.30 + 1.10 × 0.10]
                 = -7.70
```

The total formula pools offensive and defensive absences into the same downward adjustment. The saved injury rosters included offensive absences such as Reed, Jacobs and Banks, but also defensive absences such as Parsons and A.J. Terrell. Defensive absences therefore cannot increase expected opposing scoring within this stage. Long-term absences can also overlap with already-observed team performance; the pool has no offense/defense separation or per-game counterfactual baseline in this formula.

The **−1.32 margin adjustment** actually worked against GB, since GB's weighted injury penalty was larger. Injuries did not strengthen the GB winner pick; they strongly suppressed the total.

Historical calibration then added **0.3971 total points** and **0.024 margin points**. The final market blend used **50% model / 50% market** on margin and **60% model / 40% market** on total. Market input raised the depressed total to 38.7; this was not an independent model-versus-market comparison.

## Interpretation

The central failures to investigate are the offense/defense injury-total direction, backup-QB contamination of two-game team profiles, tiny spread edges presented alongside stronger-looking forecasts, and weak historical heuristics treated as numeric adjustments. One result does not establish the optimal replacement coefficients. Changes need frozen-input replay and out-of-sample validation rather than tuning to this final score.

