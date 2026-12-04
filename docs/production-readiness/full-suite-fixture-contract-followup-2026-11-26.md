# Frozen full-suite CFB/WCBB/scheduler follow-up — November 26, 2026

This receipt follows the frozen 5,503-file full PHP checkpoint (6,425 passed, 12 failed, two skipped). It does not turn that failing checkpoint into a passing full-suite run. No production, provider, migration or scheduled command was executed for these repairs.

## CFB context control

The old test assigned a fixed away score of 42 after factory creation. The factory can already produce 42, making that update a no-op. Forcing that starting score reproduced the failure: one failed test/two assertions in 1.60 seconds (`/private/tmp/picksports-cfb-context-forced-noop-before.log`). The recorder already reads the current persisted game context; no recorder change was made.

The test now changes the actual prior score by one and verifies persistence. An additional control proves unchanged-score acceptance remains valid, while a genuine subsequent change rejects both fresh and stale supplied games and a check with a cached game relation. Historical-cutoff rejection remains covered.

## WCBB stored-read contract

The old tournament API test expected GET to regenerate six forecast rows. The approved reader now returns stored forecasts only. The revised test preserves its partial, stale stored inventory and requires the single stored result, identical persisted raw rows, no forecast INSERT/UPDATE/DELETE, no generator call and no HTTP. A missing-inventory control requires an empty stored result. Actual forecast production remains covered by the separate generation suite.

The four-file CFB assessment, WCBB tournament API, WCBB generation and WCBB read-only API replay passed **20 tests/124 assertions in 2.08 seconds**. Exact-path Pint passed for the two edited test files. Log: `/private/tmp/picksports-cfb-context-wcbb-contract-after.log`.

## Scheduler registration-clock contract

Installed Laravel `ManagesFrequencies::inTimeInterval()` captures both the current time and interval when `between()` registers the event. The old NFL test changed the clock after application schedule registration, so it examined the registration clock rather than a fresh process at the simulated minute. The test rebuilds the schedule after setting its clock, matching existing NBA scheduling tests and a fresh `schedule:run` process. No production scheduling window or season guard is relaxed. Added 02:01 and 05:59 closed-window controls complement the four admitted daytime cases. The focused scheduler file passed **12 tests/54 assertions in 2.10 seconds**, with exact-path Pint passing. Log: `/private/tmp/picksports-nfl-daytime-registration-after.log`.

This is a test-harness correction, not a guarantee for arbitrary long-lived schedule introspection. All other failures from the frozen checkpoint remain assigned to their owners.
