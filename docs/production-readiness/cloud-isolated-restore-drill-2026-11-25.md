# Cloud isolated restore and upgrade rehearsal — November 25, 2026

**Completed and cleaned up.** One temporary cluster was restored from an existing production snapshot, verified over authenticated TLS, upgraded using exactly three reviewed additive migrations, and deleted. The original cluster's configuration/schema IDs and production environment/deployment/attachment matched their before-drill baseline. No production migration, configuration change or application attachment occurred. No sports/AI provider request, application queue job, customer-row export, SQL dump or credential disclosure occurred.

The dates in this title use America/Chicago. Infrastructure timestamps below are UTC (November 26 UTC was still November 25 Central). [Redacted evidence](cloud-isolated-restore-drill-2026-11-25.json) contains IDs, hashes, timings, aggregate checks and caveats, with no connection credentials or hostnames.

## Source and isolated destination

| Item | Evidence |
| --- | --- |
| Protected source | db-a280d080-a70b-4a0d-88de-ce496ac6753f; only preexisting cluster |
| Selected available snapshot | db-snapshot-a34ea2d9-08b3-4fb2-8219-fff6ec2048bd; created November 25 04:35:49 UTC |
| Temporary copy | db-a35043dd-ff38-438a-9240-afc5cee6b225 / picksports-drill-20261125-r1 |
| Copy creation | November 26 00:01:53 UTC / November 25 6:01:53 p.m. Central |
| Resource shape | mysql-pro-4gb, 27 GiB; equal to source bound |
| Provisioning | First observed available after approximately 5 minutes 55 seconds |
| Final cleanup verification | November 26 00:17:42 UTC / November 25 6:17:42 p.m. Central |
| Total create-attempt to cleanup | 949.6 seconds, approximately 15 minutes 50 seconds |

