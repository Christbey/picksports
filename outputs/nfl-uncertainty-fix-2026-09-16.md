# NFL research uncertainty fix — production verification

Verified September 16, 2026, approximately 8:43 PM America/Chicago.

## Deployed

- Backend: `32b0565d22b7171fb9c0a43cdf2ef3a63b83bb59`, Cloud deployment
  `depl-a2c39406-8ea8-4adc-afc0-73936023be5b` succeeded.
- Display: `d6cd09fa2d910d59fa75ed457b0d8cd1c0141075`, Cloud deployment
  `depl-a2c39638-5d53-4e9b-918e-80a102ba3f25` succeeded.
- 310 backend tests passed, 1,827 assertions. Changed Vue component passed
  ESLint; project TypeScript check and production frontend build passed.

## Changes

Research receives fresh paired totals and moneylines as well as spreads.
Structured uncertainty categories distinguish routine missing announcements,
future reports/usage, and normal forecast variance from material availability,
source gaps, and model-input conflicts. Application policy preserves the
researcher's original disposition, scopes holds to the affected market, and
retains whole-game conflicts across all markets including props. Unknown legacy
questions are not retrospectively cleared. Fresh research uses the new policy;
the candidate-context version invalidates earlier report reuse.

The page distinguishes nonblocking assumptions from holds and identifies the
affected market. The spread assessment is explicitly labeled. Forecast history
remains available; research-ready does not mean model-approved wager.

The required enum schema follows official OpenAI Structured Outputs guidance:
https://developers.openai.com/api/docs/guides/structured-outputs
Model, numeric model weights, search budget, and timeout were not changed.

## Production evidence

Odds command `comm-a2c394c2-0974-4219-a5d6-ff5a079e0242` refreshed 17 games,
exit 0. Targeted research command
`comm-a2c394f2-48a1-4187-93ff-b19509d87e5e` completed, exit 0. Each of its
four games received two spread, two total, and two moneyline quotes.

| Game | New report / revision | Research | Spread disposition |
| --- | --- | --- | --- |
| DET at BUF, 1722 | 327 / 551 | ready | pass; no data holds |
| GB at NYJ, 1727 | 328 / 552 | ready | pass; no data holds |
| JAX at DEN, 1731 | 329 / 553 | ready | pass; no data holds |
| SEA at ARI, 1734 | 330 / 554 | partial | hold; QB input conflict |

These are four explicitly verified refreshed reports, not a claim that every
slate report was manually rerun. The existing four-game rotating research job
continues at minutes 07, 22, 37, and 52, with the new policy on future runs.

Readiness command `comm-a2c39736-a1cb-418b-92a0-c5e54aecf769` exited 0:
17/17 canonical published events, legacy predictions, true-EPA dispositions,
immutable markets, paired spread and total coverage, and recorded dispositions;
no readiness blockers. This infrastructure check does not clear Seattle's
research hold or approve bets. Canonical reads remain disabled as previously
documented.

## Remaining real input conflict

The official Seahawks statement confirms Drew Lock will start while Sam Darnold
will not play:
https://www.seahawks.com/video/head-coach-mike-macdonald-on-sam-darnold-s-status-preparing-for-week-2-vs-az

Seattle's existing depth-chart sync was rerun through its sport-specific action
in command `comm-a2c39754-190d-4691-b339-07ab2b06bb67`: 66 entries synchronized,
but the subsequent model preview still selected Darnold. No source data was
falsified or manual player replacement made. A sourced game-specific starter
correction and model recomputation remain necessary before clearing this game.
The initial one-off diagnostic used an incorrect service-container construction
and exited 1 before syncing; the corrected invocation above exited 0.

Unrelated CFB worktree edits were excluded from both commits and deployments.
