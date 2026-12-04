# NFL prop learned signal: evidence audit and implementation plan

Status: initial validation and offline calibration experiments implemented; remaining rollout phases proposed. No published scoring changes or promotion performed.
Implementation update: the dataset validator and initial receiving calibration experiments are now implemented and executed; see [results and commands](nfl-prop-calibration-experiments-2026-11-25.md). Production scoring remains unchanged. The original audit below remains a point-in-time inventory.
Audited November 25, 2026, 8:38 p.m. America/Chicago using read-only Laravel Cloud production queries. The application API does not expose the required experiment snapshots. Aggregate receipt: `outputs/nfl-prop-signal-evidence-audit-2026-11-25.json`; primary command `comm-a3507bbf-2d2b-4c11-9915-025ec19da783`. No player-level data exported.

## Decision

Start offline probability-calibration experiments for receiving yards and receptions. Test rushing yards as a smaller secondary cohort. Do not replace published scoring yet. No market currently has evidence sufficient to approve a learned production replacement: the current experiment code cohort contains one graded NFL week, and the entire prospective history covers Weeks 7–11.

The target is a learned outcome probability plus offered-price expected value and separate evidence uncertainty. Do not rename the existing heuristic confidence score a calibrated probability. Calibration corrects existing probabilities; a multi-input evidence model is a separate candidate that learns evidence weights.

## Production evidence inventory

Policy: `nfl-prop-probability-v1`, season 2026. Published prop model remains `nfl-player-prop-v4-integrity`; the audited prospective cohort predominantly records `nfl-player-prop-v5-matchup-shadow`. Results from that experiment do not establish the published v4 model's performance.

- 3,158 captures; 2,679 graded non-push records; zero recorded pushes.
- 106 excluded records fail the fingerprint-version requirement; preserve their quarantine.
- 373 ungraded safe captures: 175 belong to final games; 198 belong to games not final. The report's combined pending count must not be described as entirely missing actuals.
- 2,636 distinct graded player-game-market outcomes across code versions: 43 graded records repeat underlying outcomes. Markets and players within the same game are also correlated.
- Every graded record passed frozen hash, pregame timing and stored UTC kickoff checks. All 2,679 graded kickoff instants independently match canonical SportEvent timestamps.
- Mutable prop tables contain 9,647 graded rows. These are not automatically eligible prospective forecasts; do not mix them into training or multiply the evidence count without verified immutable pregame lineage.

| Market | Graded records | Distinct player-game outcomes | Games | Final-game pending | Readiness |
| --- | ---: | ---: | ---: | ---: | --- |
| Receiving yards | 661 | 651 | 58 | 58 | First offline candidate |
| Receptions | 659 | 649 | 58 | 56 | First offline candidate |
| Anytime touchdown | 380 | 372 | 58 | 33 | Separate binary pilot; no two-sided market baseline |
| Rushing yards | 301 | 295 | 58 | 23 | Secondary simple-calibration experiment |
| Rushing attempts | 193 | 189 | 58 | 5 | Limited pooled research; avoid standalone feature model |
| Passing attempts | 97 | 96 | 55 | 0 | Insufficient standalone fitting evidence |
| Passing completions | 97 | 96 | 55 | 0 | Insufficient standalone fitting evidence |
| Passing interceptions | 97 | 96 | 55 | 0 | Insufficient standalone fitting evidence |
| Passing touchdowns | 97 | 96 | 55 | 0 | Insufficient standalone fitting evidence |
| Passing yards | 97 | 96 | 55 | 0 | Insufficient standalone fitting evidence |

Distinct outcomes are a deduplication count, not a claim of statistical independence. This table combines version counts only for inventory; do not pool differing forecast semantics automatically.

## Version separation and measured performance

| Code prefix | Graded | Captured date range, Central | Interpretation |
| --- | ---: | --- | --- |
| `f6a1a583` | 52 | October 25 | Initial corrected capture; one game |
| `6d0c8b33` | 1,412 | October 25–November 12 | Largest cohort; at most four graded weeks per market |
| `75fa54d7` | 579 | November 14–15 | One graded week |
| `8ff34641` | 100 | November 15–19 | Two games across two graded weeks |
| `053a082e` | 536 | November 21–25 | Latest captured cohort; one graded week |

Two earlier 53-record code cohorts are quarantined and contribute no graded evidence. Full hashes, market counts, outcome classes, Brier/log loss and observation ranges are in the receipt.

