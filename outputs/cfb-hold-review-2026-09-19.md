# CFB hold-policy audit — September 19, 2026

Read-only production audit at 1:56 p.m. Central, release 1.5.1, 55 published forecasts. No thresholds, forecasts, frozen decisions or approval statuses were changed.

## Findings

1. **False missing-price reports (12 games).** Market confirmation retains fresh quotes but chooses `best_quote` only from quotes already exceeding the three-point edge threshold. With a smaller edge, the probability service receives null price and emits `spread_price_unavailable`. Auburn has actual +2.5/-115 quotes at two books. Pricing and edge qualification must be separate.
2. **Calibration is a universal approval stop.** No artifact is configured. Twelve candidates have calibration as their only reported hold. Training requires at least 500/200/200 chronological samples, exact release compatibility, domain checks and prospective promotion. These requirements protect probability/EV claims, but using them to suppress all actionable directional output does not match the requested workflow. Keep probability/EV unavailable; expose provisional directional selections separately from validated wagers.
3. **Generic sample holds hide the real failure.** Thirty-four games report both insufficient sample and reliability. For Auburn–Florida, both teams have observed quarterback evidence and usable model inputs; the early-season exception fails on personnel completeness. Missing a personnel component triggers the generic six-game and reliability holds. Return the actual component-level reasons; do not claim missing historical sample where that is not the cause.
4. **Quarterback evidence is fragmented.** Twenty-eight team sides have verified season usage but unknown availability in a separate local last-game service. Season usage cannot establish current health or a confirmed starter. Distinguish inferred usage, unknown availability, and explicit injury/ambiguity; unknown availability should be considered for a warning tier, while affirmative unresolved injury conflicts retain stronger restrictions.
5. **The three-point threshold suppresses the side itself.** Auburn's model margin is zero, yielding 2.5 points of directional edge at +2.5; `best` is null because it misses the three-point policy cutoff. Keep a directional prediction visible independently from the wagering threshold. Two-book price validation should be reported separately from two books exceeding that edge cutoff.
6. **Some missing data is substantive.** Fourteen games have missing away-team ratings/metrics and use fallback calculations. Preserve unqualified-input warnings; do not promote implausible FCS mismatch projections by relaxing policy globally.

## Math scope and results

- Independently recomputed final FPI margins from frozen FPI inputs, frozen release home-field/regression configuration and stored context diagnostics. All 41 FPI-based forecasts matched the stored spread. Fourteen fallback forecasts are outside this check.
- This verifies arithmetic at the final combination step, not every upstream feature calculation, rating quality, total calculation or predictive accuracy.
- Spread cover arithmetic uses selected-side projected margin plus the selected-side handicap. Auburn: 0 + 2.5 = 2.5 points. This is not a cover probability.
- American-price EV code uses net payout 100/abs(price) for negative prices and price/100 for positive prices. EV = P(win)*net payout - P(loss); pushes have zero return. At -115, non-push break-even is 115/215 = 53.49%. A positive point edge alone does not prove that probability.
- Focused existing tests: 44 passed, 130 assertions. Passing tests verify coded behavior, including restrictive policy, not profitability.

## Recommended policy structure

- **Directional selection:** supported model margin + actual market line; always show side, edge and provenance when inputs qualify. Explicitly report a tie when the margin equals the line.
- **Provisional candidate:** fresh executable price, supported model inputs; show specific uncertainty warnings and policy thresholds. No invented probability, EV or stake sizing.
- **Validated wagering candidate:** calibrated positive EV and validated eligibility rules.
- **Unavailable/invalid:** no valid market line, corrupt/unusable model inputs, post-kickoff pregame evaluation, or incompatible evidence. Do not turn these into confident bets.

First implementation priority is separating quote selection and directional output from betting eligibility and replacing generic holds with actual reasons. Do not change the margin formula or relax every gate simultaneously; record before/after decisions against the same snapshots so behavior changes are attributable.

Production evidence: cfb-hold-math-audit-2026-09-19.json. Audit command: comm-a2c90ea0-57ec-4469-97bf-fdcb96627550.
