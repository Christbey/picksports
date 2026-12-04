# NFL production remediation — September 16, 2026

## Deployed release

- Production commit: `925c0c050a4ce6704c7fdcc4c618632978750591`.
- Laravel Cloud deployment: `depl-a2c38bd2-b808-4ff2-aa8a-fa6ad7f8db6d` — succeeded.
- Pre-deployment database backup: `db-snapshot-a2c36a59-f734-4fdf-b06a-7958c26636a2` — available before activation.
- Regression verification: **548 tests passed, 4,810 assertions**; formatting and diff checks passed.
- Three agents implemented and tested pipeline, research/weather, and grading work; the final research/identity patch received an independent blocking-issue review.

## Verified production results

Final deployed-code audit: **8:13 PM Central**, September 16, 2026, Cloud
command `comm-a2c38ca7-1d9f-4433-948c-2fdfa4ea4d63`. Canonical lifecycle readiness
exited zero. NFL data validation returned **13 passing checks, 2 warnings, and
no failing checks**. The warnings are research uncertainty and evaluated prop
data/availability holds, not missing processing. The quarter-hour grading
schedule was read back from production.

| Area | Result |
| --- | --- |
| Forecasts | All 16 Week 2 games plus next Thursday's boundary game have legacy predictions with true EPA and canonical comparison records; the eight-day pipeline verified 17/17 with zero lifecycle blockers after the data repairs. |
| Decision provenance | All 16 have immutable pregame market coverage and moneyline, spread, and total dispositions. Holds and passes are not executed bets. |
| Weather | All 16 Week 2 games refreshed; the next-Thursday boundary game was also repaired. |
| Official sources | Current required news, roster, and injury coverage for all 32 participating teams. Tampa Bay RSS remains failed, with current newsroom coverage available. |
| Research | All 16 Week 2 games have cited reports. Final audit: 7 ready, 6 partial, 3 insufficient. No missing, stale, uncited, or unlinked reports; no near-kickoff hard blockers. These are evidence-quality states, not wager recommendations. |
| Tomorrow's game | DET–BUF has a ready report with 11 sources. API kickoff now displays September 17, 8:15 PM Eastern / 7:15 PM Central. Its complete-data research disposition was a model pass. |
| Player props | 739 fresh eligible quotes evaluated: 458 scored, 281 held; zero stale or unprocessed. Holds comprised 176 no-edge, 85 insufficient-history, and 20 unmatched-player quotes. |
| Grading | 28,224/28,224 finalized observations checkpointed; 82,788 outcome grade rows; zero pending at the completed drain audit. |
| Grader runtime | 1,000-observation batches: roughly 9–16 seconds and 28 MB peak PHP memory. Final zero-work repeat: 5.6 seconds and 20 MB. Correct grade rows were not rewritten. |
| Completed games | Finalized-data validation passes for all 16 recent final games. Team-stat coverage passes for 32/32 teams with completed games. |

## Recurrence protection

- Canonical generation, research, true EPA, and EPA preflight are enabled in the effective production configuration.
- The richer legacy model remains the live forecast authority. Canonical reads deliberately remain disabled pending a separate model-performance comparison; canonical generation is enabled.
- Ordered odds → legacy → canonical/readiness pipeline, four core daily runs plus hourly near-kickoff runs, with a shared overlap lock and independent readiness sentinel.
- Bounded pregame venue metadata runs before recurring weather refreshes. UTC/business-date boundary and regular/postseason cases are covered by regression tests.
- Research rotates across the weekly slate in four-game batches. HTTP timeout is 120 seconds; no automatic retry of a potentially billable failed request. Rate-limit cooldowns remain enforced.
- Dedicated research coverage validation exposes missing/stale reports and broken evidence lineage; partial evidence and data holds remain visible. Expired immutable evidence is renewed without rewriting history.
- Official roster suffix/profile-link matching is current-team scoped and requires a unique identity. Ambiguity remains held. Dominique Hampton's old team assignment was repaired using corroborating current ESPN and Titans sources with an audit log.
- Bulk imports use a separate 1 GB Cloud worker on `sync`; latency-sensitive jobs remain on `default`. The additional worker adds recurring compute cost.
- Bulk timeout is 1,800 seconds, Redis reservation retry is 2,100 seconds, and workers recycle. Existing failed-job history was retained.
- Signal grading runs at :05/:20/:35/:50, capped at 1,000 observations per run in 250-row batches. Scheduled capacity is 4,000/hour; an hourly 1,000 cap would require roughly 27 hours for a 27,000-observation Sunday slate. New-grade insertion runtime can differ from the measured checkpoint/no-op timings.

## Limits and retained incident history

- Missing regular-season Week 1 canonical predictions and decisions were **not** reconstructed as pregame records. That historical provenance gap remains explicit.
- The two existing NFL settlements found in the database are August preseason tracking-only records, not repaired Week 1 wagers.
- Infrastructure health history still included earlier failed research runs and a CFB injury job created before the queue-routing change. New injury jobs were verified on the correct bulk queue; a bulk injury import completed successfully.
- Complete processing is not proof of a predictive edge. Partial research, unknown player identities, limited samples, and model passes must not be represented as approved bets.
- W–L grading remains separate from executed-bet profitability. No-profit tracking-only dispositions must not be reported as real wager returns.

## Operational references

- [Production incident runbook](../docs/operations/nfl-production-incident-runbook.md)
- [Research pipeline](../docs/operations/nfl-research-pipeline.md)
- [Model lifecycle](../docs/model-lifecycle.md)
