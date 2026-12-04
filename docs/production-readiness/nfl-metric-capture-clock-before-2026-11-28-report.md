# NFL metric capture clock before controls

Actual unchanged CLI and point-in-time reader: **2 failed, 3 passed, 30 assertions**, Pest 1.97 seconds / wrapper 2.11 seconds, declared 256 MiB.

A metric newly observed on November 28 with an October 1 calculation date was captured using explicit October 2 timestamp and selected by the actual historical/PIT metrics reader. Repeating the historical capture after a new correction changed stored wins from 9 to 10 in the same old row.

Default current capture retains genuine zero; existing capture and real historical backfill tests pass. These do not establish that backdated current values were historically available.

No repair, application adoption, providers, forecasts, fitting, native database or production changes. Exact source/environment and raw evidence hashes are in the JSON report.
