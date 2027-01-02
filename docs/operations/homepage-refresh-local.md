# Local homepage refresh verification

Compared with f0b139b on a private MySQL 8.4.6 socket with a 512 MiB buffer pool. Five alternating warm runs used the same synthetic dataset and frozen clock. Each sport had 931 predictions spanning two date windows, including null winners, zero errors and null totals. Some games fell outside canonical timing eligibility. All seven sports contributed. The run contained no settled bets. The separate trust tests exercise nonempty ROI, pushes and missing returns.

| Median per complete refresh | Original | Candidate |
|---|---:|---:|
| Elapsed | 1,528 ms | 132 ms |
| Laravel SQL time | 1,381 ms | 104 ms |
| SQL statements | 90 | 16 |
| MySQL session prepares including instrumentation | 107 | 27 |
| MySQL session bytes sent | 34,385,539 | 675,352 |
| PHP peak allocated | 56.5 MiB | 52.5 MiB |
| Disk temporary tables | 0 | 0 |

All five serialized payload comparisons matched exactly. Overall was 3,391–1,692 with 5,580 spread and 4,464 total samples. Recent was 1,249–618. This measures local refresh work, not production latency or server CPU.

Each canonical sport and date range now reads only evaluation errors in one ordered statement. The original eligibility query, date boundaries and PHP arithmetic remain. The unique prediction/revision index selects the latest grade before matching the latest result. A correction committed after this statement is visible to the next read. The entire refresh does not share one database snapshot. PDO may buffer projected rows. Legacy and settlement queries are unchanged.

With Redis on a private socket, 64 command attempts at concurrency 16 and a 400 ms pause after the first query produced one 16-statement calculation and 63 zero-query skips. Launching the actual scheduler event with 50 inert entries in the local sync queue returned in 8 ms and produced a snapshot within 333 ms. All 50 entries remained. No sports worker ran. This verifies queue independence, not resource contention with an active sports job.

Run the focused regression suite with an isolated test configuration.

```sh
php vendor/bin/pest tests/Feature/HomePageTest.php tests/Feature/PerformanceStatisticsTrustTest.php tests/Feature/CanonicalVuePredictionSourcesTest.php tests/Feature/Events/CanonicalGameFinalizationTest.php
```
