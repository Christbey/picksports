# CBB canonical report reconciliation

Reconciled December 6, 2026 against verified production source matching `589ec06a`.
This is implementation guidance, not production activation or scientific approval.

## Commands

```bash
php artisan cbb:backtest-spreads --source=canonical --season=2026 --json
php artisan cbb:backtest-totals --source=canonical --season=2026 --json
```

The reporting source is `CanonicalPredictionReportSource`, layered over the deployed
`BasketballBacktestForecastSource`. It preserves frozen event identity, pregame
capture/publication timing, source availability, and native lineage checks, then
requires the selected forecast’s latest evaluation to match the latest official
result and current game scores. A correction withholds the old grade until a new
evaluation is appended. No native miss falls back to a legacy row or current odds.

`--source=selected` is the default. As in the deployed CLI, it selects canonical
reporting when either the sport’s canonical pipeline or canonical reads are enabled;
otherwise it selects legacy reporting. Explicit `canonical` and `legacy` are supported.
The existing `--forecast-source=canonical|legacy` option remains supported, and
conflicting options fail. Reports do not change reader/pipeline switches or approval.

Current evaluation admission adds a blocker to the existing established-model
readiness checks. It cannot clear release compatibility, model coverage, upcoming
slate, clock identity, history, or pipeline blockers. A valid historical grade alone
does not make a sport ready for cutover.

## Preserved sport behavior

`cbb:backtest-spreads` and `cbb:backtest-totals` retain `--cohort=pregame|reconstruction|all`
and the explicit `--recompute` retrospective exercise. They do not silently
substitute current-model previews for retained pregame forecasts. Both add JSON
output and source metadata. Native grades require the deployed CBB scoring version,
`canonical-cbb-market-v2`, rather than the generic `canonical-v1`.

`cbb:audit-prediction-inputs` retains batched metric and canonical-availability
queries, reports its selected source, and returns failure if selected coverage
cannot be read. It does not label an access/query failure as missing forecasts.

The deployed live reports already support source-selected native snapshots and
canonical replay inputs, including archived plays. Those paths are retained;
the older cleanup’s legacy-only descriptions are superseded. Historical replay
is distinct from observed live forecast performance and grants no betting approval.

## Release boundary

See [production reconciliation](production-reconciliation-2026-12-06.md) for candidate-bound verification. Retain historical predictions, source snapshots, grades, bet references, supported rollback code and queued-job compatibility until a separate retirement review proves they can be removed. No database cleanup is included.

A result with different participant IDs from the frozen forecast remains held,
even when current provider evidence supports the corrected game participants.
Games 7146 and 7620 are confirmed examples: the retained pregame forecasts name
an older opponent, while the configured provider source and result name a different
opponent. Earlier result revisions without participant IDs cannot authorize a
grade. Preserve the immutable forecasts and results; these holds are distinct
from missing forecasts or an evaluator that did no work.

## Model component completion evidence

The daily `cbb:run-pregame-pipeline` owner invokes Elo and team metrics
synchronously. They do not have separate scheduled worker jobs. The
`validation.model_dependency_heartbeat_commands` registry records each exact
command's actual `CommandFinished` outcome, including nonzero exits. These
receipts retain the listener's `source=manual` convention; they do not claim
a separate worker execution. Failure rows contain a fixed reason and exit code,
not command output or exception content.

Model health requires independent Elo and metrics evidence. A newer component
failure dominates its previous success, including later IDs within the same
second. An outer pipeline success or a fresh metrics completion cannot clear
an Elo failure. A failed Elo step stops metrics and generation; a step never
run receives no fabricated heartbeat. A later source or forecast failure can
leave genuine model-step successes while the outer pipeline still fails.

Recording completion does not clear the existing Elo lineage/cutover guards,
prove source completeness, or authorize activation. Historical child receipts
are not backfilled from outer pipeline successes. The separate canonical CFB
requirement for a completed worker receipt is unchanged.


## December 9, 2026: mixed-season Elo source scope

Production game **7990**, North Carolina A&T (199) versus Washington Adventist
(585), exposed an unrelated historical-source check during managed Elo cutover.
Both heads were season2027; Washington Adventist had a reviewed2026 baseline
and explicit2027 rollover. Its dependency range caused conservative discovery
to lock2026 games for both participants. `EloSourceContext::lockGames()` then
classified every discovered game involving either participant as a direct
source, regardless of the caller's season range.

Read-only receipt `comm-a36ca89e-2e2d-4f18-a5ba-f1fecff77e4c` found41 discovered
games, including24 unrelated North Carolina A&T2026 rows labeled
`Regular Season`. Example: game574 / ESPN401812023. These archived labels are
already recognized by `CbbSeasonTypes` analytics; they were not actual
historical dependencies of its opaque, reviewed2027 baseline. The strict
numeric Elo eligibility check returned `unknown_final_season_type`.

The repair bounds **direct participant relevance** to the original requested
season range (`$rangeSeasons ?? $seasons`). Discovery locks and limits remain
unchanged. Explicit required rows and `EloDependencyGraph::requiresSource()`
continue to independently include and validate genuine historical ancestors.
No eligibility codes, model weights, configuration hashes, historical rows,
approval rules or schemas are changed.

The regression cases live in existing
`tests/Integration/SQLite/EloTransitiveDependencyTest.php`: a mixed current and
rolled baseline succeeds without changing the unrelated old game; unknown
actual historical dependencies and unknown current-season finals still refuse
without changing persisted state. The complete focused file passed
**21 tests /112 assertions in36.87seconds**, using explicit SQLite memory
configuration; Pint passed for both modified PHP files. Push-triggered test
suites remain disabled at the user's direction. No full-suite pass is claimed.

