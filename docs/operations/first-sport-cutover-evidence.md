> Historical cleanup-branch review. Current reconciliation and preserved upstream behavior are documented in [production reconciliation](production-reconciliation-2026-12-06.md). Earlier test counts do not certify this candidate.

# First-sport cutover evidence: WNBA

Source inspection: December 5, 2026. This records repository and access evidence,
not current production coverage, deployment, scientific validation or cutover
approval. No production request, provider refresh, generation, evaluation or
configuration mutation was performed for this inspection.

## Why WNBA is the first implementation slice

WNBA has two concrete specialized legacy-only reporting consumers in the
starting source: `wnba:report-calibration` and `wnba:backtest-spreads`. They query
`App\Models\WNBA\Prediction` directly. Calibration combines those rows with
mutable game scores; spread backtesting reads mutable `game.odds_data`. A native
report must use admitted canonical forecast/evaluation evidence instead of
joining canonical output to a convenient legacy row or current market quote.

WCBB has fewer explicit legacy prediction imports, but the inspected references
are shared source adapters, legacy generation/grading, historical identity/import
support and the separately gated daily analysis path. Import counts alone do not
establish an actionable migration or safe retirement. WNBA's isolated reports
provide a bounded migration with observable report contracts and targeted tests.

The [prediction consolidation map](../architecture/prediction-consolidation.md)
remains the source dependency register. This first slice does not remove tables,
historical commands, grades, bet references, or live projection support.

### Remaining source dependencies found before this migration

| Dependency | Classification and disposition |
| --- | --- |
| WNBA calibration and spread backtest commands | Active specialized report blockers: use admitted selected-source evidence; retain explicit historical legacy inspection separately. |
| `AnalyzeDailyPredictionsWithAiCommand` legacy WNBA model map | Migrated safety boundary: shared review ownership still hands off explicitly; otherwise WNBA canonical mode now returns failure before WNBA legacy queries or WNBA provider work, including dry runs; mixed-sport requests may continue other sports and still return a nonzero partial-result status. It does not enable paid native reviews. Legacy read mode remains supported when the configured canonical reader is off. |
| `DashboardPayloadInspector::predictionDiagnostics` | Migrated for WNBA: date/total/latest-update diagnostics use `SportPredictionReader` and report `prediction_source`. Safe native selection applies in canonical mode; empty or unavailable canonical results never substitute legacy counts. Other sports retain their existing diagnostics. |
| `DashboardController`, `LiveScoreboardPayloadService`, `SportGameQuery::featuredPredictionSummaries` | Intentional legacy adapters beside existing canonical branches; not unconditional WNBA legacy readers. Keep them for legacy mode. |
| `SportPredictionQuery`, `SportContextResolver`, `SportQuerySchema` | Intentional legacy query/model/schema registry selected through `SportPredictionReader`; retain while explicit legacy mode and historical contracts are supported. |
| `GeneratePredictionsCommand`, `GeneratePrediction`, shared generation registry | Legacy writer implementation retained. Active generation selection uses `legacyWriterRetired`; ordinary generator execution refuses retired active writes. Historical reconstruction has its own explicit context. Do not delete the implementation merely because canonical flags are enabled. |
| `GradePredictions`, `GradePredictionsCommand`, `GameFinalizationDispatcher`, finalization listener | Intentional historical grading/correction support. Canonical evaluations and outstanding legacy/prop grading remain independent work. WNBA final-clock/minimum-age admission must remain. |
| `BackfillHistoricalPredictionsCommand`, `BackfillHistoricalDataCommand` | Intentional explicitly requested historical reconstruction and report support. Their season report's legacy prediction counts describe that historical product, not native publication completeness. |
| `CanonicalPredictionSyncService`, `PredictionSport`, `UserBetPredictionReferenceResolver` | Intentional identity/import compatibility. Imported forecasts do not acquire verified native provenance; historical bet/model IDs remain valid. |
| `UpdateLivePrediction`, `LivePredictionStore`, narratives, alert/digest and recommendation services | Existing source-aware live/delivery boundaries. Preserve baseline linkage, exact-revision decisions and queued legacy compatibility; verify deployed coverage separately. |

This table is a reviewed source register, not proof that no external operator,
queued old binary, or dynamically supplied integration depends on legacy storage.
Report blockers describe the starting source; implementation completion and
targeted test evidence belong in the migration and cleanup progress records.

## Readiness report and its limits

The existing read-only command is:

```bash
php artisan wnba:report-canonical-cutover-readiness --season=2026 --json --fail-on-not-ready
```

Run it only in a separately verified environment with the intended database and
read-only access. Do not point the normal local application/test runner at
production to obtain this output. Inspect the command and connection first; it
does not register a release, backfill forecasts, grade results, or enable reads.

`WnbaCanonicalCutoverReadinessService` delegates to
`CanonicalSportCutoverReadinessService::report('wnba', season)`. The current
report requires an approved/retired release with an effective timestamp and checks
eligible linked events against safe published native forecasts, duplicate/unsafe
published revisions, and existence of evaluations for safe final events. It also
reports pre-cutover and historical scope counts. The generic report checks event-level evaluation presence. The WNBA wrapper now
adds a stricter shared admission check with `WnbaPredictionReportSource`: each
safe selected native forecast in the original `STATUS_FINAL`, non-null-score,
season and effective-release cohort must have its `latestEvaluation` for the
latest official event result, matching the stored game scores and current
`CanonicalPredictionEvaluator::SCORING_VERSION`. The latest-evaluation relation
excludes receipts for superseded result revisions. A game-score correction blocks
readiness even before a new event result is recorded. Pre-cutover and other-season
events remain outside the requested cohort; same-day effective/start timestamps
are parsed before database binding to preserve datetime comparison semantics.

