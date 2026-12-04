# CFB production repair — September 19, 2026

The three delegated repair tracks covered season membership, Elo integrity, and canonical forecast evidence. Production data is the primary evidence for this report.

## Completed repairs

- Restored authoritative season membership for 2021–2026, including the 14 Sun Belt teams incorrectly excluded from the rating population. Current coverage is 138 FBS teams.
- Rebuilt Elo chronologically from 4,002 eligible final games. Fresh team state, paired atomic writes, 30% offseason regression, source fingerprints, and a single rounded transfer prevent broken chains and rating inflation.
- Activated Elo `cfb-elo-2.0.1`: 8,004 active rows and 801 season initializations. All 6,892 original history rows remain archived. The independently validated replay matched all 138 endpoints, with zero errors or rounding drift.
- Completed FPI and derived team-metric coverage for all FBS teams in each repaired season: 130, 131, 133, 134, 136, and 138 respectively.
- Removed current-rating/current-injury leakage from historical metrics. Retrospective rebuilt data is explicitly excluded from claims of contemporaneous prediction validation.
- Canonical forecasts now carry verified Elo provenance, auditable prior-season support, explicit feature coverage, and null uncalibrated spread/total confidence. Missing evidence blocks qualification.
- The pregame pipeline requires complete membership/FPI and reliable injury inputs, updates Elo, then recalculates metrics before refreshing odds and generating forecasts.

## Validation and live rollout

The main scoped backend suite passed 220 tests / 1,041 assertions. Independent Python replay checked all 4,002 game calculations. Read-only production audit found zero integrity failures after activation and after forecast generation.

The first release 1.4.0 refresh published 57 forecasts. Two additional drafts were withheld because negative zero in metadata became zero during database storage. The corrective patch normalizes mathematically equivalent signed zero while retaining output-integrity checks. Release **1.4.1** is deployed at commit `4ade26f583c66879e9f63e99b97b6bcff88e096f`; all **59 upcoming forecasts published successfully, zero failed**. The final read-only audit passed with no failures. The 12 already-started games retain their original pregame forecasts. Seventeen spread signals meet the configured evidence rules; this is not an accuracy claim.

The final patch passed 212 CFB/prediction tests with 992 assertions, targeted frontend lint, and a production Vite build. The earlier broader 220-test suite covered additional pipeline and injury checks. All tracked changes are committed and deployed.

## Remaining model limits

Correct calculations do not establish profitable bets or calibrated cover probabilities. The frozen baseline comparison examined 189 completed 2026 events and found no usable paired contemporaneous FPI/corrected-Elo observations: 25 lacked a safe frozen snapshot and 164 lacked the required source provenance. New snapshots now record the evidence needed for that evaluation. Rebuilt history cannot retroactively supply it.

FPI remains the primary spread baseline when both teams have it; corrected Elo is not automatically blended into that baseline. Returning production, recruiting/transfers, coaching, detailed WEPA matchups, weather, and eastward time-zone direction are not directly applied to canonical margins. Feature diagnostics disclose this. Those additions require separate predictive validation before changing model weights.

Historical forecasts and quotes are preserved. Previously started games retain their original pregame forecast. Rule qualification is not a demonstrated probability of covering a spread.

## Evidence

- `cfb-repair-rollout-2026-09-19.json`: deployment IDs, command IDs, and final operational status.
- `cfb-elo-candidate2-validation-2026-09-19.json`: independent replay results.
- `cfb-post-activation-audit-2026-09-19.json`: live rating integrity audit.
- `cfb-final-production-audit-2026-09-19.json`: final live rating integrity and release 1.4.1 forecast coverage.
- `cfb-frozen-baseline-comparison-2026-09-19.json`: honest historical comparison coverage.
