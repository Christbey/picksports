# CFB signal and data verification — 2026-09-19

Production commit: a4fd9422c537c238676887daa91b4e02d8708667.
Deployment: depl-a2c932c2-9efe-4b48-8bca-af103a1eef19 (succeeded).
Sole approved CFB pregame calculation release: 1.6.0.

## Verified production changes

- 200 distinct executable football conditions across 11 families. Home/away evaluations are not additional catalog entries. Complete definitions: docs/cfb-football-signals.md.
- Current-season advanced metric ingestion repaired: all 15 advanced metrics populated for all 138 team metric records.
- Prior-season repair: all 18 audited advanced/WEPA fields populated for all 136 team metric records.
- Completed-game sack backfill: 201 games, 402 team records verified across five successful batches. Later routine ingestion increased the total populated current-season sacks rows to 418.
- Weather refresh: 62 created, 8 updated, 3 skipped, 0 failed. Forecast-hour timestamps and qualified venue geocoding corrected; individual provider failures no longer abort all remaining games.
- Latest odds refresh: 57/58 actionable games matched (98.3%).
- Fresh canonical generation: 38 succeeded, zero failed.
- Exact replay: all 38 newly published forecasts reproduced the saved output hash, zero mismatches.

## Material incompleteness

The deployed 200-rule path is not equivalent to 200 effective prediction inputs. Across 38 forecasts:

- 15,200 team-oriented evaluations (200 rules × two teams × 38 games).
- 1,096 triggered evaluations.
- Zero applied point contributions.
- 6,993 evaluations lacked a required input or sufficient history (46.0%).
- All 38 reported no_eligible_frozen_outcomes for residual coefficient fitting.

The remaining work is usable historical pregame evidence and supported predictive coefficients, plus missing rule-specific input coverage. Existing baseline forecasts still function. No improvement in accuracy, calibration, or betting profitability has been established by this deployment. Retrospectively generated inputs must not be represented as previously observed pregame evidence.

Current-season WEPA remains unavailable: the upstream provider returned an empty successful response. Its three fields remain null for all 138 teams; prior-season WEPA is populated.

## Validation

278 regression tests passed (2,482 assertions) before the final weather patch. The final weather patch passed 28 focused tests (166 assertions); these overlap the broader suite. Frontend lint and production build passed. Formatting and diff checks passed.

## Production evidence commands

- Release activation: comm-a2c9343c-bea8-475e-94da-e9400632322b.
- Weather refresh: comm-a2c933ec-3680-47db-9203-47303ef9007d.
- Odds: comm-a2c9345e-2d63-48af-822b-907f9d0c56d5.
- Generation: comm-a2c93481-9567-45af-868a-795b564ce598.
- Coverage: comm-a2c934bc-2b1b-4be1-aadd-bbf7caf898e8.
- Replay: comm-a2c934ed-b669-4a4a-a9f4-25e5b373c647.

No actual wagers were placed and no bets were automatically approved.
