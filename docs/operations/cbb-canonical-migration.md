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
