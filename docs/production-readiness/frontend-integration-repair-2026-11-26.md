# Frontend/API integration repair — November 26, 2026

## Outcome and scope

The six assigned current integration files reproduced the frozen full-suite's 13 failures: 97 passed, 13 failed, 2,229 assertions, 5.34 seconds. These were fixtures that lacked the newly required MLB schedule/capture evidence or expected the former naive timestamp representation. The repair changes test fixtures and one obsolete CFB source-text assertion; it does not weaken runtime admission, qualify ordinary factories automatically, rewrite historical rows, or call providers.

The final seven-file PHP replay passed **115 tests / 2,434 assertions in 5.70 seconds**. The compiled game-prediction frontend file passed **17 tests** including the new rendered sign/zero/missing controls. The complete frontend regression glob then passed **496 tests in 5.06 seconds**. Exact-path Pint passed for the seven PHP files; scoped Prettier formatted the frontend test. The original and intermediate failures remain recorded in the verification receipt. This is scoped integration evidence, not a green whole-application suite or production certification.

## Corrections

| Owned contract | Fixture/verification correction |
| --- | --- |
| Selected prediction source across seven sports | MLB source is explicitly observed through the real synthetic producer helper. Immutable canonical input gets matching timing policy, source/context observation, event/game binding, pregame cutoff and capture at creation. Legacy/draft/published/no-fallback assertions remain. |
| Canonical Vue dashboard and admin export | Shared fixture creates coherent date/time from one future instant; MLB input receives qualified metadata at creation. Existing spread, probability, colors, live state, export and ordering assertions remain. |
| Dashboard versus API board across midnight and DST | MLB source and pregame input are created under an earlier explicit synthetic clock; the original later query clock is restored. Pagination, all seven sports, both source modes and all three boundary dates remain covered. Date-equivalent raw database representations remain covered. |
| Completed doubleheader chronology | MLB games use the explicit declared-timezone synthetic source factory state. Before-start selection, excluded target, ordering, pagination total and query-budget assertions remain. Unknown ordinary factories are not globally upgraded. |
| Projected and confirmed pitchers | Projection fixture is bound to its observed schedule. Forecasts are recorded while scheduled, with both `known_before_game_start` rows asserted; clock then advances beyond kickoff for actual confirmation. Contradictory current projected identity is staged after confirmation so the test exercises response precedence without accidentally creating a newer, different forecast. Original pitcher identity, source, confidence, candidate and grade assertions remain. |
| Dashboard clock | Explicit Chicago 18:10 source is asserted as its actual UTC ISO instant, `2026-08-10T23:10:00+00:00`, replacing the old timezone-free string expectation. |
| CFB spread semantics | Removed the obsolete literal implementation-expression check from the PHP wiring test. Actual compiled `PredictionSummaryCard` renders home-margin +11.7 as home handicap -11.7/home favored, -3.1 as +3.1/away favored, zero as PK/pick'em, and missing as unavailable without a fabricated zero. Existing backend and frontend adapter wiring checks remain. |

The first combined after-run had 114 passes and one pitcher-fixture failure. `confirmGame()` records any current projected pitcher before grading: the fixture's deliberately contradictory projection therefore became the newest forecast. The final fixture separates that current-display precedence setup from the genuine pregame forecast history. No forecast service behavior was changed.

## Evidence boundaries

See `frontend-integration-repair-verification-2026-11-26.json` for exact local logs and hashes, and `frontend-integration-repair-coverage-2026-11-26.csv` for reviewed source hashes and explicit full-file versus targeted scope. The parent's 6,897-pass/58-failure frozen whole-suite result predates these changes and remains separate. No new native-engine, real provider, browser or whole-app result is claimed here. Existing unknown-source admission and independent-market safeguards remain enabled.

A source-only follow-up was reported to the parent: `MLB/StartingPitcherForecast` protects immutable fields through an update event, which does not itself protect quiet mutation entry points. This repair does not claim to close that separate model boundary; the owning peer is reviewing it independently.
