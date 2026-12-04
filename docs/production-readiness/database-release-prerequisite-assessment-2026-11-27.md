# Database release prerequisite assessment — November 27, 2026

This assessment reads existing receipts only. It performs no production/SQL probe or infrastructure change. The companion JSON binds the exact receipt hashes and migration comparison.

| Gate | Existing evidence | Remaining requirement |
| --- | --- | --- |
| Candidate migration identity | All 24 current additive migration SHA-256 values match the exact native upgrade source manifest | This comparison certifies migration bytes only, not all later app/test consumers |
| Synthetic upgrade | Private MySQL 8.4.6 measured356 history→380 ledger / 269 tables;1 test / 198 assertions,12.94 seconds at128 MiB; source/deps/env unchanged and exact shutdown | Current populated production-copy all 24 rehearsal, production DDL locks/duration/disk capacity and full-current consumers |
| Deployed ledger/files | Framework status356 Ran / 0 Pending, same sorted-name SHA as November25; all 24 local candidates absent | Does not prove full physical DDL or primary/read-PDO freshness; zero pending is not candidate readiness |
| Target column prerequisites | Current public schema command reports page_url nullable varchar(255) and NFLgame_time NOT NULL time | Pending 180 capacity / 170 nullable expansions are not production-applied; full attributes/manual drift beyond targets unmeasured |
| Physical SQL/transport/grants | Dated November25 direct SQL identity/schema and separate restored-copy TLS evidence | Current production primary identity/role, least privilege and end-to-end TLS/trust remain uncertified |
| Restore/recovery | Isolated Cloud snapshot restored356 history and applied exactly three early additive migrations; deleted with source unchanged | Not a24-migration rehearsal, PITR, accepted RPO/RTO, current app attachment or object/key/full-service restoration |
| Release/rollback | New immutable receipt/epoch history is retained with reviewed forward-only downs; no historical files rewritten | Operator-approved release/compatible app rollback and retention procedure, backup verification and recovery rehearsal remain required |
| Runtime/session/consumer integration | Scoped native concurrency/UTC proofs and synthetic preservation receipts exist | Effective production SQL session policy, configured executables/workers and fresh full-current source acceptance remain separate |

The snapshot drill's roughly 19 hours 26 minutes backup age and sampled latest 1,000 prediction links are bounded evidence, not zero data loss or complete referential integrity. Provider duplicate schema aliases and the external Cloud CLI's explicit-ID fallback remain documented constraints. Future destructive clone operations must use exact literal-resource API guards; this assessment authorizes none.

Historical cascade FKs can bypass model-only immutability; production populated duplicate/orphan rates and retention/deletion policy are not closed by synthetic schemas. No guessed cleanup/backfill/DDL repair follows from this review. Forward-only migration refusal preserves history but does not itself prove a deploy rollback safe. Synthetic MySQL 8.4.6 behavior is not a production 8.4.7-7 throughput/fleet guarantee.

The24-migration hash comparison and measured upgrade proof remain valid scoped evidence. They do not justify activation of currently disabled Elo/provider/managed capabilities or an overall production-readiness certification.
