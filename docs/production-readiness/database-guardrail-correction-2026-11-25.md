# Database guardrail correction review

This local correction checkpoint covers health admission, index hints and evaluation connection ownership. It does not certify database grants, transport, production query plans or every relationship. Production was not modified.

`SchemaHealthInspector` now fails health admission when applied migration files are missing. MySQL requirements must be numeric versions; unknown server formats and MariaDB identities cannot satisfy a MySQL requirement merely because PDO reports the `mysql` driver. Regressions cover malformed strings and supported version suffixes.

`IndexAuditService` reads visibility, index type, direction and expression metadata. Only visible, ordinary BTREE column indexes with known matching metadata participate in prefix coverage. Functional, invisible and unsupported indexes are explicitly not assessed. Identical nonunique indexes retain one stable lexical survivor, preventing mutually removable suggestions. These are advisory hints; no DDL executes, and query-plan evidence is still required before removal.

`PredictionEvaluationRecorder` writes through the prediction's named connection. A regression reproduced a default-connection write before the fix and verifies paired rollback and an untouched default database afterward. This preserves the existing historical projection contract; it does not make every evaluation writer append-only.

Focused SQLite checks passed 26 tests with 88 assertions. An actual MySQL metadata test passed one test with five assertions, including invisible, descending and functional indexes. The later full MySQL correction checkpoint includes the corrected engine-neutral guardrail command assertions. See [checkpoint evidence](verification-correction-checkpoint-2026-11-25.json) for the full run's test-listener failures and successful scoped replay rather than interpreting that initial run as entirely green.

Hash-bound targeted receipts are in [coverage](database-guardrail-correction-coverage.csv). Relationship-audit findings are tracked separately in [the relationship review](relationship-database-tools-review-2026-11-25.md) and remain under active remediation.
