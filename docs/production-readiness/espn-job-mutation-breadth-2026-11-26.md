# ESPN job and mutation breadth review — November 26

This pass fully read 30 previously inventoried ESPN jobs and thirteen directly relevant action/model/test dependencies. Exact file hashes and review boundaries are in [the coverage receipt](espn-job-mutation-breadth-2026-11-26-coverage.csv). Reviewing a thin job does not certify the entire downstream acquisition pipeline. No provider requests, production access or production writes occurred.

## JOB-01: depth-chart replacement could erase valid data — repaired locally

`AbstractSyncTeamDepthCharts::execute` previously archived the NFL observation in an independent transaction, deleted the projection through the default database connection, then inserted replacement rows without a transaction. A failing insertion therefore left a committed historical observation alongside an erased or partially replaced projection. Nested malformed chart/position/athlete structures could also normalize to an empty batch and clear prior valid data. Top-level unavailable-response validation did not cover those structures.

The shared NFL/NBA/MLB replacement now validates supplied nested structures and observed positive ranks/athlete identities. Invalid supplied slot order refuses rather than fabricating a numeric value. An explicitly empty `items` list remains a supported observed clearing. Provider acquisition and normalization occur before SQL locks. The projection model supplies the write connection; inconsistent team/player connections refuse. The transaction locks the current team, rechecks its provider identity, locks mapped players in ID order and revalidates their team/provider identity before snapshot and projection writes. NFL historical snapshots use that same connection and transaction. No HTTP request occurs inside it.

Before-proof: **seven semantic failures / one empty-chart control pass, twelve assertions, 1.71 seconds** against the inspected original implementations. After-proof: **twenty tests / 92 assertions, 1.94 seconds**, covering ten new cases and existing NFL/NBA/MLB depth-chart tests. New controls include insertion failure rollback of both historical observation and projection, malformed batch preservation, post-fetch team identity drift, and explicit model connection with an empty alternate default database. Exact three-path Pint completed afterward. Logs: `/tmp/picksports-depthchart-before.log`, `/tmp/picksports-depthchart-after.log`, `/tmp/picksports-depthchart-pint.log`.

This is SQLite behavioral/connection evidence. Actual MySQL concurrency, maximum batch capacity and stored provider layout compatibility remain distinct gates. The source was included in the root's subsequently captured current-nineteen-migration verification copy; capture alone is not native acceptance.

## JOB-02: queued season changes at a year-boundary retry — repaired locally

NFL/NBA/MLB `FetchTeamDepthCharts` resolve their default season from `now()->year` inside `handle`. A job serialized before January 1 can therefore target a different season when executed or retried afterward. The bounded repair freezes an omitted season in the constructor and uses that serialized identity; explicit historical seasons stay unchanged. The implicit season is now frozen at construction and retained across serialization; explicitly requested historical seasons are unchanged. A preexisting serialized job with zero/no frozen season refuses rather than selecting the execution year and must be redispatched with a reviewed explicit season. This compatibility refusal does not trigger a provider request.

## JOB-03: college roster fanout loses routing and can recursively dispatch invalid teams — repaired locally

CBB `FetchPlayers::handle` reads all teams and dispatches children without inheriting its explicit queue connection or queue. An empty provider ID is passed as the child's nullable team identity, which takes the all-team branch again when handled. The repair chunks selected identifiers in batches of 100, skips invalid identifiers, preserves the parent's selected connection/queue and reports the actual child count. Queue fakes prove no provider calls, correct routing and exactly the valid children. No durable fanout cursor or once-only dispatch guarantee is claimed.

## Remaining dependency work

`AbstractSyncPlayers` writes each athlete independently and performs headshot acquisition before each write. It can leave a partial roster after a later failure, and `syncAllTeams` materializes the team set. This source observation is not by itself proof that complete-roster replacement is the supported contract: the writer is an upsert, does not delete omitted athletes, and may intentionally accept partial roster observations. A separate contract review should establish observed-field preservation, duplicate provider identity handling, explicit partial/complete evidence and bounded fanout before a broader transactional rewrite. Network work must remain outside any future database locks.

The CFB schedule job's missing-details scan includes nonfinal/future games and uses a literal final-status test in one past-game branch. Its source alone does not prove the intended provider-refresh admission contract; review scheduler callers and detail freshness policy before changing it. Existing job uniqueness is cache admission, not a database transaction or durable once-only receipt. Bulk jobs have explicit sync routing and 1,800-second job timeouts; this review does not establish worker liveness or a hard aggregate HTTP deadline.

The Elo capability registry and mode remain unchanged and disabled. Transitive correction invalidation, maximum-volume acceptance and the latest nineteen-additive upgrade gate remain explicit separate work.


## Final scoped local checkpoint

The separate job-identity before-proof reproduced **four semantic failures / three historical-season controls passing, seven assertions, 1.66 seconds**. After the four job repairs and exact five-path Pint, the combined new job/depth-chart regressions and existing NFL/NBA/MLB depth-chart suites passed **27 tests / 102 assertions in 2.07 seconds**. This final replay also follows the earlier three-path depth-chart formatting. Logs are `/tmp/picksports-ingestion-jobs-before.log`, `/tmp/picksports-ingestion-jobs-after.log` and `/tmp/picksports-ingestion-jobs-pint.log`.

The root's current-nineteen frozen copy captured the depth-chart fix before these four job changes. Its future engine results must not be attributed to the later job revision. No native engine acceptance is claimed for this breadth batch, and no production job was dispatched or provider contacted. LIVE storage/test ownership was explicitly released to the frontend agent after the terminal run.
