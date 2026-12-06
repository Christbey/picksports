> Historical cleanup-branch review. Current reconciliation and preserved upstream behavior are documented in [production reconciliation](production-reconciliation-2026-12-06.md). Earlier test counts do not certify this candidate.

# Next-sport source evidence: NBA

Source inspection: December 5, 2026. This is a local consumer/dependency review,
not production coverage, deployment, calibration approval or a switch activation.
No production requests, provider calls, generation jobs or training were run.

## Selection and contract

NBA has two isolated direct readers suitable for the next migration:
`nba:backtest-spreads` and `nba:backtest-totals`. Their starting implementation
reads mutable `NBA\Prediction` rows and current game odds/scores, and recomputes
model output by default unless `--stored` is supplied. Native reporting must
use verified persisted native output, current official evaluations and frozen
market evidence rather than recomputing against later inputs. Explicit legacy
analysis remains a distinct historical product.

WCBB's `ComparePregamePredictionsCommand` already pairs observed pregame legacy
snapshots with admitted native inputs as an explicit comparison experiment.
Changing that command into a selected-source-only report would erase its intended
paired cohort. CBB additionally has live and tournament dependencies. Source
reference counts alone therefore do not establish a better next migration.

## Consumer disposition

| Consumer | Source evidence and disposition |
| --- | --- |
| NBA spread/total backtests | The migration changes these starting legacy-only readers to selected-source reporting. Native admission, stored output, current evaluation and frozen quote semantics need focused tests; legacy recomputation remains explicit compatibility behavior. |
| `AnalyzeDailyPredictionsWithAiCommand` | Starting command selects legacy NBA rows unless shared reviews independently own NBA. Canonical source selection must prevent legacy query/provider admission without automatically enabling paid native review; mixed requests must continue unaffected sports and expose partial results. |
| `DashboardPayloadInspector::predictionDiagnostics` | Starting NBA diagnostics count legacy tables. Selected native diagnostics must retain source metadata, distinguish empty from unavailable, and never substitute legacy counts after a native miss. |
| `NbaCanonicalCutoverReadinessService` | Starting wrapper delegates to generic event-level evaluation presence. Selected-forecast/current-result/current-scoring evidence is required in addition to existing release, season, coverage and safety gates. |
| `NbaGameContextLayerService` | Intentional legacy adapter. Its app callers are legacy branches of `PredictionNarrativeService`; `forNba`, `forSport`, `inputHashForNba` and `inputHashForSport` return canonical narrative handling immediately for a native model. Its historical similar-spot query is not a fallback from native narrative generation. |
| `PredictionNarrativeService` and sync jobs | Native narrative rendering already has its own boundary and revision identity. Preserve deterministic native betting language and queued old legacy IDs; do not pass a native model into the typed legacy context layer. |
| `SportPredictionReader`, dashboard, live scoreboard, card exports | Existing canonical/legacy selection boundaries. `PlayerPropCardExportController` uses explicit canonical branches for dates, games and exports. Keep legacy branches for legacy mode and verify affected native contracts separately. |
| `ExportTrainingDataCommand`, `ReportTrainingReadinessCommand`, `TrustedSnapshotDataset` | Explicit frozen legacy snapshot/model-run training cohort with provenance/target rules, not selected public forecast performance. Preserve identities and scientific lineage. Public reader cutover does not convert this corpus into native training evidence. |
| `ExportSnapshotDatasetCommand`, `HistoricalSnapshotQueryService` | Explicit read-only `nba_snapshot` connection and named snapshot CSV workflow. Calibration/residual training consumes those separately selected datasets; retain them rather than silently changing the scientific sample. |
| `sports:report-epa-blend-calibration nba` | Intentional legacy true-EPA metadata experiment. Its sample is graded legacy rows and stored `actual_*`/`winner_correct`, not native evaluations or necessarily proven pregame snapshots. Label its source explicitly; no matching frozen native EPA-application contract was found in the inspected NBA release definition. |
| Generation, grading, finalization, canonical import and bet identity maps | Retained legacy writer/grade/correction/historical identity support. Active generation uses the existing writer-retirement guard; old references and outstanding grades do not disappear when readers migrate. |

This register distinguishes source branches; it is not proof that no old binary,
queued payload, external integration or operator depends on legacy storage.

## Verification required for this migration

- Native spread and total quote signs, latest official evaluation/scoring version,
  score correction before and after result recording, source and season filters,
  missing/unsafe/imported input exclusion, and no mutable-odds/legacy fallback.
- No native recomputation, even when legacy `--stored` is omitted; explicit legacy
  stored/recompute behavior remains compatible.
- Shared report extraction retains WNBA source behavior and readiness tests.
- NBA admin diagnostic date/count/timestamp selection, zero native coverage with
  legacy rows present, and query-failure unavailability without exception leakage.
- NBA daily AI canonical refusal and shared ownership handoff, with mixed/all
  sports continuing unaffected work and retaining explicit partial status.
- EPA source labels with canonical reads on/off and an empty cohort, while
  existing group arithmetic and season filters remain unchanged.

Local tests establish these source contracts, not deployed coverage. Before
retiring active legacy writers, obtain current authorized production evidence for
the candidate, reader/pipeline switches, releases, native publication/current
evaluation coverage, queued work, worker drain and reversible rollout. Do not
convert missing native frozen quotes into market evidence from mutable game odds.

## Retained EPA experiment

```bash
php artisan sports:report-epa-blend-calibration nba --season=2027
```

This command deliberately retains its graded legacy table cohort. Its help and
output now identify the source as legacy stored predictions and grades, including
when the cohort is empty or canonical reads are enabled. The true-EPA split comes
from legacy `model_metadata`; no native EPA-application evidence is invented.
Season filters, stored grade arithmetic, group membership and observational delta
formulas are unchanged. This report is neither the selected native forecast's
performance record nor proof of calibrated betting probabilities.

The existing NFL test plus NBA canonical-reader on/off and empty-scope controls
passed four tests / 21 assertions in an explicit in-memory SQLite testing
environment. PHP formatting and whitespace checks passed. An initial red run
reproduced three missing-source-label failures. A test-only output matcher issue
was corrected by reading back the complete Artisan output; no application
arithmetic was changed.

## Focused integration review

Read-only review of the shared `CanonicalPredictionReportSource`, NBA backtest
commands, NBA/WNBA readiness wrappers and generic AI/admin extensions found no
actionable source regression in the reviewed implementation. Native reports
resolve no legacy generator, use stored native outputs, admit only frozen market
quotes and current official result/scoring evidence, and retain canonical misses
without fallback. The WNBA wrapper preserves its report and readiness semantics
through the shared implementation. Mixed-sport daily AI requests continue
unaffected work with an explicit nonzero partial result. Final integrated test
counts are recorded by the coordinating cleanup report; this source review does
not independently certify production or whole-application acceptance.
