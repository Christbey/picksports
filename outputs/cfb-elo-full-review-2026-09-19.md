# College football Elo and prediction audit — September 19, 2026

This review uses repository code and production records, not outside betting picks. Scope: college football (CFB), not college basketball. Evidence: 1,102 completed games and 1,486 Elo history records across 2025–2026, 75 latest Week 3 canonical predictions (72 under release 1.3.0), and two isolated database reproductions. Production was sampled around 10:53–10:55 AM Central; later live games are outside the sample.

## Main conclusion

There are confirmed data and calculation defects. The immediate need is a trustworthy, complete rating history—not simply more features or a larger K-factor. The current spread engine also uses FPI as its primary baseline when available; it is not primarily an Elo model.

## Confirmed findings, in repair order

### 1. Entire conference omitted from FBS rating coverage — high priority

Production stores 14 teams with `division = Sun Belt Conference`. The FBS resolver recognizes FBS subdivision labels but not this conference label. All 14 have Elo 1500 and no Elo history in either audited season. These teams appeared in 28 completed 2026 games; those games cannot update Elo because both teams must pass the FBS check.

Affected stored teams: South Alabama, James Madison, Marshall, Georgia Southern, Old Dominion, Louisiana, Coastal Carolina, App State, Arkansas State, Georgia State, Louisiana Tech, UL Monroe, Southern Miss, Troy. Historical affiliations must be resolved by season; current membership must not simply be copied backward.

This also affects FPI import and team-metric calculation: both filter through the same FBS resolver. The prior report of 124 imported ratings was a successful job count, not proof of complete FBS coverage.

Code: [CFB Elo eligibility](/Users/bey/Herd/github/picksports/app/Actions/CFB/CalculateElo.php:80), [affiliation resolver](/Users/bey/Herd/github/picksports/app/Support/CfbSeasonAffiliationResolver.php:49), [FPI filter](/Users/bey/Herd/github/picksports/app/Console/Commands/CFB/ImportFpiRatingsCommand.php:41), [team metadata hierarchy](/Users/bey/Herd/github/picksports/app/Actions/ESPN/AbstractSyncTeams.php:100).

Fix: separate subdivision, conference, and conference division; resolve the full provider hierarchy and season-specific membership; alert when known teams fall out of coverage; then backfill ratings and metrics for those teams and affected opponents.

### 2. Batch Elo can reuse stale team ratings — reproduced high-priority defect

The command eagerly loads every game's home/away teams before processing. A team appearing in the home and away relation has separate in-memory model instances. Updating one does not refresh the other. A later game can therefore start from an outdated rating when the team changes venue role.

Isolated reproduction: a team starts at 1500 and finishes game one at 1519. Its second game's stored rating/change imply a starting rating of 1500.4, not 1519 (the 0.4 reflects rounding).

Production: **847 of 1,193 within-season 2025 transitions differ by more than one Elo point** from the previous game's ending rating. Largest gap: 116.4. This is consistent with the reproduced defect; the historical job logs were not used to establish an exclusive cause. The 52 comparable 2026 within-season transitions have no gap over one point, but inherit the prior baseline.

Code: [batch loading](/Users/bey/Herd/github/picksports/app/Console/Commands/Sports/AbstractCalculateEloCommand.php:154), [reading mutable team ratings](/Users/bey/Herd/github/picksports/app/Actions/Sports/AbstractEloCalculator.php:178).

Fix: use one authoritative per-team state throughout a chronological replay, or refresh and lock team records for each update. Verify venue alternation, batches versus one-game updates, and deterministic replay. Rebuild affected history in a separate version before replacing current ratings.

### 3. Configured offseason regression was not applied — high priority

Configuration specifies 30% regression toward 1500. The scheduler runs `cfb:calculate-elo --season=...` without `--regress`. Regression only happens when explicitly requested and is skipped if any target-season history exists.

For 117 teams with a prior-season ending rating and a first 2026 update, every inferred first-game starting rating is within one point of the **unregressed** prior ending rating. For 113, it differs by more than the rounding tolerance from the configured regressed baseline. Four are too close to 1500 to distinguish the two cases.

Example: Stanford ends the prior season at 1355; its inferred 2026 starting rating is 1355.4. The configured regressed baseline would be 1398.

