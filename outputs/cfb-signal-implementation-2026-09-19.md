# CFB signal implementation and production verification

Deployed commit `eb665008a7d1d863eec1fc9c73756b535c006397` on September 19, 2026. Deployment `depl-a2c91752-ab79-42cc-a322-d18ee3f2a006` succeeded.

Nine signal groups are audited. Seven can affect the spread, five the total; a game may have fewer nonzero effects. Every effect is measured against the otherwise identical model with that adjustment removed. The prediction card exposes the counts and point impacts. Daily result grading measures whether each active signal helped, hurt, or was neutral, with releases kept separate and no automatic weight changes.

Production report at 2026-09-19T14:22:54-05:00: **53 forecasts replayed exactly**, including two finalized games with signal grades. Nonzero spread effects ranged from two to five groups per game; totals from three to four. Excluded: 25 games without a stored pregame forecast and 182 using unsupported fallback calculations. These excluded games do not become invented signal performance history.

The two graded games used release 1.3.0; current-release games remain pending. This establishes operational grading, not statistically validated signal weights. Baseline-removal comparisons are not standalone betting strategies. Overlapping signals and rounded counterfactual effects must not be added or treated as independent votes.

Auburn (release 1.5.1) has five active spread groups and four active total groups. Spread marginal impacts: FPI -1.8, home field +2.0, recent form -0.8, injury rating +0.2, injury records +0.6 points. Positive spread effects favor the home team. These are differences between rounded paired predictions and need not sum to the final margin.

Personnel fields, WEPA, weather and timezone direction are not direct point adjustments in this calculator; their presence must not be counted as independent applied edges. Elo is a comparison/injury reference when FPI supplies the baseline.

Validation: **248 backend tests / 1,143 assertions**, focused grader regressions, targeted ESLint, successful Vite production build and clean diff/format checks. No spread weights, saved forecasts or historical decisions were changed by this release.

Daily command: `cfb:report-signal-contributions --season=2026`, scheduled at 03:25 with heartbeat monitoring and retained application log output. Command `comm-a2c9181b-99d5-44c1-be4e-bca0296c316a` completed successfully in production.

Machine-readable results: `cfb-signal-grading-2026-09-19.json`.