The source snapshot was approximately 19 hours 26 minutes old at copy creation. This proves recovery from that selected daily snapshot, not zero data loss, PITR or an accepted production RPO. [Official restoration guidance](https://laravel.com/cloud/docs/resources/databases/laravel-mysql.md#restoring-from-backups) specifies a new cluster preserving the original; the [restore API](https://laravel.com/cloud/docs/api/database-restores/create-a-database-restore.md) likewise creates a new resource. Source UUID, all preexisting UUIDs, exact copy name, region, resource size and schema relationships were checked before mutations.

The copy inherited a public endpoint and scheduled-backup settings. Temporary exposure under the same platform authentication policy was explicitly admitted by the parent; authentication metadata was non-null. The copy's credentials were captured only in process memory/child environment and never written or printed. Credential regeneration versus preservation was not established and is not assumed. Neither app environments nor workers/schedulers were attached to the copy.

## Restore verification and provider metadata anomaly

Cloud control-plane metadata exposed through the installed CLI listed **four schema records representing two physical schema names**: two distinct new alias IDs for each name. All four IDs were disjoint from source schema IDs. Initial unique-control-plane-schema admission therefore refused before SQL. The parent then explicitly allowed read-only physical-schema validation, without choosing an arbitrary alias or repairing metadata.

Native MySQL used `--no-defaults --no-login-paths`, an endpoint hash disjoint from both source endpoints, `VERIFY_IDENTITY`, and an explicit system CA bundle. Exact-name binary comparison in information_schema confirmed **one physical primary schema**, followed by an explicit USE of that validated physical name and bounded read-only transactions. Both transactions closed normally. No weaker TLS retry was used.

Verified restored state:

- MySQL 8.4.7-7; **241 tables**.
- **356 migration names exactly matched** the parent's production manifest; ledger SHA-256 `5269d8af34b73e19cd0efb0352e972033cd2e2d296208a4bd98f886ab6624379`.
- **26,349 canonical sport events**, **84,717 canonical prediction rows**.
- Latest-1,000 prediction/event relationship sample had **zero orphan references**.

These counts and sample checks establish bounded data-recovery evidence, not integrity of every application row or every external object. The duplicate API aliases remain a provider/control-plane anomaly; application attachability was not certified. No alias-repair operation was performed.

## Three candidate migrations on the copy only

After the read-only gates passed, the parent explicitly authorized the following hashed worktree files, and no others:

1. `2026_11_25_010000_add_atomic_mode_to_api_idempotency_keys`.
2. `2026_11_25_010000_create_calculation_run_attempts`.
3. `2026_11_25_020000_reconcile_futures_snapshot_indexes`.

A local uncached Laravel bootstrap used an empty private environment-file directory and a resolved-connection guard after LoadConfiguration but before RegisterProviders. Hardcoded validated clone ID/host/schema hashes, metadata-derived user hash, empty DB_URL and explicit CA/verification were required. HTTP stray-request prevention and a queue fake were installed after RegisterProviders and before BootProviders; mail/cache/session and telemetry/research/review/scheduler settings were isolated or disabled. Credentials existed only in the child process environment/memory. The Laravel migrator ran precisely the three absolute source paths with source hashes checked before bootstrap and immediately before execution. Process budget was 300 seconds.

The pre-DDL duplicate snapshot-key aggregate was bounded to five seconds and passed. Result: **359 migrations, 242 tables**, exactly the three expected ledger additions, no extra migration. Existing event/prediction/futures/idempotency row counts were unchanged. The attempt table was empty, legacy execution markers were NULL, and all twelve required futures index contracts—including unique snapshot key—were present. No application job or Laravel HTTP request was dispatched.

**Limits:** futures snapshots and idempotency rows were both zero in this backup. Populated duplicate rejection and populated legacy-marker preservation therefore rely on the separate disposable/synthetic MySQL regression evidence, not this restore. The rehearsal did not run forecast generation, approvals, model services, paid providers or a production deployment.

## Cleanup and preserved source

Immediately after postconditions passed, the executor freshly verified the exact copy ID/name/creation, disjoint schema IDs and original production attachment, then performed one deletion while the copy still existed. Delete command exit was zero, including cleanup of its duplicate schema records. The complete API cluster list afterwards contained exactly the original baseline ID set: only the source, available. Source configuration SHA-256 stayed `7cfbc8336efbbf506cbeda89194ae25c81294912a5672f82be4b5da31fd1924d`; both source schema IDs and production environment/schema/deployment identifiers were unchanged. No blind deletion retry occurred.

The exercise remained within the 30-minute provisioning and two-hour total limits and source-sized resource bound. An illustrative compute/storage calculation is approximately **$0.02** for the measured lifetime using [published pricing](https://laravel.com/cloud/docs/pricing.md#laravel-mysql). Actual billing, inherited/grandfathered pricing, possible backup charges and taxes were not reconciled. The conservative review budget was $1, not a platform-enforced cap. No extra active resource remained in the API list.

## OQ-22 — critical external CLI resolver fallback (not patched)

An additional **read-only** post-deletion `cloud database-cluster:get DELETED_COPY_ID` unexpectedly exited zero and returned the sole remaining **production source ID**. No mutation followed. Installed CLI v0.6.0 source explains the behavior: `DatabaseClusterResolver::from()` falls back from a failed explicit lookup to `fromInput()`, which auto-selects a sole cluster; the generic resolver catches all lookup exceptions. The same resolver is used by mutation commands.

This is outside the application repository. The CLI installation was not edited, upgraded or patched. The actual one-time copy deletion occurred while its fresh metadata still matched the exact new ID, and complete before/after ID/configuration proofs establish that production remained intact. **That observation does not make the high-level command safe for future destructive use.** A preflight GET outside the command has a time-of-check/time-of-use gap; if the copy disappears before a later delete resolves it, a blind retry could select production.

Future destructive operations must bypass the interactive/fallback resolver and construct strict literal-UUID API/SDK requests. Inspected installed request classes use exactly:

```http
DELETE /api/databases/clusters/{validated_new_cluster_uuid}/databases/{validated_new_schema_uuid}
DELETE /api/databases/clusters/{validated_new_cluster_uuid}
```

`DeleteDatabaseRequest(clusterId, databaseId)` and `DeleteDatabaseClusterRequest(clusterId)` construct those endpoints directly, without name lookup. Require immutable new-resource UUID guards and parent-child membership, never substitute a sole existing cluster, and treat 403/404/timeout as explicit states rather than resolving a different resource. The SDK connector throws on failed responses; callers must not add fallback resolution. Do not issue another CLI delete for the already removed copy. Missing-ID CLI GET is **not** valid deletion-status proof; the full API list with exact returned IDs is the closure evidence here.