Code: [optional regression](/Users/bey/Herd/github/picksports/app/Console/Commands/Sports/AbstractCalculateEloCommand.php:140), [CFB schedule](/Users/bey/Herd/github/picksports/routes/console.php:1225).

Fix: explicit, versioned season initialization for each team, applied exactly once from the preceding season. Do not run regression against already-updated current ratings; replay from the proper boundary. Do not use the existing global `--reset` as a repair shortcut—it resets all teams and truncates all Elo history even with a season filter.

### 4. Partial updates and corrected results are not safely handled

Team ratings and both history rows are written without an enclosing transaction or row locks. The duplicate check treats either team's history row as proof the whole game is complete. A second isolated test confirms a one-sided history row causes a silent skip. No partial pairs were found in the production sample; this is a reproduced failure mode, not a claim of existing partial corruption.

A corrected final score is also skipped once game history exists. Late-arriving earlier games are applied to current ratings rather than replaying the affected sequence. There is no stored result fingerprint to invalidate dependent updates.

Code: [writes and duplicate check](/Users/bey/Herd/github/picksports/app/Actions/Sports/AbstractEloCalculator.php:204).

Fix: atomic updates, concurrency protection, a complete-pair integrity check, result versions, and chronological replay for corrections/backfills.

### 5. Current forecasts use a different rating path than the legacy engine

Of 72 sampled release-1.3.0 forecasts, 41 use `fpi_points` and 31 use `elo_scoring`. All 16 qualifying spreads in the morning review use the FPI path. Fallback output is not automatically eligible.

FPI path:

`margin = 0.90 × (home FPI − away FPI + home-field points + context adjustments)`

Home-field points are 55 / 25 = 2.2, or zero at a neutral site. Context includes sample-shrunk recent form and turnovers, travel/rest fatigue, and injury adjustments. The baseline is not a blend of local Elo and FPI.

Examples from production diagnostics:

| Game | Pure Elo-derived home margin | FPI baseline home margin | Final model home margin |
|---|---:|---:|---:|
| Buffalo at Penn State | 11.72 | 33.1 | 31.0 |
| Tulane at Kansas State | 2.84 | 13.9 | 14.0 |
| UTSA at Texas | 10.44 | 36.0 | 32.6 |

This large disagreement needs measurement after Elo is repaired. It does not prove that blending in the current Elo would improve forecasts.

The legacy `GeneratePrediction` contains returning-production, talent/recruiting, portal, coaching, WEPA, and matchup components. The active canonical input/calculation path does not directly carry and apply all those features. External FPI may implicitly capture some of them; that is not equivalent to explicit, auditable local inputs.

Code: [active baseline](/Users/bey/Herd/github/picksports/app/Services/CFB/Predictions/CfbCalculator.php:71), [canonical inputs](/Users/bey/Herd/github/picksports/app/Services/Predictions/Football/FootballInputSnapshotBuilder.php:16), [legacy preseason layer](/Users/bey/Herd/github/picksports/app/Actions/CFB/GeneratePrediction.php:372).

### 6. Elo provenance and point scales need alignment

Canonical snapshots read the mutable `team.elo_rating` directly. They do not identify the specific Elo history row, Elo model version, season initialization, or latest included result. The older prediction action has a separate point-in-time lookup and early-season prior regression, so passing those legacy tests does not establish canonical parity.

Canonical conversion uses 25 Elo points per score point (0.04 score points/Elo), while the legacy/consensus metric path uses 0.08. Different calibrated models can use different conversions, but these paths must not be treated as interchangeable or combined without unit/version tracking.

The history stores integer ending ratings and one-decimal changes. Reconstructing a starting rating as ending minus change introduces up to half a point of error. Store the actual before/after rating and applied delta explicitly.

### 7. Eligibility checks do not validate betting accuracy

The early-season exception validates sample/provenance/availability conditions. It does not establish a calibrated probability of covering. The spread assessment correctly leaves cover probability null. The calculator's moneyline probability is a logistic transform of projected margin; its confidence is not ATS confidence.

