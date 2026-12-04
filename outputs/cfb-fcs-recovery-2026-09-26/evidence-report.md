# FCS rating evidence repaired — September 26, 2026

Production verification: 2026-09-26T08:46:37-05:00.

The affected 12 FCS teams now each have 12 prior-season completed games and 3–4 current-season completed games available to the production independent results model. All 12 canonical forecasts were regenerated and published after the data repair. All 12 decisions are provisional candidates, not released bets.

## Recovered data

- Historical final scores increased from 35 to 179 unique games: 144 previously scheduled past games were finalized from ESPN game summaries.
- 177 of those games have validated, accepted box scores. Two remain quarantined for inconsistent provider rushing totals.
- All 12 teams have verified CFBD team identities and recent observed-quarterback evidence. Observed participation is not confirmation of the next starting quarterback.
- The independent rating model uses recorded final scores, with frozen source game IDs, source timestamps, model-run ID, and input hash. It is not an imported FPI rating or the newly deployed possession challenger.

## Published forecasts and changes

All margins below are the home team’s projected winning margin. Expected scores are derived from the published spread and total. These are uncalibrated score projections, not validated cover probabilities.

| FCS visitor | Home opponent | 2025 games | 2026 games | Previous home margin | New home margin | Expected visitor points | Expected home points | Prediction ID |
|---|---|---:|---:|---:|---:|---:|---:|---:|
| Central Arkansas | Florida State | 12 | 4 | 24.4 | 28.9 | 14.2 | 43.1 | 8481 |
| Bucknell | Pittsburgh | 12 | 4 | 28.1 | 34.0 | 8.9 | 43.0 | 8482 |
| Lindenwood | Eastern Michigan | 12 | 3 | 9.7 | 7.2 | 22.8 | 30.0 | 8483 |
| William & Mary | Duke | 12 | 4 | 23.3 | 27.0 | 14.6 | 41.5 | 8484 |
| Robert Morris | Buffalo | 12 | 3 | 17.8 | 15.0 | 15.8 | 30.8 | 8485 |
| Stonehill | Ohio | 12 | 4 | 21.3 | 24.3 | 12.7 | 37.0 | 8486 |
| Gardner-Webb | Marshall | 12 | 4 | 9.4 | 11.0 | 22.1 | 33.1 | 8487 |
| North Carolina Central | East Carolina | 12 | 4 | 29.3 | 22.4 | 16.2 | 38.5 | 8488 |
| Incarnate Word | Texas State | 12 | 3 | 12.0 | 11.7 | 24.5 | 36.2 | 8489 |
| Long Island University | Florida International | 12 | 4 | 27.2 | 24.5 | 11.2 | 35.8 | 8490 |
| Mercyhurst | Western Kentucky | 12 | 4 | 21.5 | 22.0 | 16.1 | 38.1 | 8491 |
| Houston Christian | North Texas | 12 | 4 | 21.6 | 31.9 | 13.7 | 45.5 | 8492 |

## Persistent production fix

Commit `75a879cd8a3411531c8fdc64bda5b7d3d6d5ed81` is deployed. Deployment `depl-a2d6a947-fa85-4f35-a266-194a3824b978` succeeded September 26 at 8:16:07 AM CT; production health returned HTTP 200.

The existing daily opponent-history command now requests authoritative summaries after schedule refreshes, prioritizes FCS opponents of FBS teams rather than selecting only the lowest team IDs, bounds summary work, routes historical work to the sync queue, skips accepted final box scores, and reports empty schedule feeds as failures. Existing importer validation remains in place. Validation: 28 tests passed, 107 assertions.

## Remaining limitations

CFBD returned no current FPI, returning-production, talent, or coaching records for these 12 teams. Its current SRS response was empty. Those provider-specific fields were not fabricated. Frozen provider responses and exact team identity matches are archived in production durable storage, including source-file IDs 458, 459, 461, 462, 463 and 464.

The published forecasts now have real independent opponent-adjusted result ratings, but the FPI-oriented approval checks still report their unavailable provider inputs. Spread calibration remains unavailable, and some forecasts disagree substantially with the market. All 12 are provisional candidates; no wager was placed by this repair.

Two 2025 box scores remain unaccepted:

- Game 5985, Robert Morris at LIU: LIU team rushing is 197 yards, while listed individual rushers sum to 198.
- Game 6668, Stephen F. Austin at Incarnate Word: UIW team rushing is 39 yards, while listed individual rushers sum to 38.

The final scores for these games are available to the result-rating model. Their inconsistent player/team box-score revisions were not accepted. This report does not claim that every historical play-by-play record or advanced metric is complete.

## Audit artifacts

- [Verified published predictions and evidence](verified-production-evidence.json)
- [Initial sparse rating evidence](cfb-fcs-rating-before.json)
- [Provider coverage responses](cfb-fcs-provider-evidence-output.jsonl)
- [Archived source and identity records](cfb-fcs-identity-and-sources-output.jsonl)
- [Rushing discrepancy source details](cfb-fcs-reconciliation-evidence.json)
- [Deployment and test record](deployment.json)
