# Support grading and status review — November 26, 2026

The complete six-file support review found two reproducible defects. Both are repaired locally after the 6,120-file integration capture; that frozen run does not include these changes.

## Recommendation admission and stakes

`BettingRecommendationGrader` accepted nonfinite numeric values into a playable grade. A moneyline with grade `Pass` could also retain a positive Kelly-derived stake. Desired controls produced eight semantic failures and one finite-positive pass, with 19 assertions.

The grader now checks numeric recommendation fields before grading, replaces invalid direct numeric values with explicit nulls, adds `invalid_numeric_inputs`, and returns `Pass` with zero stake. Numeric strings remain supported; finite zero lines remain unchanged. Every passing recommendation has zero `bet_units`, including finite positive-Kelly moneylines. Nine controls passed with 49 assertions at 128 MiB, including serialization and a preserved qualified finite spread.

The two shared sports action callers were read completely. This repair does not certify all quote identity, missing-price fallbacks, stale timestamps, probability calibration, model approval or bookmaker matching in those callers. A playable legacy heuristic grade is not a stored approval or a calibrated betting probability. Malformed nested recommendation metadata and invalid configuration are separate contracts; this numeric guard covers direct fields consumed by the grader and direct nonfinite float values.

## Injury status classification

`InjuryImpactScorer` did not recognize the explicit phrase `Injured Reserve`, although the NFL historical prediction implementation already recognizes that internal label. Conversely, its substring `ir` matched unrelated strings such as `First evaluation` and `Required review`. Five initial controls produced four semantic failures and the existing `IR` positive pass.

The out bucket now matches complete status tokens, including `injured reserve` with whitespace/hyphen/underscore separators. Other status labels and configured injury penalties remain unchanged. An additional `Without restrictions` negative control protects against the analogous `out` substring collision. The six status controls, nine grading controls and existing preload cases passed together: **20 tests / 115 assertions**, 128 MiB, 2.40 seconds elapsed. This is a current scoped overlay on the documented private base, not a fresh full application result.

Status recognition is not source freshness or observed injury provenance. This scorer still uses a game-ID lookback and default-connection/schema queries for EPA weighting, coalesces some missing box-score inputs, and caches rows/configuration within the instance. Date/season/opponent/source scope, selected connections, malformed configuration and long-lived instance reuse require separate acceptance. The existing comment describing mirrored calculation logic does not establish statistical calibration.

## Source-only dispositions

`NflGameStart` preserves exact imported-clock missingness evidence and delegates stored UTC reads; no missing source instant is inferred. `CfbSeasonAffiliationResolver` distinguishes historical provider evidence from current snapshots/config overrides; named-connection ownership and year-boundary behavior remain separate review concerns. `CbbNcaaTournamentResolver` preserves existing metadata on incomplete payloads; numeric seed/ID coercion and correction/removal authority are not newly certified. `NflReasonCodeCatalog` supplies labels/heuristic metadata, not approval-rule aliases or independent performance evidence.

The SHA-bound [coverage](support-grading-status-breadth-2026-11-26-coverage.csv) distinguishes complete source reads from targeted tests. The raw receipts retain their original labels; the combined injury after receipt inherited the word “before” in its purpose text, but its distinct filename, passing result and after-overlay hash identify the actual stage. No provider, customer message, production data, model training or deployment was used.