Before relying on thresholds, run chronological out-of-sample evaluation using information available before kickoff: margin bias/MAE, win-probability calibration, ATS performance at stored lines, closing-line value, and results split by early season, favorite size, conference, and home/away/neutral site. Preserve the user's closing-line convention: last stored pregame quote before kickoff. Do not label retrospectively rebuilt features as live historical evidence.

## Current Elo formula and design limitations

- Initial rating: 1500.
- Expected home win: `1 / (1 + 10^((away Elo − home Elo − HFA)/400))`.
- Home advantage: 55 Elo; neutral sites: zero.
- Base K: 20; regular weeks 1–4 multiply by 1.2; postseason multiplies by 1.5.
- Margin multiplier: `min(2.5, 1 + 0.25 × ln(abs(score margin) + 1))`.
- Update: `K × (actual win − expected win)`, rounded to one decimal; ending rating rounded to integer.
- Opponent strength is already represented in expected win probability. CFB has no extra favorite-strength correction for the margin multiplier. Test for rating inflation rather than adding an arbitrary SOS penalty.
- Week zero receives no early-week multiplier. All postseason games receive the same multiplier, including bowls. These are modeling choices requiring validation.
- FBS–FCS games are intentionally ignored by Elo. Even after the classification bug is fixed, a meaningful FCS upset is therefore excluded. Consider a separately validated cross-subdivision model rather than treating all FCS opponents as average FBS teams.
- Final games with missing/tied scores are not explicitly rejected by the shared update logic; tied scores would assign the away team a win. College football's normal no-tie outcome does not excuse accepting invalid final data.

## Coverage and health checks

Under the system's current FBS classification: 2025 has 658 eligible games with two history rows each. 2026 has 87 eligible completed games, 85 with full pairs and two without: Miami–Wake Forest and Houston–Texas Tech. Inspect their completion/import time relative to the daily Elo job before attributing those two to a permanent omission.

Current team Elo matches the latest recorded Elo for every team with audited history. That is good consistency at the endpoint; it does not repair broken intermediate history.

Only five injury records appear across the 72 sampled 1.3.0 input snapshots. Availability adjustments are nonzero in two games. This is a coverage signal worth investigating, not evidence that the remaining teams are fully healthy.

## Recommended delivery order and acceptance criteria

1. Repair and verify season-aware FBS classification and separate affiliation reads from writes. Every expected team must have a known classification; unexplained exclusions must fail coverage checks.
2. Implement deterministic, atomic, versioned Elo updates and season initialization. Batch and incremental results must agree; every game's starting rating must equal the previous ending rating; reruns must not change results.
3. Rebuild 2025 and 2026 in an isolated candidate dataset, including newly restored team coverage. Compare stored versus rebuilt ratings and downstream predictions before activation. Preserve historical forecasts and observed quotes.
4. Add explicit Elo provenance to canonical snapshots and record which local features actually enter each prediction. Measure FPI-only, corrected-Elo-only, and a validated blend separately.
5. Evaluate additional preseason, matchup, weather, availability, and travel features using chronological holdouts. Require improvements in out-of-sample performance, not merely more populated columns.
6. Reassess the betting card after a validated model release; do not translate model-rule eligibility into a claim of profitable or calibrated betting value.

## Verification and audit side effect

Two isolated tests reproduced the stale batch rating and partial-history skip defects. They intentionally fail assertions of the desired behavior. SQLite initially lacked the production game/date history columns because their migration is MySQL-only; the diagnostic fixture added those columns before testing. No application code was changed or deployed during this review.

The initial audit called `isFbs()` with partially selected team records. That method unexpectedly persists affiliations and wrote incomplete affiliation fields. A follow-up command immediately reran the resolver on full team records for both seasons, rebuilding those rows from the configured source fields/overrides. It returned 123 FBS teams for 2025 and 124 for 2026; the original metadata-classification defect remains. This incident reinforces the need for a read-only resolver and explicit affiliation synchronization.

Artifacts: [production evidence](/Users/bey/Herd/github/picksports/outputs/cfb-elo-production-audit-2026-09-19.json), [reproduction results](/Users/bey/Herd/github/picksports/outputs/cfb-elo-repro-results-2026-09-19.txt), [diagnostic tests](/Users/bey/Herd/github/picksports/outputs/CfbEloAuditTest.php).
