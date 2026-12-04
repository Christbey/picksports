# Isolated Cloud recovery rehearsal plan — November 25, 2026

Status: **executed as an isolated rehearsal and cleaned up**; see the [drill evidence](cloud-isolated-restore-drill-2026-11-25.md). Production was not migrated or reconfigured. A critical installed-CLI resolver fallback was discovered after deletion (OQ-22); future mutations must use strict literal-UUID API/SDK requests, as corrected below. The CLI itself was not patched. This plan does not infer undocumented platform defaults.

## Verified source and recovery input

Read-only Cloud CLI metadata identifies one existing cluster:

| Field | Verified value |
| --- | --- |
| Source cluster | `db-a280d080-a70b-4a0d-88de-ce496ac6753f` / picksports |
| Type / region / status | laravel_mysql / us-east-2 / available |
| Compute / allocated storage | mysql-pro-4gb / 27 GiB |
| Public endpoint | Enabled (`is_public=true`) |
| Automatic snapshots / retention | Enabled / 7 days |
| Snapshot inventory | 24 available: 7 recent daily snapshots and 17 older manual snapshots |
| Selected latest snapshot | `db-snapshot-a34ea2d9-08b3-4fb2-8219-fff6ec2048bd` |
| Snapshot creation | 2026-11-25 04:35:49 UTC; November 24 at 10:35:49 p.m. Central |
| Production application environment | `env-a27d3483-e0d2-445f-9993-e61fffd04683` |
| Attached production schema | `db-schema-a280d080-d0c3-46af-abec-0a3a02ecd3a9` |

These observations establish an available recovery input, not successful recoverability, PITR, zero data loss or an accepted production RPO/RTO. The parent's independently collected live schema baseline is 241 tables / 356 migrations; snapshot contents must be measured rather than assumed to match the later live baseline.

## Destination guarantee and installed client