The additional fields are `current_evaluation_required_event_count`,
`current_evaluated_final_event_count`, and `missing_current_evaluation_count`.
`ready_for_cutover` requires both the original report gates and zero missing
current evaluations; original fields retain their original meaning. This wrapper
does not expand the generic report's final-status cohort to `STATUS_FULL_TIME`.
Reporting itself supports the shared final statuses, but that does not establish
cutover coverage for a status outside the original readiness scope.

Readiness still does not certify every consumer, current deployed switches,
worker liveness or predictive quality. Current production alignment remains
unverified until this source is deployed and observed through authorized reads.

An empty/off-season event scope is not evidence of peak-slate coverage. Preserve
the season, report timestamp, release effective date, eligible count and historical
counts when assessing results. No current production report was obtained here.

## Application API coverage

The dated [production access guide](production-access.md) identifies Laravel
Cloud and `picksports.app`; revalidate the active environment before connecting.
The inspected `routes/api-v2.php` has no cutover-readiness or raw evaluation
inspection GET route. Authenticated API reads can inspect selected public
forecasts, but cannot by themselves establish release/evaluation completeness.

| GET path under `/api/v2/sports/wnba` | Supported inspection scope |
| --- | --- |
| `/games` | `season`, `season_type`, `from_date`, `to_date`, status/completed filters; `per_page` up to 500; consume all pagination |
| `/predictions` | `season`, `season_type`, date range, status, team/game filters; `per_page` up to 100; consume all pagination |
| `/games/{game}/prediction` | Selected source forecast for an API-discovered game ID; permissions and missing-data semantics still apply |
| `/predictions/{prediction}` | Selected-source detail; canonical public IDs and legacy IDs are distinct |

Filter contracts are `SportGameIndexRequest` and `SportPredictionIndexRequest`.
Do not infer that the NFL regular-season code applies to WNBA without checking
the sport's stored season-type contract. Do not interpret a canonical miss as
permission to fall back to a legacy forecast.

No existing application API bearer credential was available in the inspected
shell's standard token variables or candidate environment key names. A local
hosting API credential is infrastructure access, not an application sport token.
No token was minted and no unauthenticated request was used to infer data absence.
Existing browser sessions, other credential stores and current database grants
were not inspected or claimed unavailable.

## Evidence still required before active legacy writer retirement

1. Obtain a timestamped current production readiness report through existing
   authorized read-only access, retaining exact source/environment and season.
2. Verify deployed reader/pipeline switches and the selected calculation release,
   native input provenance, safe forecast coverage, and current-result evaluations.
3. Check report parity on a bounded known cohort, keeping legacy confidence,
   canonical win probabilities, descriptive error statistics, frozen quote
   provenance and scientific calibration approval distinct.
4. Verify canonical API/dashboard/live/alert/narrative/decision behavior and old
   queued work; a reporting migration does not prove these consumers retired.
5. Preserve historical generation, grades/corrections, imports and bet IDs;
   document remaining callers and reversible rollout before disabling any writer.
6. Record the concrete candidate, review/tests, operator, drain/monitoring/stop
   criteria and release decision. This evidence note supplies none of those live
   acceptance claims by itself.

## WNBA administrative diagnostics contract

The existing authenticated administrator-only
`GET /api/v2/admin/payload-inspector?profile=dashboard&date=YYYY-MM-DD&sports=wnba&include_payload=true`
now reports `predictions.prediction_source` as `canonical` or `legacy`. WNBA
`for_date`, `total`, and `latest_updated_at` describe only the selected reader
query. The selected day uses the same date-filter implementation as the prediction
API. Canonical counts exclude drafts, imports without a qualified run, unsafe
inputs and unapproved releases through the existing reader boundary.

A successful empty canonical query is `available: true` with zero counts and a
null timestamp, even when legacy rows exist. A selected-query exception is
`available: false`, preserving source metadata and existing unavailable warnings;
it does not fall back. No prediction values or raw exception details are added
to the payload. Authentication/administrator middleware, requested sports/date,
other profile behavior, and non-WNBA diagnostic contracts are unchanged.

The initial three regression cases failed on the original implementation and
passed after the change. The final combined existing/new inspector suite passed
16 tests / 144 assertions, including the explicit selected-query failure case,
using an in-memory SQLite testing environment. PHP formatting and documentation
link/whitespace checks passed. These are local source checks, not production
coverage or release acceptance.

## Current-evaluation readiness verification

Seven WNBA readiness controls cover same-day effective-release selection, stale
game scores before result capture, a new result awaiting evaluation, wrong
forecast identity, retired scoring version, nonofficial results, append-only
correction recovery, and exclusion of pre-cutover/other-season games. The original
implementation reproduced stale readiness; the final combined readiness, native
lifecycle and canonical report suites passed 22 tests / 167 assertions using
SQLite in memory. PHP formatting and whitespace checks passed. The report source
and readiness share one current-evaluation admission query, avoiding divergent
correction rules. No production state or stored historical grade was changed.
