# Current complete PHP checkpoint — November 26, 2026

The coherent 6,120-file PHP/SQLite checkpoint failed: **7,367 passed, 6 failed, 2 skipped, 49,578 assertions**, 741.84 seconds elapsed, 1536 MiB PHP limit. No failing cases were deliberately excluded. This is not a green application-wide result, a clean release commit or a 128 MiB capacity result.

The private copy captured 15,860 dependency files and 204 generated client assets. Source, dependencies (except the declared Pest result cache), assets and synthetic environment remained unchanged. No real environment, configuration cache, SSR server, production database, paid provider or real customer delivery was used. Recorded HEAD is `a933c87f95bee7b962ce4209289ca4a1e37a5666` plus the independent dirty-source manifest; it is not an assertion that HEAD alone contains this candidate.

The source manifest SHA-256 is `9f535798b9e4317a5a1bbd7d7b336be249df626039bfe8922162eecf097eb828`. [Raw verification](current-full-checkpoint-2026-11-26-verification.json) and [source/dependency manifest](current-full-checkpoint-2026-11-26-source-manifest.json) preserve the exact checkpoint.

## Failure disposition

| Cases | Observed failure | Current disposition |
| --- | --- | --- |
| Two `RemoteTrainingApiTest` cases | Worker completion returned 409 where old fixtures expected 200; fixtures still upload executable/YAML artifacts and unqualified CSV. | Operations agent owns real staged-completion/fixture repair. Do not restore executable artifact acceptance merely to pass. |
| Two `WeeklyTrainingRecoveryTest` cases | Core evidence guard refused a persisted ModelRun primary-key change. | Operations trace found the fixture created a random persisted ID and then changed it. Correct initial insertion identity; preserve the guard and recovery/rollback assertions. |
| Two `ExportTrainingDataCommandTest` cases | Expected trusted CSVs were absent. | Original fixtures manually stamped trust/reconstruction. Real capture fixtures exposed an additional unmarked-history selection issue. See the scoped repair below. |

The two lower-memory CFB recovery cases skipped under the large shared process. The exact frozen file passed separately in a fresh private clone: **13 tests /52 assertions**, 128 MiB, 2.05 seconds elapsed. [Receipt](current-full-memory-skips-2026-11-26-verification.json). This resolves those isolated cases; it does not turn the failed complete run green.

## Scoped follow-up, not a replacement complete run

The [export capture repair](export-capture-selection-2026-11-26.md) passes44/152 including the complete timing-admission cohort. Later shared grading/status fixes20/115, command defaults6/19, MLB Python numeric90 and frontend daily/Picks repairs have separate source-bound receipts. They occurred after capture. Model-run read gates, bounded storage, NFL numeric conversion and remote completion continue on later source; no current whole-tree result is implied by combining their individual counts.

A new coherent complete run remains mandatory after the remaining recovery/entry-point repairs and independently reviewed NFL integration. Native database concurrency, rollout/worker drain, provider and connection certification, capacity, exhaustive file/deletion disposition and release acceptance remain separate gates.
