# Canonical PHP CI test accounting

Original accounting reduced expected tests to per-class counts. An actual added Python regression showed a same-class substituted execution could pass. The original before failure and all intermediate format/probe failures remain preserved.

The final design adds an explicitly selected test bootstrap that records canonical PHPUnit event IDs as escaped JSONL. Discovery IDs remain exact, including dataset keys. Existing JUnit status/assertion/class-count/duplicate checks remain alongside exact passed/finished identity accounting and complete-run markers. The workflow selects a fresh event file per serial shard and uploads XML plus JSONL. No application bootstrap or scientific settings change.

Python unit controls pass12/12. Actual mixed Pest and plain PHPUnit protocol tests pass12/12, including arbitrary TestDox and numeric/named/quoted/Unicode/multiline datasets. The final verifier accepts their exact machine IDs. Actual existing-log reuse refuses before tests; separate failed/skipped tests generate unsuccessful machine events. No model/provider/DB tests ran for this proof.

Pinned Pest rewrites JUnit names to TestDox text, so the earlier attempted inverse mapping was discarded rather than applied to legitimate tests. No heuristic identity normalization remains.

Limits: trusted CI evidence, serial per shard only, no parallel worker file sharing, no whole hosted CI run or hard performance claim. The last pure formatted proof crossed a native scheduling message and was already terminal before its hold arrived; it used no DB.
