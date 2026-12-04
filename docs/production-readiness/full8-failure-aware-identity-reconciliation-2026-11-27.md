# Eighth private checkpoint: exact identity reconciliation

The frozen eighth run contains **9,708 planned tests: 9,706 passed, one JUnit error, one failure and zero skipped**, with 62,655 assertions. The final gate correctly rejected the checkpoint. Failure-aware accounting verifies every exact planned canonical identity has one outcome and one finished event; all five plans form an exact disjoint union. JUnit identities, per-class outcomes and assertion counts reconcile independently without reverse-inferring arbitrary TestDox names. The strict verifier is unchanged.

Raw shard exits are **0 / 0 / 2 / 1 / 0**, and the strict verifier exit is 1. The error is the MLB canonical-cutover finalization/correction-history case, which refused pregame publication after event start. The failure is the SQLite historical MLB bookkeeping case, which expected an existing run ID and received null. These are actual unsuccessful cases; their causes require separate investigation and are not reclassified by this report.

All seven recorded source/dependency/assets/environment/fixture/Python stability checks passed. Frozen source contains 6,744 files, 15,859 dependency files and 206 client assets. Its manifest is `7684da5e3f733508fa32f750e823fcc4c09cb72af7f18863a6eaca9d034dedbd`. Later runtime provisioning and alert-reservation work are separate.

The raw wall interval is November27 17:25:33–21:22:04UTC. In particular, lane2 starts at17:26UTC and lane3 at21:07UTC despite much shorter recorded child durations. A host suspension or clock discontinuity is not independently proven. The actual timestamps and monotonic child values remain preserved; this run supplies no uninterrupted quiet-window, performance or capacity certificate.

The companion JSON binds the raw gate, owning outcome receipt, reconciliation source and per-lane timings. Full7 and earlier historical failures remain unchanged. This is local PHP/SQLite evidence, not hosted CI, native concurrency, production readiness or release acceptance.