### Cutover checkpoint before this source release

The user-approved recovery projection contains754 teams,6,349 games,1,826
selected history rows and6,082 events. Its raw SHA256 is
`ce51024830ba764a00aa5ec83ec217fed3abdc4b6cc3cc38c46fbfa4b5cf62be`;
source receipt `comm-a36c975c-c47c-4055-8688-808828d260bc`. The append-only local
restore and446-game rehearsal passed, but did not include the unrelated
historical cross-product which production discovery exposed. This is scoped
Elo recovery evidence, not a complete database backup. Production's entire
**19,370 original history rows** must be preserved independently.

Production admitted753 baselines, rolled75 teams and applied games7977/7978
before game7990 refused. Preserve all828 initialization receipts,753 heads,
two applications andfour effects; do not repeat admissions/rollovers or reset
history. CBB alone was held at **admitting/generation3**
(`comm-a36ca677-67b8-4df2-83f9-ee8c2e9dbc7f`). Shared queues resumed
(`comm-a36ca625-9cfb-4f22-9d82-824fb87b80c7`), and scheduler restoration completed
on unchanged a8bd source at **2026-12-10 02:44:37 UTC**
(`depl-a36ca71a-3a3b-4975-95dd-916501f45aa4`). NBA/NFL gates stayed active2.

After deploying the source fix, obtain a fresh paused-writer plan from the
**stored baseline receipts**, confirm the committed chronological prefix and
original history, then resume from gate3 to4 and the next game. New normal
finals may extend the cohort; do not reuse an expired drain or freeze a stale
455-game count. Independently verify receipts, heads, source preservation and
an actual normal CBB pipeline run before claiming completion. Database cleanup
and card_catalog remain outside this work. Production acceptance is still
pending at this source-release checkpoint.


### Post-fix production cutover verification

Source fix `dc01fe65ff0548e61aea6e68df001d58c8f6b7b9` deployed at
**2026-12-10 02:55:29 UTC**; fast quality run48460113114 passed. The retained
two-game checkpoint was verified before resuming; no baseline admission or
rollover was repeated. Game7990 then passed the unchanged calculator guards
(`comm-a36cae73-dcb5-40a1-afc5-acd2bace6a0a`). Fresh normal finals expanded the
frozen cohort to462. All462 games completed in bounded batches.

Independent read-only verification
**`comm-a36cb08c-f6e0-4ea3-98a2-a2a487167cb8`** passed:828 initialization
receipts,753 heads,462 applications,924 effects and20,294 total history rows.
It verified all receipt hashes, effect/history links, team/head ratings, the
exact chronological cohort, all19,370 original history rows, unowned CBB
source fields and protected NBA/NFL/other-sport state. CBB is now active at
generation4. The unrelated archived `Regular Season` rows were not rewritten.

Both shared queues were restored to their original running state
(`comm-a36cb108-55f9-409d-b9d9-df912e536b10`). Scheduler restoration was
acknowledged at03:10:39 UTC and is combined with the subsequent focused NFL
release. Normal CBB worker pipeline/forecast acceptance is the remaining
verification at this checkpoint; the successful cutover alone is not a
claim that all forecast or research coverage is complete.


### Normal pipeline timeout and covered-game audit repair

The first normal worker run after cutover timed out at **2026-12-10
03:45:18 UTC**, receipt606028. Child receipts606008 (Elo) and606021
(metrics) succeeded; forecast generation did not finish within the existing
1,700-second parent budget. The timeout is not evidence of a failed Elo
cutover. A later read confirmed465 applications and20,300 history rows.

`CBB/CalculateEloCommand::pendingCoordinatedGames()` now verifies the covered
source/head/dependency graph once for the requested batch. Previously all
2,107 completed season games independently rediscovered overlapping current
head graphs before determining they were already covered. The existing
`EloSourceContext` and `EloWriterProtocol` still check source corrections,
legacy history, receipt hashes, heads, chronological gaps and baseline
cutoffs. Only verified covered games are skipped. New games continue through
the ordinary guarded calculator after the audit transaction closes; no
transaction-spanning verification cache is introduced. Other sports retain
their per-game path through the default hook in `AbstractCalculateEloCommand`.

For example, a three-game covered fixture performs one graph plan and81 SQL
queries instead of three plans and239 queries, with identical persisted rows
and zero DML. A final inserted inside the covered chronological interval must
still refuse as missing history; a corrected ancestor outside `--from-date`
must still refuse. This measurement demonstrates removed repetition, not a
production latency guarantee.

`CBB/RunPregamePipelineCommand` also passes its existing clamped
`--days-forward` value to canonical generation. The default two-day ingest
window previously led to an implicit eight-day forecast window. For example,
`cbb:run-pregame-pipeline --days-forward=4` now uses four days for both.
Legacy generation is unchanged. No timeouts, guards, schema, model weights
or provider budgets are changed. Push-triggered tests remain disabled.
Production performance and normal-worker acceptance must be recorded after
this repair deploys; the earlier timeout remains a failed run.


Focused checks: existing CBB Elo integration file16 tests/56 assertions
passed in27.24seconds with explicit SQLite-memory configuration; the final
prebaseline eligibility-race fixture separately passed1 test/5 assertions.
Existing pipeline observability file13 tests/105 assertions passed in2.27
seconds. Pint and diff checks passed. No full suite was run.

The ordinary odds command also succeeded on unchanged3689725c source at
04:11:21 UTC (`comm-a36cc6ce-74cc-416c-a461-b3c67f6113c3`):20 matches committed
through the existing identity guard. The earlier worker identity-conflict
was not reproduced; this manual command is not a new worker-success receipt.
