# NFL injury-aware quarterback selection — production verification

Verified September 16, 2026, approximately 10:00 PM America/Chicago.

## Deployed change

- Commits: `76bdda942bbf131a6a5548af6e0985d17e52f525` and `554b74548b63516288854a03a8eac57ee35b2964`.
- Final successful production deployment: `depl-a2c3b131-4c90-49c8-88b0-1656d5e48aa5`.
- Environment: `env-a27d3483-e0d2-445f-9993-e61fffd04683`.
- Quarterback selection now filters game-scoped confirmed unavailability before choosing a ranked depth-chart replacement. The replacement uses his own prior statistics.
- Questionable, doubtful, limited practice, and DNP alone do not automatically remove a quarterback. Missing or ambiguous replacement identities remain eligibility holds.
- Evidence is constrained by prediction/kickoff cutoff, injury dates, freshness, week, and season stage. Prior-game and NFLverse fallback paths cannot reselect a known unavailable quarterback.
- QB identity changes invalidate the research context hash. No manual player override or model-weight change was used.

## Tests

Final NFL, ESPN NFL, research validation, prop availability, and NFL unit suites: **387 passed, 2,122 assertions**. Formatting and diff checks passed.

## Production results

1. `comm-a2c3b1f1-4ae3-4c32-91a7-40089dec8bb6` (exit 0): refreshed Seattle injury and depth evidence; actual deployed prediction preview selected Drew Lock instead of Sam Darnold.
2. `comm-a2c3b242-43f0-4c4f-bc7b-c545d2047c23` (exit 0): `nfl:run-pregame-pipeline --season=2026 --days-forward=8` refreshed odds and regenerated 17 legacy predictions and 17 canonical forecasts. Readiness passed: 17 safe published forecasts, 17 recorded dispositions, 17 true-EPA applications, and 17 immutable spread/total market snapshots; no reported readiness blockers.
3. `comm-a2c3b281-17c8-4816-8379-9fddce211a5b` (exit 0): Seattle–Arizona player-prop analysis returned 16 recommendations. This is not a claim that those are approved wagers.
4. `comm-a2c3b2c4-b9ae-4837-86bb-7d9aed82a4f7` (exit 0): refreshed SEA/ARI official sources and research. Saved game 1734 QB is **Drew Lock (1665)**, using **19 prior games / 393 attempts**. Sam Darnold (1654) is excluded by the stored **Out** designation in injury snapshot `fea013d4-8c31-42cf-943e-b54048a39d1e`. Depth snapshot: `bbd38be0-7ecc-4825-8242-18669cd65719`.
5. Research report **334**, revision **558**: report `ready`, `data_complete=true`, no data eligibility reasons or quarterback model-input conflict. Overall recommendation remains `pass` because general/specialist model approval thresholds are not met. Ordinary future injury designations, roof status, and incomplete external line history remain nonblocking monitoring items.
6. `comm-a2c3b3ca-4cf3-4c42-b870-2837693e7bdb` (exit 0): audited all 17 regenerated games (1722–1738), **34 selected quarterbacks**, **zero selected quarterbacks excluded by current stored injury evidence**, and **zero missing QB identities**.

## Scope and limits

- Canonical generation remains enabled; canonical read cutover remains disabled, unchanged by this fix.
- Pipeline readiness is not a blanket research-completeness or wager-approval claim for every game. Seattle research was explicitly refreshed and verified here.
- No historical forecasts were rewritten. Unrelated working-tree CFB changes were left untouched.
- This supersedes the outstanding Seattle quarterback issue documented in the earlier September 16 uncertainty-fix report; that earlier report remains an accurate record of its verification time.
