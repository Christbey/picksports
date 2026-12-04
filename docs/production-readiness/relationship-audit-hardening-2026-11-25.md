# Relationship audit hardening — November 25, 2026

This continuation fixes the verified connection/namespace/null/budget findings in the prior read-only relationship/database tooling review. It changes RelationshipInventory/RelationshipIntegrityAudit and focused tests only. SportRecordResolver, DatabaseFingerprint, SchemaHealthInspector, index tooling and database console command contracts were preserved.

## Correct identity and truthful counts

Inventory definitions now retain the resolved model connection name, including the default, and related relation connection metadata. Audit result keys are explicitly `resolvedConnection::table`; this is a deliberate service result-contract change so two schemas/connections cannot collapse into one apparently clean result. Search found only the owning tests calling the audit service in repository PHP; those expectations were updated. Operators/custom external consumers must adapt their lookups.

A foreign key whose declared foreign_schema differs from the selected connection database is now reported `unsupported_cross_schema`, complete=false and null orphan/lineage counts, before any parent query. No unqualified substitute is guessed. This is safe refusal, not newly implemented cross-schema validation. Shared lineage comparisons use portable non-equality plus both null/non-null directions; two nulls remain equal. Missing inventory tables are explicitly incomplete rather than silently omitted. Dynamic references still use fixed sport/table allowlists, never arbitrary stored table names.

## Bounded diagnostic admission

Optional inspect() budget defaults are 25 selected tables, 10,000 rows per participating table, 200 count/metadata operations, 10 seconds checked between operations and 500 ms MySQL count-statement optimizer hints. Bounds have explicit small hard maxima and unknown/invalid options are rejected. A LIMIT(max_rows+1) cardinality preflight precedes child, parent and dynamic-target scans; an oversized table returns null row_count/status=row_limit instead of presenting its prefix count as exact. Table/query/time exhaustion, missing targets, unsupported drivers and query errors return incomplete results. Only internal reason codes are emitted; raw SQL exception details are omitted.

MySQL count statements include MAX_EXECUTION_TIME, but this subtask did not run MySQL to verify actual-engine enforcement. SQLite has finite preflight/operation bounds and between-operation deadline checks; it does **not** gain an interruptible CPU deadline. Schema metadata requests are charged operations, not a universal count of every framework-internal SQL statement. The audit does not open a coherent snapshot; complete rows explicitly report snapshot_consistency=not_guaranteed. Concurrent growth after a preflight can change later scans/results. Thus this is bounded diagnostic admission and truthful incomplete reporting, not a claimed hard cross-driver wall-clock guarantee, frozen production consistency or permission to scan production.

Estimated-versus-exact DatabaseFingerprint behavior and its explicitly requested expensive exact mode remain unchanged. Nullable UNIQUE checks still describe structural constraint violations, not application-semantic null-version uniqueness; the legacy grader has its own ambiguity refusal. Resolver direct legacy lineage boundaries from the initial report were not silently redefined.

## Verification

Four initial regressions failed against the prior implementation: same-name tables on a second SQLite connection were dropped; null/known shared phases reported zero instead of two mismatches; cross-schema parents were guessed; row limits were ignored. All now pass. Additional tests cover table/query limits, missing tables, oversized parents and raw-error redaction.

Final focused run passed **52 tests / 2,073 assertions in 3.33 seconds**, zero skips, including every relationship suite plus database guardrail command and engine-version unit tests. Scoped Pint and diff checks passed. Only isolated test databases were used; no production scan, network request or external provider operation occurred. Root owns integrated/actual-MySQL verification. Exact final source/test hashes and review depth are in the accompanying ledger; source frozen after this run.

Parent actual-engine follow-up: the relationship boundary file plus three billing admission files passed 20 tests / 50 assertions on disposable MySQL (77.61 seconds, clean direct-Pest exit 0). This validates actual SQL behavior of these scoped checks; it is not a forced-timeout measurement or proof of production snapshot consistency. Evidence: billing-admission-2026-11-25.json.