Same-sample Brier scores for the largest cohort (lower is better):

| Market | n | Model | Two-sided normalized market |
| --- | ---: | ---: | ---: |
| Receiving yards | 342 | 0.2668 | 0.2503 |
| Receptions | 340 | 0.2651 | 0.2462 |
| Rushing yards | 161 | 0.2743 | 0.2499 |
| Rushing attempts | 104 | 0.3097 | 0.2481 |

These are descriptive cohort comparisons, not calibrated holdout results or significance tests. They do not justify ranking by claimed raw model edge. In the latest cohort, receiving yards (138 records) and receptions (138) also trail their paired market benchmark. All 380 graded anytime-TD records lack paired over/under prices: do not invent a no-vig probability from their one-sided quote. Offered-price returns remain measurable separately.

## Existing components to reuse and gaps to close

- `NflPropProbabilityExperiment` already captures immutable snapshots, grades observed actuals, and reports by market/code version. Its capture key already deduplicates within code/game/player/market; reporting still needs cross-version outcome counts and game-cluster awareness.
- `NflPropProbabilityCalibration` already fits a nonnegative-slope logistic correction, evaluates chronological splits, computes proper scores and price returns. Its current report is expressly retrospective/reconstructed; adapt its reusable fit/predict functions rather than treating that report as prospective deployment evidence.
- Frozen history, projection context and availability keys exist for all 2,679 graded captures. Opponent evidence exists for 2,299; depth keys for 1,688; baseline usage keys for 867. Presence is not proof of completeness or validity. Missingness must be explicit, and reason/status values must be respected.
- The capture payload does not freeze the original hand-set confidence score, full score decomposition or recommendation side. Exact historical score-band validation cannot be recovered from mutable current fields. Add these prospectively; do not reconstruct them and label them frozen.
- Freeze model configuration/feature flags as well as source hashes, runtime/feature schema, source observation times and label revisions. Source code hash alone is not complete model identity.
- Existing snapshot immutability is explicit, but the model-level evaluation guard does not include this probability policy. Introduce append-only label revisions and explicit dataset revision selection; never silently overwrite grading evidence.
- Reuse a single eligibility validator for capture/grade/report/training. The existing monitoring checks are narrower than grading checks. Training must enforce the full hash, timing, canonical kickoff, identity, quote and label contract independently.

## Implementation sequence

### 1. Define and audit the prospective dataset

Add a read-only dataset builder around the existing snapshot/evaluation models. Require policy, sport, season/type, schema, supported model/config identity, valid probability/quote ranges, hash integrity, capture/availability before kickoff, canonical UTC kickoff equality, correct player/team/stat linkage and observed labels. Reject invalid records with explicit reason counts. Keep unknown outcomes pending; distinguish missing stats, missing field/team mismatch and not-final games. Never infer zero from an absent player row.

Choose a deterministic capture/quote policy before testing: one eligible record per game/player/market/version; compare candidates on matched outcomes and decision times. Cross-version variants stay paired comparisons or distinct experiments, never independent samples. Retain alternate lines for diagnostics without multiplying outcome weight. Verify label revisions and their availability at each historical fitting cutoff.

Acceptance: receipt totals reconcile; all 106 quarantined records remain excluded; 175 final-game pending records receive reasoned coverage classifications; duplicate outcomes cannot cross folds or inflate weights. Audit captures that were held/excluded by availability rules as well as scored/pass records so selection bias is visible.

### 2. Extend capture and cached administration reporting

Expand the immutable capture schema/version for original confidence, component scores, side/hold reason, predictive spread/dispersion, player role/position, feature availability/missingness and config fingerprint. Preserve old snapshots. Existing feature data can support initial probability calibration; new score fields are required for exact incumbent-score comparison.

Extend existing background-generated monitor reports/admin leaderboard with unique games/outcomes, calendar windows, classes, missing labels, paired market coverage, model identity, reliability intervals and readiness reasons. Do not calculate training/reporting synchronously in web requests.

Acceptance: raw versus unique counts and missing versus future labels are distinct; no automatic recommendation promotion; no provider refresh or paid AI requirement.

### 3. Run simple probability challengers offline

Start with receiving yards and receptions separately. Benchmarks: unchanged raw probability, same-time paired market probability, and training-only market-specific base rate. Challengers: regularized logistic-on-logit calibration and monotone beta calibration. Evaluate unchanged output as a legitimate winner. Consider simple rushing-yards calibration second. Keep touchdown occurrence separate, with offered-price evaluation but no fabricated two-sided benchmark. Defer isotonic until independent coverage and later validation support its flexibility.

