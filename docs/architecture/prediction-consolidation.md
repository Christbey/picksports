> Reconciliation note: retain current main’s established-model, source-selection, frozen-input, and live-report safeguards. The `--forecast-source` option remains supported. Current-evaluation checks add a hold; they do not replace existing readiness blockers. Upstream now supports source-aware AI/EPA/live reports; older refusal or legacy-only descriptions below are historical cleanup context.

# Prediction consolidation and retirement gates

Source review: December 6, 2026. This is a code dependency map, not a production cutover or a statement of prediction quality. Human owners and deployed switch values remain unverified. The detailed [consumer map](../codebase-reference.md#prediction-lifecycle-ownership) remains authoritative for individual contracts.

## Shared ownership

| Consumer | Source boundary | Preserved contract |
| --- | --- | --- |
| API lists/details and selected game forecasts | `SportPredictionReader`, `SelectedGameForecasts`, `CanonicalSportPredictionQuery` | Verified native publication only in canonical mode; no fallback to legacy after a canonical miss; separate public IDs. |
| Alerts, digests, signals and betting candidates | `PredictionDeliverySource`, `BettingForecastSource` | Source-neutral data, exact-revision public decisions, freshness and approval rules. Descriptive signals cannot grant betting approval. |
| Active generation and prediction heartbeat selection | `PredictionDeliverySource::legacyWriterRetired` | Both canonical reader support and pipeline enablement are required to retire active legacy writes. Heartbeat checks now reuse this same predicate instead of repeating configuration logic. |
| Live projections | `LivePredictionStore`; CFB specialized snapshots | Selected baseline and immutable lineage; sport-specific clock/period/inning rules. |
| Results and corrections | `GameFinalizationDispatcher`, `TriggerGameFinalizationGrading`, canonical evaluators and legacy graders | Canonical discovery is independent of public-read selection; historical legacy rows retain grading/correction support. |
| Historical models, bets, snapshots and imports | Legacy calculators, dataset builders, `CanonicalPredictionSyncService`, `CanonicalPredictionLineageResolver` | Original IDs and provenance remain supported. Imported canonical rows do not become verified native calculations. |

## Sport-specific retirement matrix

All seven sports have typed canonical generation actions and report commands under `app/Console/Commands/{Sport}/ReportCanonicalCutoverReadinessCommand.php`. Reports measure coverage/readiness; they do not prove all consumers have migrated. Repository defaults for both sets of switches are off; deployed values must be checked separately through authorized access.

| Sport | Specific dependency or exception | Required evidence before removing an active legacy path |
| --- | --- | --- |
| NFL | Ordered pregame pipeline already uses canonical generation; explicit historical publishing and calibration/simulation corpora retain legacy references. | Qualified release/input contract, current native recommendation and paired-quote evidence, native simulations/shadow admission, retained historical grading and rollback coverage. |
| MLB | Source-aware candidates preserve separate canonical and legacy foreign keys; period training and historical snapshots retain contracts. | Candidate lineage, frozen pitcher inputs, numeric/period model qualification, live snapshot delivery, evaluations and outstanding legacy consumers. |
| NBA | Spread/total backtests now select native or explicit legacy evidence; shared generation, narrative adapter and timed live snapshots retain compatibility paths. | Verified release/forecast coverage, exact-source narrative/alert behavior, live inputs and evaluations; account for queued old narrative IDs and unavailable frozen market quotes. |
| CBB | Pregame spread/total reports and input-audit presence select their forecast source; historical live replays, tournaments, timed live snapshots and reconstruction remain separate. | Tournament/read coverage, non-persisting previews, supported roster/input provenance, live and finalization behavior; unavailable frozen quotes remain explicit. |
| CFB | Canonical publication includes decision recording; live observations use CFB-specific snapshots. | Native decision authority and evaluations, regulation/overtime/final snapshots, quarantines and retained historical identity. |
| WNBA | Shared live snapshots; calibration/spread reporting now selects verified native evidence or explicit legacy history. Legacy grading retains final-clock and minimum-age safeguards. | Native publication/live coverage, evaluation and correction parity, historical grading and preserved final-clock/age rules. |
| WCBB | Shared timed live infrastructure, specialized tracked spreads and period-format qualification. | Native/read coverage, tracked spread linkage, period/live qualification, evaluation and correction evidence. |

## Cutover sequence

1. Select one sport and one consumer. Record callers, source/ID expectations, permission behavior and retained historical dependencies.
2. Migrate through an existing boundary and test no-data, stale-data, restricted-access and corrected-result cases. Do not change formulas or approval to make the migration pass.
3. Verify current production publication/evaluation coverage separately, then review switch activation, deployment order, worker drain and rollback. This source cleanup does not execute those actions.
4. Remove the active writer or registry stage only after all its live consumers and rollback deployments are accounted for. Retain historical commands/tables while referenced.
5. Treat historical storage deletion, model promotion and production activation as separate decisions with their own evidence.

The cleanup consolidates the heartbeat retirement predicate and migrates the WNBA consumers described below without enabling switches or retiring writers. Completing all production cutovers still requires per-sport data and rollout acceptance; the matrix must not be marked complete from unit tests or this document alone.

## First sport: WNBA

The [WNBA migration guide](../operations/wnba-canonical-migration.md) records source-selected calibration and spread reporting, immutable current-result admission, retained legacy history and the missing native frozen-quote limitation. These consumer migrations do not switch production readers or retire historical writers.

WNBA administrative diagnostics now count the selected forecast source, and the deployed daily AI command retains its source-aware canonical and shared-review ownership paths. Mixed-sport invocations continue unaffected sports and expose the partial
result with a nonzero status. WNBA readiness additionally requires
current official evaluations for selected final forecasts; NBA and CBB reuse this
check as described below. Remaining sports retain their existing readiness semantics. See the
[source and access evidence](../operations/first-sport-cutover-evidence.md).

## Next sport: NBA

The [NBA migration guide](../operations/nba-canonical-migration.md) records
source-selected spread/total backtests using stored native outputs and frozen
quotes. NBA and WNBA now reuse one canonical reporting/current-evaluation
readiness service. NBA administrative diagnostics and the legacy daily AI command
follow the same source boundaries as WNBA. The EPA blend report retains its deployed source-aware implementation; explicit legacy scope remains available for historical experiments. The [NBA source review](../operations/next-sport-source-evidence.md)
distinguishes these migrations from retained training, narrative and identity
adapters. Production switches and active writer retirement remain unverified.

## Third sport: CBB

The [CBB migration guide](../operations/cbb-canonical-migration.md) records native
pregame report admission and shared current-evaluation readiness. Administrative
diagnostics and the input-audit command now inspect selected-source forecast
coverage without a legacy fallback. The deployed source-aware daily AI and shared-review safeguards also cover CBB.
Historical live reports retain their original cohorts with explicit source and
counterfactual labels; tournaments, training and historical identities remain
separate. See the [CBB source evidence](../operations/third-sport-source-evidence.md)
for those boundaries. Live production coverage and writer retirement remain open.
