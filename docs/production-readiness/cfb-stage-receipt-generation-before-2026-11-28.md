# CFB stage receipt generation: actual before proof

Finding: `CFB-STAGE-RECEIPT-GENERATION-01`. Actual unchanged-source controls produced **3 failures, 1 positive, 22 assertions**, at 128 MiB (6.00 s Pest; 6.12 s wrapper).

A real 600-second cache lock expires under synthetic Carbon time; reentrant newer B completes, then older A overwrites the same SQL receipt. The controls cover both terminal-state directions and stale completion incorrectly satisfying later resume. Ordinary unexpired exclusion and completed resume remain positive.

This is a same-process SQLite receipt proof, not native/distributed concurrency or arbitrary callback side-effect rollback. Four new expanded controls move no existing identities. The earlier unexecuted source plan is preserved; no runtime repair is adopted by this report. Exact source, receipt and raw-log hashes are recorded in the companion JSON.