Reuse existing fit/predict and proper-score code with explicit provenance. Record coefficients, training window, class counts, preprocessing, feature/model version and dataset hash in an immutable artifact. A CLI/queued job trains; PHP loads a small versioned artifact for deterministic inference. No training in web requests and no automatic daily refit/promotion.

### 4. Learn evidence weights as a separate challenger

Only after baselines are established, test a small regularized logistic model using raw probability, paired market probability, opportunity/role, opponent evidence, availability and sample/missingness features captured before kickoff. Standardize with training-only statistics. Limit features and compare incremental improvement by removing feature groups. Do not include postgame data, observed outcomes, revised future statistics or heuristic-score components as independent corroboration of their own inputs.

Investigate partial pooling within defensible market families, with market-specific effects; do not blindly combine touchdowns, interceptions and continuous yardage markets. Learn shrinkage/regularization using training windows. Retain an explicit no-market comparator so improvements due to market information are visible.

### 5. Validate chronologically, then shadow prospectively

Reserve the latest available weeks as untouched evaluation; tune only inside earlier chronological folds. Group all props/snapshots from a game together, enforce label availability at fit time and evaluate repeated-player dependence. Estimate paired model-minus-market differences with game/week-aware resampling; report limited week coverage rather than treating thousands of rows as thousands of independent games.

The existing retrospective service's 100 train rows/20 games, 20 outcomes of each class and 50 test rows/10 games can serve as minimum feasibility screens, not automatic promotion gates. Require multiple later evaluation windows, useful uncertainty bounds and stable results across markets/sides/role categories. Freeze numerical acceptance margins before opening the final holdout. If the five available weeks cannot support tuning plus an honest holdout, reduce complexity and continue future shadow collection.

Evaluate Brier and log loss against raw and market baselines, calibration slope/intercept, reliability with uncertainty, coverage, and offered-price flat-stake returns with pushes settled at zero. Handle binary probabilities conditional on no push consistently and retain a separate push estimate for EV. Do not optimize only hit rate, short-run ROI or noisy fixed-bin ECE. Evaluate the selected-bet subset as well as all eligible forecasts. Closing prices may be diagnostic only if separately observed; they are not decision-time inputs.

Acceptance: reproducible artifacts and splits, no leakage, matched comparison samples, and a predefined decision documented per market. No automatic approval from a row-count threshold.

### 6. Replace scoring through explicit versioned activation

Publish separate fields for learned hit probability, push probability, offered-price EV, uncertainty/coverage, model version and validation status. Preserve the old heuristic score under an explicit legacy label during compatibility migration; do not silently change `confidence_score` semantics. If a 0–100 display is retained, label it as probability and document conditional-push semantics rather than applying another weighted bonus formula.

Use an approved artifact selector/feature flag scoped by market with a rollback target. Unsupported or unvalidated markets keep explicitly heuristic outputs or withhold learned probability; do not imply inherited approval. Rank eligible offers using documented price value and uncertainty; distinguish a likely winner from a favorable price. Keep identity, freshness, integrity and availability checks as deterministic eligibility rules, not learned permissions.

Acceptance: API/resource/frontend contracts agree, missing artifacts fail safely, no AI numeric authority, cached admin evidence supports activation, and rollback restores the prior scorer without deleting snapshots or labels.

## Required implementation verification

Focused tests: invalid hash/timing/UTC kickoff; duplicate versions; push and missing actuals; label corrections and delayed availability; missing/single-sided prices; feature/config identity; training-only transformations; game-grouped chronological splits; no-edge/held capture coverage; deterministic artifact predictions; unapproved-artifact rejection; API probability/legacy-score labels; rollout and rollback. Reconcile against aggregate production audit before any approval. This document-only task does not run a training experiment or modify production.

## Research informing this design

- Scikit-learn probability calibration: https://sklearn.org/stable/modules/calibration.html
- Kull et al., beta calibration: https://proceedings.mlr.press/v54/kull17a.html
- Grouped and temporal validation: https://scikit-learn.org/stable/modules/cross_validation.html
- Gelman et al., partial pooling: https://arxiv.org/abs/0907.2478

These sources motivate candidate methods, not claims that a method already improves PickSports results.
