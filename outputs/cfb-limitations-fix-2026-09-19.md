# CFB limitation fixes — September 19, 2026

Commit: 18a226f4a781cf985b24df03ebd8e45b15b885d3. Release: 1.6.3.

## Concrete changes
- Frozen pregame moneyline training now consumes qualified, genuinely contemporaneous predictions. Exact output-hash replay permits unchanged forecasts to retain evidence across releases. Whole-date temporal splits require at least 100 training, 50 validation and 50 test games; both holdouts must improve proper scoring rules and uncertainty bounds before prospective shadow validation. Daily reassessment is scheduled. No probability artifact is automatically promoted.
- Overtime now reads actual ESPN drives, possession order, field position, down and distance. Embedded PAT results, administrative plays, stale/conflicting states and final games with null period are handled explicitly. Historical empirical outcomes require 30 distinct matching games. They remain labeled uncalibrated.
- Missing opponent metrics can use an independent ridge points model fitted from current/prior completed scores and connected common opponents. No market lines or FPI values enter its fit. Each run freezes source rows, model, input hash and observation time. Disconnected/unseen opponents remain unavailable. FPI-trained signal weights are not applied to this different baseline.
- Daily opponent schedule/history refresh runs before morning forecast generation. Production refreshed 25 opponents over two seasons: 50 requests, no reported exceptions.

## Validation
- 360 relevant tests passed, 2,873 assertions; TypeScript passed; changed Vue file formatted; PHP style and diff checks passed.
- Additional broad scheduler test exposed an existing stale assertion expecting standalone NFL generation; production scheduling instead uses the NFL pregame pipeline. That unrelated assertion remains unchanged.
- 202 completed production overtime games / 2,231 overtime plays. Matching first-OT states at first-and-10 from the 25: 69 tied first possessions; 60 tied second possessions; 61 second possessions trailing seven. Trailing three had only 26, so no estimate.
- 2025 date-separated retrospective independent-rating evaluation: 145 limited-history matchups; margin MAE 18.661 points versus 27.390 for a no-team-strength home-advantage baseline. Five matchups lacked connected evidence. This is not sportsbook superiority, probability calibration or a point-in-time audit of historical data availability.

## Remaining evidence limits
Live regulation probabilities have not passed calibration validation. Rare overtime states remain below the sample threshold. Independent ratings are explicitly uncalibrated, and personnel or market evidence can still restrict betting approval. Newly backfilled history is not retroactively treated as available before its ingestion.

## Confirmed production outcome
Deployment succeeded: depl-a2c979a4-e45a-460f-8b35-1dbb64361870. Release 1.6.3 approved; 1.6.2 retired. Recovered a pre-deployment orphaned pipeline lock after checking process state and unchanged ownership.

Eight fresh upcoming-game predictions published, zero generation failures. All eight reproduced their exact output hashes after database storage. Six use the existing FPI baseline; two now use independent completed-result ratings (game254 Boise State–South Dakota and game259). Overtime schema present; two immutable result-rating runs stored. Preview found connected score evidence for95 upcoming games over8days.

Moneyline and spread calibration both returned insufficient evidence: zero qualified completed forecasts with exact output compatibility for1.6.3. Older incompatible or unsafe records were explicitly excluded, rather than relabeled. The data/training path is fixed, but calibrated betting probabilities are not active. Live regulation calibration also remains unvalidated.
