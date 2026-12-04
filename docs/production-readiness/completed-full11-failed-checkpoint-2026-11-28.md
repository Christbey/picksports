# Completed Full11 — failed checkpoint (2026-11-28)

Full11 completed all 10,147 planned identities exactly once: **10,136 passed, 11 failed, 0 errors or skips; 64,798 assertions**. Raw shard exits were `[0, 0, 1, 0, 0]`; the unchanged strict verifier exited 1 and the final gate rejected this checkpoint. The 11 failures are preserved, not reclassified. Full10 remains the latest successful integrated checkpoint.

The frozen source was `/private/tmp/picksports-merged-full-wp2k15bl`, manifest `7f75445619a00ac378891a9a4541be3cb4709c05350eac7a48b8543c66508283`, accepted96 composition. All seven recorded stability checks passed. Source stability does not turn failing tests into acceptance. Later fixture/UI candidates are excluded.

Independent failure-aware reconciliation checked exact discovery/event identities, one outcome and finish per identity, the five disjoint plans, JUnit per-class outcomes and assertions, exact 46 additions with no removals, and four unchanged interoperability identities. It does not reverse-infer arbitrary TestDox names.

- Raw receipt SHA-256: `918a987bd6cb93d34acc14601fd414b32ea16c14f9d179bcc8fe855b83f474eb`.
- Reconciliation SHA-256: `3e30f3cee84a730b3195d7e7b28ad92f54e8a90e4a79ca64eb7b1906b9dcf428`.
- Canonical outcomes SHA-256: `467fcbacba6ab66c326fdfd3a03a11df5f5d72ff4b27b6ca836cf2161997f002`.
- Failed evidence archive SHA-256: `3aa902051b33d7f8608318920c35f15615a3069468478f76deb2a226393c0749`, 60,599,758 bytes, 7,756 payloads plus manifest; independent stream readback passed.

The archive retains all 96 individual adoption receipts and 33 raw Full11 proof files. Those repairs remain individually scoped; this is not a passed integrated candidate. All **29** selected historical output files have identical path/hash maps in Full10, Full11 and current source. Earlier wording saying 31 was incorrect; two separately preserved storage route helpers had been conflated with those 29 outputs. Original scripts/receipts and the failed preflight remain unchanged.

No production, hosted CI, fleet, every-file review, performance or release certificate follows from this checkpoint or archive. No tests were rerun for reconciliation or archive verification.
