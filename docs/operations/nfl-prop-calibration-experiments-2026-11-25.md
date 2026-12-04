# Prospective NFL prop calibration: initial implementation and results

Executed November 25, 2026, 8:55 p.m. Central. This implements the dataset-validation and initial receiving-experiment phases of [the learned-signal plan](nfl-prop-learned-signal-plan-2026-11-25.md). Published scoring is unchanged. No fitted artifact is approved or connected to recommendation inference.

## Dataset validation

`NflPropProspectiveDataset` reads existing production snapshots, canonical events, evaluations and player stats. It checks frozen hashes, pregame/quote timing, canonical kickoff equality, probabilities, player/team/stat identity, model/code identity on labels and label availability. Ambiguous labels and current-stat disagreements are excluded, not repaired. It never creates evaluations, infers missing zeroes, refreshes providers or invokes AI.

Result: 3,158 captures reconcile to 106 fingerprint-version exclusions, 2,679 eligible labeled records and 373 pending captures. The prior audit's 43 cross-version repeated outcomes remain separate candidate comparisons, never pooled as independent training rows. There were no additional label/stat disagreements or available-but-ungraded actuals in this extraction.

### Why 175 completed-game captures remain ungraded

| Market | No matching player-game stat row | Stat row exists, market actual/participation unavailable | Total |
| --- | ---: | ---: | ---: |
| Receiving yards | 34 | 24 | 58 |
| Receptions | 33 | 23 | 56 |
| Rushing yards | 3 | 20 | 23 |
| Rushing attempts | 2 | 3 | 5 |
| Anytime TD | 12 | 21 | 33 |
| Total | 84 | 91 | 175 |

These are capture counts, not unique players. The remaining 198 pending captures belong to games not final. For numeric markets, the second category means the required stat field is absent/non-numeric. For anytime TD, the existing deployed grader also requires participation evidence and usable touchdown counts for recorded activity. An absent category does not prove zero, and no missing player row proves a DNP. No row was force-graded.

This establishes the immediate reason the grader cannot proceed. It does not establish whether each underlying absence is a provider omission, inactive player, incomplete box score or identity mismatch. That next investigation needs official participation/source-box-score provenance and a separately reviewed repair path; speculative zero filling would corrupt this dataset.

## Experiment design actually run

- Evaluated new read-only classes alongside the deployed application; did not replace deployed classes or deploy a scoring change.
- Kept each code-version/market cohort separate. Rejected duplicate outcomes within a cohort and any game overlap between training and test.
- Reserved all observations from each cohort's latest observed NFL week. This is not a claim that the cohort covers a complete slate that week.
- Trained only on earlier kickoffs whose labels were available before the earliest held-out kickoff.
- Used fixed ridge strength 1 toward the identity map for logistic-on-logit and monotone beta calibration. No tuning against holdout results.
- Compared unchanged raw probability, paired stored market probability, training-only base rate and both calibrators on identical paired-price test rows.
- The minimum feasibility screens are 100 training records, 20 training games and 20 observations of each class; a usable holdout needs 50 records and 10 games. These screens do not constitute promotion approval.
- Price metrics use fixed 5% estimated-EV and 3-percentage-point price-edge thresholds. Returned price results are explicitly non-push; pushes are excluded from binary fit/scoring, not silently recorded as losses. Neither audited receiving holdout contains pushes.
- Game-cluster Brier-difference intervals require at least two test games. This run correctly reports no interval for the one-game holdout.

## Results

Only code cohort `6d0c8b330a75f7df362d5835dfb7b377733e5b33706f4f1fbfb1886005b3111a` has enough earlier training evidence. Its reserved Week 10 test slice contains 12 records from **one game per market**. Both results therefore have status `insufficient_holdout`.

| Market | Training records / games | Test records / games | Raw Brier | Market Brier | Logistic Brier | Beta Brier |
| --- | --- | --- | ---: | ---: | ---: | ---: |
| Receiving yards | 330 / 30 | 12 / 1 | 0.26633 | 0.25355 | 0.24919 | 0.25001 |
| Receptions | 328 / 30 | 12 / 1 | 0.24005 | 0.24073 | 0.24212 | 0.24047 |

Lower Brier is better. Receiving-yards calibration improves this small slice, but the simple training base rate is also better (0.24857). For receptions, neither calibrator improves the raw forecast. These results establish neither a superior model nor a profitable strategy. Log loss, coefficients and fixed-threshold price diagnostics are retained in the aggregate receipt, not selected as promotion evidence.

Other cohorts fail the training screen. In particular, the latest `053a082e…` cohort has 138 receiving records per market but only one observed graded week, all reserved for testing. No older code predictions are silently substituted to manufacture a training sample.

## Repeatable tooling

Verify the configured database/environment before running the audit. The audit is read-only; the optional dataset file is deidentified but remains private working material and should not be committed. It is created exclusively with private permissions and cannot overwrite an existing file.

```sh
bash scripts/php85.sh artisan nfl:audit-prospective-props --season=2026 --output=/tmp/nfl-prop-audit.json --dataset-output=/tmp/nfl-prop-private-dataset.json
bash scripts/php85.sh artisan nfl:calibrate-prospective-props /tmp/nfl-prop-private-dataset.json --output=/tmp/nfl-prop-calibration-report.json
```

Without `--dataset-output`, the audit only emits aggregates. The experiment command reads a validated local file and does not query the database. Reports carry a stable dataset fingerprint based on schema/season/rows, excluding the changing query timestamp. Coefficients are marked `approved=false`; no application scorer consumes them.

The production run returned aggregate output only; player-level rows stayed in application memory. Receipt: `outputs/nfl-prop-calibration-experiments-2026-11-25.json`, command `comm-a35081bc-6313-4e02-96d1-9dca282556e3`. The actual command ID in the receipt is authoritative.

## Verification and next gate

Focused validation passed: 17 tests / 74 assertions, covering new dataset/calibrator behavior and existing capture/calibration regressions. Tests cover changed hash/canonical kickoff, future quote information, invalid probabilities, missing row versus missing field versus genuine zero, changed current stats, delayed labels, held-out outcomes, game leakage, duplicate outcomes, code separation and single-sided quote coverage. Changed PHP files pass Pint.

Next: preserve missing outcomes pending, investigate their source participation/box-score coverage, capture the incumbent score/config fingerprints prospectively, and accumulate independent later games for the same candidate identity. Do not promote from these one-game results or infer that the shadow v5 experiment validates published v4 scoring. Multi-input evidence learning, cached admin display changes and production artifact activation remain later phases of the plan.
