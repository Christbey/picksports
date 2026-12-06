> Historical cleanup-branch review. Current reconciliation and preserved upstream behavior are documented in [production reconciliation](production-reconciliation-2026-12-06.md). Earlier test counts do not certify this candidate.

# Third-sport source evidence: CBB

Source inspection: December 6, 2026. This records local implementation and
consumer boundaries, not deployed reader switches, native data coverage,
scientific approval or production cutover. No production request, provider call,
training, generation job or configuration mutation was performed for this review.

## Why CBB follows WNBA and NBA

CBB pregame spread and total backtests were direct legacy prediction readers and
could recompute old games with the current legacy calculator. They are concrete
selected-source migration targets, unlike WCBB's intentionally paired legacy/
native pregame comparison. CBB's live replays and tournament simulation products
have different evidence and calculation contracts; they must not be presented as
native pregame performance merely because the public forecast reader changes.

## Reviewed consumer dispositions

| Consumer | Source contract and disposition |
| --- | --- |
| `cbb:backtest-spreads`, `cbb:backtest-totals` | Migrated through shared `CanonicalPredictionReportSource`. Selected/native mode uses verified persisted native outputs, current official evaluations and frozen quotes. Explicit legacy stored/current-preview modes preserve their prior formulas and cohorts. |
| `CbbCanonicalCutoverReadinessService` | Adds the shared selected-current-evaluation requirement to the existing release/season/effective-date/final-status cohort. An unrelated, outdated or wrong-scoring receipt cannot establish current evaluation coverage. |
| `cbb:audit-prediction-inputs` | Forecast presence now uses a batched `SportPredictionReader` query restricted to the audited games, with explicit canonical/legacy source. It no longer eager-loads the legacy prediction relation in canonical mode. Current odds, metrics, injuries and play completeness remain descriptive mutable input observations. |
| `sports:ai-daily-predictions`, administrative payload diagnostics | Shared source-boundary extensions are recorded in the migration guide and coordinating cleanup record. Native misses must not borrow legacy analyses/counts; review activation remains independently gated. |
| `cbb:backtest-live-predictions` | Retained historical legacy prediction-row live-field audit. Output now explicitly identifies `cbb_predictions` and says it does not inspect source-selected live snapshots. An empty legacy cohort no longer claims that no retained native snapshots exist. |
| `cbb:backtest-live-from-plays` | Retained counterfactual replay of historical `cbb_plays` with legacy pregame baselines through `UpdateLivePrediction::previewState`. It does not read native historical live-snapshot observations or persist the replay. Help/output now identify that source and counterfactual meaning. |
| `LivePredictionFreshnessCheck`, `LivePredictionStore`, live ingest actions | Existing source-aware production live paths are separate from those historical reports. Forecast presence already branches through the selected canonical query; live state uses its snapshot store. Preserve source linkage, clocks/periods and observation semantics. |
| `GenerateTournamentForecast`, tournament tuning/outlook/bracket commands | Separate tournament simulation products based on team metrics, membership and tournament structures. `cbb:calibrate-tournament-forecast --save` can persist tuning parameters and is not invoked by this cleanup. A single-game source switch does not migrate or scientifically validate this product. |
| `sports:report-epa-blend-calibration cbb` | Existing explicitly labeled historical legacy stored-prediction/grade experiment. It retains original filters/arithmetic; it is not selected native performance or calibrated betting probability evidence. |
| Legacy generators, graders, historical reconstruction, finalization, imports and bet identity resolvers | Retained compatibility/history boundaries. Canonical public reads do not erase historical IDs, old grade/correction obligations, imports or outstanding queued work. |
| API reader, dashboard, live scoreboard, narratives, alerts and recommendation adapters | Existing selected-source/shared boundaries retain their own permission, missing-data, exact-revision approval and freshness contracts. A direct legacy import alone does not prove a native bypass. |

## Selected forecast input audit

The command's route-independent invocation remains:

```bash
php artisan cbb:audit-prediction-inputs --season=2027 --date=2026-12-06 --show-ok
php artisan cbb:audit-prediction-inputs --game='<stored-game-id>'
```

Existing game/date/season selection, placeholder exclusions, odds-age threshold,
metric/injury/play checks and flag names are preserved. `missing_prediction_row`
now means that the selected source has no eligible forecast for the audited
game, rather than that the legacy relationship is null. Canonical misses and
unsafe inputs remain missing even when a legacy row exists. Legacy mode retains
its legacy presence semantics. The command reports `Prediction source` without
serializing forecast values or changing any approval.

A selected-query exception returns nonzero with an explicit incomplete-audit
message. It does not export the underlying exception, fall back to legacy, or
label unavailable coverage as a successful missing-data finding. No matched games
retains the existing no-data result. This is a current input audit, not a replay
of frozen prediction-time evidence or proof that a forecast is scientifically
qualified.

## Scope and verification

Six focused audit/label tests passed with 29 assertions in an explicitly selected
in-memory SQLite testing environment. Cases cover canonical-only presence with
no legacy query, unsafe/missing native coverage despite legacy records, configured
legacy behavior, selected-query failure and legacy live/counterfactual labels.
PHP formatting, local documentation targets and whitespace checks passed.

Read-only independent review of the CBB pregame command changes and readiness
wrapper found no actionable source regression: native mode resolves no legacy
calculator and never calls historical preview; immutable result/scoring admission
and frozen-only quotes come from the existing shared report source; CBB-specific
edge thresholds, summary buckets, school labels and spread/total formulas retain
their original semantics. The shared source was not broadened by this CBB pass.
These are scoped source/test findings, not an exhaustive independent application
review or production acceptance.

The current CBB snapshot builder does not freeze pregame market quotes. Native
comparison coverage remains unavailable for those existing snapshots; missing
quotes are not filled from current game odds, legacy lines or provider refreshes.
Current production forecast/evaluation coverage, deployed switches, queued old
binaries, worker drain, controlled rollout and historical storage retirement still
require their own authorized observations. See the
[CBB migration guide](cbb-canonical-migration.md) and
[prediction consolidation map](../architecture/prediction-consolidation.md).