Official [Laravel MySQL restoration guidance](https://laravel.com/cloud/docs/resources/databases/laravel-mysql.md#restoring-from-backups) states that restoration creates another cluster and preserves the original. The [restore API](https://laravel.com/cloud/docs/api/database-restores/create-a-database-restore.md) creates a new resource from a name and snapshot identifier; it has no existing-destination selector. Required permission is database_cluster.create.

Installed CLI v0.6.0 source agrees: DatabaseRestoreCreate sends CreateDatabaseRestoreRequestData to POST `/databases/clusters/{source}/restore`, with `name` and `database_snapshot_id`. It returns a DatabaseCluster DTO. Its local tests cover noninteractive snapshot restoration. No create command was invoked to test this path. The current installed Form implementation initializes validation state, so a historical older-version form exception is not assumed to apply.

## Exact proposed creation and admission

First re-read source identity, the entire current cluster ID set, selected snapshot status and environment/schema attachment. Refuse a stale/missing recovery input or name collision. Proposed unique destination name: **picksports-drill-20261125-r1**.

```http
POST /api/databases/clusters/db-a280d080-a70b-4a0d-88de-ce496ac6753f/restore
Content-Type: application/vnd.api+json

{"name":"picksports-drill-20261125-r1","database_snapshot_id":"db-snapshot-a34ea2d9-08b3-4fb2-8219-fff6ec2048bd"}
```

Use the existing authorized API/SDK client, with a literal validated source UUID and no resource resolver. The actual drill used one CLI restore while the source existed and matched fresh guards; that historical success does not authorize fallback-capable future mutations. The executor keeps private authentication in the existing approved credential mechanism, without shell tracing, verbose HTTP, environment dumps or credential output. Record the returned ID immediately. Before any action on that ID, require all of:

- Exact planned name and expected us-east-2 / laravel_mysql identity.
- ID differs from the source AND every ID in the complete pre-creation cluster list; never infer an ID from name/prefix alone.
- Creation time is within this rehearsal; schema IDs belong to the new cluster and are disjoint from protected source schema IDs.
- Compute/storage do not exceed source shape (4 GiB RAM / 27 GiB allocated storage); otherwise stop validation and clean up the verified new resource.
- Original environment remains attached to its original schema. No environment/app attachment, redeploy, runtime flags, queue workers, scheduler, email, AI or sports/provider processes are created or pointed at the copy.

The API accepts no restore-time configuration override. **Public endpoint inheritance/default, credential regeneration versus preservation, and final inherited compute/storage are not guaranteed in the inspected official contract.** Public endpoint and credentials must be inspected on the copy. Do not claim that the restored copy starts private or has random fresh credentials. If private-at-creation is mandatory, the documented API cannot establish that requirement; do not execute without a platform guarantee. Do not rotate production credentials to solve clone isolation.

## Bounded validation and data handling

Proposed bounds: one restore attempt; maximum 30 minutes provisioning, polls at 15–30 second intervals; maximum two hours from creation to completed cleanup. No unattended automation or open-ended retry. Executor owns cleanup through the active task. If provisioning fails or times out, inspect/delete only the positively identified new resource and record its terminal state.

Before validation, prefer disabling public ingress on the validated copy if it was inherited. Validate through an approved private route using raw PDO/MySQL, never a normal application/test worker configured with restored customer data. If a temporary public endpoint is necessary, it is a separate explicit copy-only exposure decision: require authenticated TLS, minimum duration and secret handling without saved plaintext credentials. Actual connection values remain private. Compare credential identity privately; if copied/unknown credentials conflict with the chosen isolation policy, stop and clean up rather than rotate a source key.

Open a read-only transaction against the verified new endpoint and emit only aggregates/hashes: server/schema identity, table count, migration count/names, schema fingerprints and a few predeclared canonical/event/market/assessment relationship checks. Do not export user/customer rows, execute restored queue rows, invoke a web app, send mail or start schedules. Validate source attachments unchanged before and after. A restored snapshot may legitimately predate later production rows or migrations; do not make source writes to force equality.

A later candidate-migration upgrade rehearsal on the copy requires a separately reviewed exact migration list, target assertion and fake/disabled external work. It is not part of the initial read-only recovery check and must never run against the source. Successful recovery timing, snapshot age and validation limits become evidence; they do not establish zero-loss recovery or every external object reference.

## Cost and cleanup

[Official pricing](https://laravel.com/cloud/docs/pricing.md#laravel-mysql) bills awake MySQL compute per second and storage continuously. Its Pro 4GB example uses $0.07143/hour; US storage is $0.10/GB-month. At that illustrative rate, two hours plus 27 GiB storage is approximately $0.15, excluding any additional backup usage and taxes. Source uses an existing size identifier; **the exact inherited/grandfathered rate is not verified**. Proposed conservative review budget is $1 and two hours; this is an execution bound, not a platform-enforced spending cap. Confirm the actual clone shape/rate before permitting a larger or longer experiment. Do not resize the source or create extra snapshots to support this drill.

Before cleanup, re-read NEW_ID and assert exact name, creation time, disjoint IDs/schema relationships and no application attachment. Then delete only that ID:

```http
DELETE /api/databases/clusters/{validated_new_uuid}/databases/{validated_new_schema_uuid}
DELETE /api/databases/clusters/{validated_new_uuid}
```

Use direct `DeleteDatabaseRequest(clusterId, databaseId)` and `DeleteDatabaseClusterRequest(clusterId)` request classes, or equivalent exact API endpoints; do not call the fallback resolver. The installed high-level delete command first resolves a cluster and then deletes its schemas/cluster. Its resolver can silently substitute the sole remaining production cluster when an explicit ID is missing. A preflight GET outside that command does not close the TOCTOU race. Never blindly retry a delete after the copy has disappeared. Strict parent/child UUID checks are essential. A source ID, preexisting ID, name-only resolution, shared source schema ID or unknown attachment is an unconditional stop. Bound the delete request and then use exact-ID API responses or a complete API list with returned-ID comparison (not missing-ID CLI GET) to prove NEW_ID absent/deleted and source still available with its original environment attachment. Preserve redacted timings/results, not clone credentials or copied customer data. A failed cleanup remains an unresolved active-resource incident, not a successful drill.

## Production endpoint/TLS interpretation

Read-only cached-config/DNS command `comm-a3504152-0f0f-431c-9d10-dd5d31427b8d`, completed at 2026-11-25 23:54:46 UTC, opened zero SQL connections and did not bootstrap the application. Running DB_HOST SHA-256 is `b690e2803779dbde3b7c1fb175fcd5101a192727a38aed25a72548319d0e1762`; the advertised cluster connection hostname hash is `8a6d431a94776a63febe0351a969d2e07fe7cf4a8ec77f8685547f9f59149a37`. They differ. Running DNS resolved three IPv4 addresses, all nonpublic. Transport is TCP and configured CA is absent.

This supports a private app-side endpoint distinct from the advertised external endpoint; public access being enabled does not mean the app uses it. [Official TLS guidance](https://laravel.com/cloud/docs/resources/databases/laravel-mysql.md#laravel-mysql-ssl-connections) describes TLS on public client-to-proxy traffic and an unencrypted private proxy-to-backend leg. Therefore the parent's empty SQL-session cipher does not establish public plaintext exposure. Actual app client-leg TLS is not certified by these hashes. Public-client validation requires VERIFY_IDENTITY with an explicit system CA bundle; no weakened fallback should be used.

Source CLI GET requests succeeded with existing saved authentication. A separate raw API GET attempt returned 403; it was not interpreted as missing data or bypassed. No restore or resource mutation was attempted. Redacted endpoint metadata is retained in temporary hash-only artifacts for the parent; no hostname or credential was printed.


## OQ-22 follow-up: external CLI remains unpatched

After the rehearsal copy was removed, read-only `cloud database-cluster:get DELETED_COPY_ID` exited zero and returned the production source ID. No mutation followed. Installed v0.6.0 `DatabaseClusterResolver::from` falls back to `fromInput`; a sole cluster is auto-selected after the generic resolver catches lookup failures. This is a critical external tooling risk, outside the application repository. Exact response-ID checks mitigated the actual one-time execution, but do not make a later fallback-capable mutation safe across a resource-disappearance race. Future operations must use the direct literal-UUID request shapes above, fail on 403/404/timeout, and never resolve a replacement resource. No CLI installation, credential, production configuration or global tool source was changed.
