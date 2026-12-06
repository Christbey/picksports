# NBA canonical report reconciliation

Reconciled December 6, 2026 against verified production source matching `589ec06a`.
This is implementation guidance, not production activation or scientific approval.

## Commands

```bash
php artisan nba:backtest-spreads --source=canonical --season=2026 --json
php artisan nba:backtest-totals --source=canonical --season=2026 --json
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

`nba:backtest-spreads` retains explicit stored legacy forecasts and the existing
retrospective model preview mode. `nba:backtest-totals` always requires frozen
pregame evidence, including in legacy mode; `--stored` remains a compatibility
flag and does not authorize reconstructing historical forecasts. Its regular-season
default (`--season-type=2`), late/future-input exclusions, pass/push behavior,
canonical tipoff checks, and limit-after-admission rules are preserved.

Both commands add JSON output and source metadata. Native grades require
`canonical-v1`. Native market comparisons use only frozen pregame consensus lines.
Historical snapshots and source identities remain intact.

## Release boundary

See [production reconciliation](production-reconciliation-2026-12-06.md) for candidate-bound verification. Retain historical predictions, source snapshots, grades, bet references, supported rollback code and queued-job compatibility until a separate retirement review proves they can be removed. No database cleanup is included.
