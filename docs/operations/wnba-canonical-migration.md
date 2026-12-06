# WNBA canonical report reconciliation

Reconciled December 6, 2026 against verified production source matching `589ec06a`.
This is implementation guidance, not production activation or scientific approval.

## Commands

```bash
php artisan wnba:report-calibration --source=canonical --season=2026 --json
php artisan wnba:backtest-spreads --source=canonical --season=2026 --json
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

`wnba:report-calibration` retains nullable confidence, existing JSON summary and
lineage fields, and descriptive confidence buckets. `wnba:backtest-spreads` retains
its threshold and gate comparison records. These describe stored outputs and do
not grant calibrated cover probabilities or betting approval. Both preserve
legacy output behavior and require `canonical-v1` for native current grades.

Native spread comparisons use only quotes frozen in `pregame_market`; missing
historical quotes remain unavailable. Calibration can report without a market
quote. No quote capture, provider request, backfill, or forecast generation is
introduced. Empty WNBA reports retain their human-readable no-data output even
when `--json` is supplied.

## Release boundary

See [production reconciliation](production-reconciliation-2026-12-06.md) for candidate-bound verification. Retain historical predictions, source snapshots, grades, bet references, supported rollback code and queued-job compatibility until a separate retirement review proves they can be removed. No database cleanup is included.
