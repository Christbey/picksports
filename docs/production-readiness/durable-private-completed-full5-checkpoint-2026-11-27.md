# Durable private checkpoint after completed Full5

Created 2026-11-27T16:00:16.059763+00:00. This is a local recovery archive, not a release or production-readiness certificate.

- Archive: `/Users/bey/Herd/github/picksports/outputs/production-readiness/private-checkpoints/accepted-private-candidate-20261127T160014Z.tar.gz`
- SHA-256: `d1d4cf062d3f73a2a648f0ce06ffa1cb63700d77cd210276363ccfd1aa871dbf`
- Size: 49,503,091 bytes; 6,637 selected source files,206 client assets and indexed adoption/verification evidence; 6,932 archived entries plus the internal checkpoint manifest.
- Internal manifest SHA-256: `2122cf9d33ff7824f02efa9aa8f62272bc88619e0a951fba1d5faf248a4f48a9`.
- Archive directory0700 and archive0600; every archived file/hash and the manifest were fully read back. Source, assets and included evidence remained unchanged during preservation. Prior archives and receipts remain retained.

The archive contains current accepted private source (including P2, generic/period9 and CFB11), indexed adoption receipts, and completed Full5 raw catalogs, canonical events, JUnit, logs, receipt, gate, reconciliation and harness scripts. Real environment/credentials, runtime/customer storage, dependencies, private Git and unadopted sibling prototypes are excluded. The32 proof files are explicitly allowlisted; Python runtime evidence consists of hashes, not copied dependencies. This is not a general secret-scanner certificate.

Full5 remains **9,555 passed,1 failed,0 skipped**,61,712 assertions and9556 exact planned identities. Its strict gate remains `accepted=false`. Later accepted repairs are a different combined source epoch and have not been relabeled as a passing Full5. The newly published documentation receipt itself is outside the archive to avoid a self-referential hash.

Restore only after inspecting the internal manifest and intended source; recreate dependencies from locks. Do not overwrite a dirty workspace or deploy automatically from this archive.
