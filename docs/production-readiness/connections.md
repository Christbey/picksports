# Connection and infrastructure certification

Updated November 25, 2026, America/Chicago. This register contains configuration ownership and verification requirements, never credentials. Cloud control-plane metadata and public health were checked November 24; bounded read-only SQL identity/migration/schema checks were completed November 25. A resource association or successful SQL read does not certify every connection, grants, transport, fresh data or functioning workers.

## November 24 control-plane baseline

Observed November 24 at approximately 5:40–5:43 p.m. Central:

| Item | Read-only observation | Limitation |
| --- | --- | --- |
| Public health | `https://picksports.app/up` returned HTTP 200 | Does not establish database, scheduler, queue, provider or evidence readiness. |
| Environment | Laravel Cloud `production`, ID `env-a27d3483-e0d2-445f-9993-e61fffd04683`, branch `main`, status `running` | No settings or deployments changed. |
| Active deployment | `depl-a34a202a-1759-4702-909e-da7fa99ef9cd`, successful | This is not the reviewed local worktree. |
| Active commit | `611581146f240c5e038d47a8faa76bd08b0c0c22` | Deployment completed November 22 at 4:48:21 p.m. Central. |
| Runtime metadata | PHP 8.5, Node 24, push-to-deploy enabled | Exact installed package/runtime behavior still needs candidate certification. |
| Database association | Schema `db-schema-a280d080-d0c3-46af-abec-0a3a02ecd3a9`, named `production`, cluster `db-a280d080-a70b-4a0d-88de-ce496ac6753f` | Control plane reports `laravel_mysql`, available, `us-east-2`. No successful SQL identity/grants/TLS verification result was captured. |
| Cache association | `cache-a2990ff6-810a-45dd-87f5-dec6b7f714fd` | Association only; no Redis authentication/lease/latency test. |
| App instance | `App`, one minimum/maximum replica, scheduler flag true | Scheduler presence is not proof of completed scheduled jobs. |
| Bulk instance | `Bulk sync`, one minimum/maximum replica, scheduler flag false | Instance existence is not proof of queue consumer commands or job completion. |

Cloud CLI reads selected allowlisted fields using the existing authorized token mapped privately to `LARAVEL_CLOUD_TOKEN`. Full environment variables, connection credentials, logs and raw customer data were not requested. Instance metadata returned empty `backgroundProcessIds`; do not infer worker absence or health from this field alone. Inspect the actual background-process API and hosting worker configuration before signing off queues.

A November 24 bounded direct-PDO probe was submitted, but its streamed response was not captured successfully and history retrieval failed. That attempt is retained as historical access/debugging evidence, not successful verification. The November 25 probes below used explicit command IDs and separate receipt retrieval to close the SQL metadata evidence gap.

## November 25 SQL and schema observations

A later read-only archive-format observation resolved the same environment to deployment `depl-a3506f12-cb28-49fb-9b6b-b1563c515be1`, succeeded commit `9f6fdfccb38282c97d41179ea811f94d5bf4b2a4`. The ledger still contained 356 migrations, with migration-name fingerprint recorded in the [stored-format evidence](stored-provider-format-evidence-2026-11-25.md). The November 24 identity above and earlier schema/restore observations remain dated historical evidence; they must not be presented as certification of this newer release. This review did not deploy that release. One bounded CFB object read verified its stored hash and label/type layout; no provider refresh or production write occurred. Other sports' matching archive evidence and candidate parser replay remain unavailable/unexecuted.

All three commands loaded deployed configuration privately without application/provider bootstrap, verified production environment/host identity, opened a direct PDO read-only transaction, read bounded metadata and closed the transaction. They did not query customer or sports record data, refresh a provider, or change production settings/schema.

| Evidence | Verified result / limit |
| --- | --- |
| `comm-a3503bf2-57e9-4410-87f2-ad14ab6966d0` | Schema `production`, MySQL `8.4.7-7`, session timezone `SYSTEM`, 356 migration rows and 241 tables. Account identity was hashed; raw credentials/account names/grant statements were not exported. An `ALL PRIVILEGES` string was not present; this does not prove read-only grants. |
| `comm-a3503d85-ffb5-4e89-8d9f-97d850d39563` | Column/index/FK/table hashes: 234 shared tables exactly matched the restored disposable schema. Candidate attempt table/API marker are expected differences. Remaining six table differences received targeted inspection. |
| `comm-a3503ec8-a91b-4d8f-a275-33d64a051906` | Detailed metadata distinguished retained FK names/redundant indexes from missing futures snapshot uniqueness/query indexes. See the [continuation record](continuation-2026-11-25.md). |
| Transport | Configured TCP, no CA option, empty backend `Ssl_cipher`. Endpoint-role command `comm-a3504152-0f0f-431c-9d10-dd5d31427b8d` found a different hostname from the advertised public endpoint, resolving only nonpublic IPv4 addresses. [Cloud documents proxy TLS termination and a separate private backend leg](https://laravel.com/cloud/docs/resources/databases/laravel-mysql.md#laravel-mysql-ssl-connections). Do not infer public plaintext exposure from the backend cipher; full client-leg/trust certification remains separate. |
| Source history | Recovered 13 missing applied migration files byte-for-byte from deployed commit `61158114`; [hash manifest](restored-production-migrations-2026-11-25.json). These are existing production history, not new migrations to apply there. |

Local integration used a separate socket-only MySQL `8.4.6` instance with networking disabled, private owned temporary directories and a schema-restricted `picksports_test` user. These local credentials are disposable fixtures, not production access. The native export/import rehearsal restored synthetic data in a second isolated schema; a real isolated Cloud snapshot restore was subsequently completed and its temporary clone deleted. See the [drill record](cloud-isolated-restore-drill-2026-11-25.md). PITR, agreed RPO/RTO, object/key recovery and full application attachability remain open.

## November 25 background-process inventory

Read-only `instance:list` and actual `background-process:list` calls now resolve the previously ambiguous empty instance `backgroundProcessIds`. The App instance lists no background processes; Bulk sync lists two configured custom worker processes. Privately parsed commands report:

| Configured worker | Connection / queue | Processes | Timeout / attempts / backoff | Memory / recycle |
| --- | --- | --- | --- | --- |
| `process-a2c36bef-e013-47c9-aac7-123d2d63202f` | Redis / `sync` | 1 | 1800 seconds / 3 / 30 seconds | 768 MB / 100 jobs or 3600 seconds |
| `process-a2fe178e-c1f6-45db-8b54-4145562d7909` | Redis / `default` | 1 | 120 seconds / 3 / 15 seconds | 384 MB / 500 jobs or 3600 seconds |

These settings match the repository's default/sync worker contracts. No dedicated `nba-sources` process appears in either current instance process list; its activation remains gated. The App instance scheduler flag remains enabled. Commands, environment variables and credentials were neither printed nor saved: the [redacted receipt](worker-inventory-2026-11-25.json) retains command hashes and recognized fields only. No resource or setting was changed.

Control-plane configuration is not proof of OS process liveness, worker release freshness, Redis authentication/redelivery, completed-job heartbeat, scheduler completion or configured-versus-running equivalence. Those remain operational acceptance requirements. No test job, provider refresh, queue mutation or restart was performed to obtain this inventory.

## Required certification by connection

| Connection / integration | Owning source | Required evidence before sign-off |
| --- | --- | --- |
| Primary SQL | `config/database.php` (`DB_CONNECTION`, `DB_URL`, `DB_*`, `MYSQL_ATTR_SSL_CA`) | Expected deployment/schema identity, actual engine/version/SQL mode/timezone, authenticated account/grants, verified transport/TLS, read/write separation, query timeout and recovery. Never point tests at this connection. |
| NBA snapshot SQL | `config/database.php` (`NBA_SNAPSHOT_DB_*`, URL and CA) | Whether enabled; independent target identity and age; host/credential fallback behavior; isolation from live production; least privilege. Snapshot is not current production evidence. |
| Redis/cache | `config/database.php`, `config/cache.php` | Actual backend/endpoint identity, authenticated TLS, prefix/isolation, TTL/lock/eviction semantics, connection errors and recovery. Avoid destructive flushes. |
| Queue and failed/batch job stores | `config/queue.php` | Actual database/Redis connection, every queue and worker command, job/worker timeout and reservation lease, retries/backoff, dead-letter handling, process recycle and oldest-job alarms. Desired contracts do not provision workers. |
| Sessions | `config/session.php` | Actual store, shared replicas, secure/SameSite/domain cookies, TTL/revocation behavior, login/logout and cross-origin standalone access. |
| Files and archives | `config/filesystems.php`, asset/archive consumers | Actual disks/buckets, region, least-privilege grants, encryption/retention/public access, signed URL expiry, put/read/hash/delete behavior in an isolated prefix, archive restore. |
| Mail/SMS/push | `config/mail.php`, `config/services.php`, notification configuration | Sender/domain identity, provider credentials stored securely, sandbox delivery, unsubscribe/consent, retries/deduplication, failure reporting; no live customer messages. |
| Passport/Sanctum/Fortify/OAuth | `config/auth.php`, corresponding auth configs, `config/services.php`, providers | Stable shared Passport keys and APP_KEY compatibility; scopes/expiry/revocation; Google callback and cookie origins; disabled-provider behavior; no printed keys. |
| Billing | Cashier configuration, billing controllers and webhook routes | Correct test/live environment, configured product/price identity, signature validation, provider idempotency and replay/order handling; sandbox purchase/refund/cancel flow. |
| AI and research | `config/ai.php`, `config/services.php`, sport/research configs | Enabled feature flags, model/client identity, quotas/spend reservation, timeouts, fail-closed provenance, deadlines, deduplication and provider response recovery. No paid call as a connectivity probe. |
| ESPN and structured acquisition | `config/espn.php`, provider clients, NBA injury/source configs | Existing schedule/consumer, allowed hosts, response schema/pagination and completeness receipts, original source time versus fetch/cache time, errors/throttle and cost bounds. |
| Odds and other sports providers | `config/services.php`, sport clients, provider-data config | Exact configured credential key/reference, allowed capabilities, quota/cost, timestamp/market/season coverage, cached observations and failure states. Avoid forced refresh as a health check. |
| Weather and other public context | `config/services.php`, owning clients | Host/path restrictions, timezone/location identity, stale-cache/failure behavior and observation time. |
| Monitoring and heartbeat | monitoring/alert config, `config/services.php` heartbeat keys | Completion rather than dispatch heartbeat, alarm route/operator, redaction, log retention and isolated alert exercise. |
| ML artifact/runtime | `ml/`, sport inference services, deployment build commands | Exact artifact hash/schema/release, Python executable and dependency locks, load/inference canary without external acquisition, explicit failure/degraded mode. |

The generated [configuration register](configuration-register.csv) lists literal environment references in `config/*.php`, whether each appears in `.env.example`, and explicitly leaves live verification unverified. Missing example entries are not automatically defects: classify required, optional/defaulted, disabled, obsolete and platform-injected settings. Dynamic keys and non-config operational settings require source review as well. Do not populate the register with actual values.

## Safe SQL verification and documentation updates

Follow [production access](../operations/production-access.md) to identify the current Cloud environment. The generic SSH tunnel in [database access](../operations/database-access.md) must not be treated as the active Cloud connection simply because an old Forge host accepts connections. Use an infrastructure-approved Cloud read-only path and document credential storage by reference.

Before application queries, verify database/server/version/account identity, required TLS and grants. Use a read-only transaction for bounded metadata/aggregate inspection and close it promptly. A read-only transaction is not a replacement for least-privilege grants. Record migration fingerprint, table/index/FK compatibility, storage headroom, duplicate/orphan aggregates, stuck leases and publication/grading coverage; keep personal records and raw payloads out of reports.

SQL identity and bounded schema metadata now have dated verification. Least-privilege grants, the full transport/trust path, Redis authentication, actual worker commands, mail/billing/auth provider connectivity, object/key restoration, PITR and full application recovery remain **uncertified**. The isolated database snapshot restore is bounded partial evidence, not closure of those gates. The full [scope of work](scope-of-work.md) includes these release gates. Any inability to authenticate is an access failure requiring follow-up, not proof that the database or records are missing.

For each completed verification, append date, environment/release, connection purpose, owning config keys, approved secret reference, transport/permissions result, bounded method/query IDs, side effects, failure behavior, recovery owner and evidence location. Keep generic operating instructions in the owning current runbook and link dated evidence here.

## November 26 production runtime continuation

A later [bounded read-only runtime check](production-python-runtime-metadata-2026-11-26.md) verified active deployment `depl-a3520bf3-045b-49e3-8fac-8bc491150648`, commit `dcafb6193efdbff2e84b7df0f930547fc4578c57`, succeeded November26 at21:18:18UTC, for the verified production environment/domain. The November24 table above remains a historical observation, not the current release identity. This deployed commit is distinct from the reviewed dirty candidate.

The checked default interpreter `/usr/bin/python3` is CPython3.12.3 on Linux aarch64. Its distribution metadata did not contain the MLB/NFL packages or the queried scientific dependencies. This is a default-interpreter distribution-metadata verification gap, not proof that the app's effective interpreter, an override/venv or every worker lacks them. Allowlisted build/deploy/background-command metadata supplied no direct Python configuration evidence; it does not resolve shell indirection or prove OS worker liveness. Effective application runtime and candidate installation/inference on Linux remain unverified. No dependency install, model import/load/fit, deployment, provider call or application-setting change was performed.


## Later read-only migration and column observations

The [production migration-status receipt](production-migration-status-2026-11-26.md), observed November 27 at 05:30 UTC, reports 356 applied migrations and zero pending migrations for the deployed release. All 24 local candidate migration files were absent from that deployed status. This does not establish that the candidate migrations have been deployed or certify actual DDL, grants or transport.

The [bounded column observations](production-column-prerequisites-2026-11-26.md), observed November 27 at 05:42–05:43 UTC, show deployed `submissions.page_url` still nullable VARCHAR(255), and `nfl_games.game_time` still nonnullable TIME. These are deployed-framework metadata observations, not certification of the candidate schema or physical primary identity. No production migration or schema mutation was performed.


## November 27 private candidate configuration review

Seven complete configuration files were read on the private integrated candidate: database, cache, filesystems, session, logging, services and mail. Their exact source hashes are in [the coverage receipt](connections-current-config-coverage-2026-11-27.csv). This is source review; it did not read live credentials, resolve effective production values, contact an endpoint or certify a connection. No runtime configuration was changed.

The primary MySQL and MariaDB definitions enable strict mode and configure a CA only when supplied; the PostgreSQL definition defaults to `prefer`. Supported definitions are not proof that those engines are supported by every application integrity protocol. The NBA snapshot definition independently names its database but falls back to the primary host and credential references; require explicit target and privilege isolation before using it as an independent snapshot. No read replica is declared in these source definitions. Redis default and cache stores use separate database-number defaults; that is configuration intent, not backend isolation proof.

The default cache and session drivers are database-backed unless overridden. Redis cache locks default to the default Redis connection, while values default to the cache connection. The optional cache failover ends with an in-process array store; it must not be treated as evidence of shared cross-worker lease authority. Session cookies default to HTTP-only and SameSite lax, with the secure flag environment-dependent. Effective HTTPS/proxy behavior and domain compatibility remain release acceptance checks.

The local/public/general S3 disks return failure rather than throwing by default. Dedicated ML and provider disks throw, use private visibility, and local private file/directory modes are 0600/0700. Only `storage/app/public` is in the declared public storage symlink. Disk definitions alone do not establish bucket ACLs, encryption, successful writes, object immutability or restored archives.

Mail defaults to the log transport and an example sender. Its optional failover can end in the log transport; a successful send call is not proof of delivery. SMTP and Mailgun have configured ten-second defaults; other transports need their effective client behavior checked separately. Default application logs use a single file; daily rotation is available but not the default. Retention, secret redaction, log shipping and delivery alarms require effective configuration and consumer review. Heartbeat configuration discovers matching environment key names; presence of a URL does not establish task completion. Provider, OAuth, push and notification settings contain credential references only; none was exercised by this review.


## November 27 configured ML runtime follow-through

The [cached-configuration and interpreter checks](production-effective-ml-runtime-2026-11-27.md) now bind the default command-run context more precisely: both configured sport commands resolve system Python3.12, package source/locks are present, and six scientific dependency modules/distributions were not discoverable in the isolated checked interpreter. Production identity and unchanged deployment were verified before/after; no application/provider/SQL/model mutation occurred. This narrows the earlier default-interpreter uncertainty but does not certify actual worker environment, importability or fleet parity. Reproducible Linuxaarch64 provisioning and an isolated real CLI/numeric canary remain release gates.


## November28 read-only connection and migration check

The [dated metadata addendum](production-connection-migration-addendum-2026-11-28.md) records a successful bounded direct-PDO read through existing authorized Cloud access at06:18:40UTC. Authenticated API credentials were unavailable; no credentials were minted. Environment/deployment/domain identity matched before and after, with production still at `dcafb6193efdbff2e84b7df0f930547fc4578c57`. The probe used cached configuration without application/provider bootstrap and closed its read-only transaction.

Production reports MySQL8.4.7-7,241 tables and356 applied migrations. All356 names exist in the private candidate; exactly28 additional candidate migrations remain unapplied. The addendum binds their source hashes and the ordered production-ledger fingerprint. This is metadata and upgrade planning evidence, not populated-upgrade, grants, transport, worker, provider, recovery or release certification. No production schema/settings/data changes were performed. The small stored WCBB sample supplied no explicit period-duration labels; clock-format correctness remains a separate review question.


## November28 configured worker observation

The [09:28 UTC read-only control-plane observation](production-configured-workers-2026-11-28.md) confirms the unchanged deployment and the two configured single-process Bulk sync workers (default and sync), with App scheduler enabled. No dedicated nba-sources process appears in either configured list. Configuration remains distinct from actual process liveness, running release, queue delivery, transport/authentication and recovery; those checks are still open. No application command, queue mutation or configuration change was performed.


## November 28 successor: actual connection authentication and schema-object visibility

The [timestamped read-only checkpoint](production-connection-metadata-actual-scopes-2026-11-28.md) supersedes the current-state gaps below without changing their dated historical evidence. Separate UTC commands at13:09–13:42 verified actual DB reads; authenticated, certificate-verified Redis TLS/PING; exactly one SMTP authentication and QUIT without MAIL/RCPT/DATA; and one default-bucket S3 HEAD200 with certificate verification/no redirects. Queue, cache, cache-lock and session resolved to one exactly equal full Redis constructor and that group passed PING. This does not establish key operations, queue processing/ack, worker/fleet liveness, email delivery, full S3 permissions or other storage-role coverage.

At13:38:16UTC, one SQL session established sufficient direct presence and definition authority, no active roles or partial revocations, and zero views, triggers, routines, events and CHECK constraints in the production schema. This closes ordinary production-schema absence at that observation, not server-global absence or least privilege. The earlier zero-visible-only record remains immutable.

The SSR configuration was enabled, but required bundle candidates were absent. One exact command-instance loopback health GET could not connect (cURL7/status0/no body). Its actual bootstrap fingerprint matches the observed deploy commit; reviewed application bootstrap/providers and unchanged Inertia2.0.22 source support nondispatch under those recorded paths. This is not an active-rendering outage, fleet observation or authority to start SSR. If SSR is a release requirement, web-instance bundle placement and the matching renderer need separately approved verification.

The backend SQL cipher remained empty. This does not prove public plaintext or all-hop TLS: Cloud documents public client-to-proxy TLS and an unencrypted private proxy/backend leg. The historical November25 host observation was nonpublic and differed from the advertised public endpoint. A later configuration-only/control-plane observation linked the selected schema and cluster and recorded the same historical private-host identity, no SSL material options and driver-default verification; it did not perform DNS, SQL, a TLS handshake or peer verification. No absence-of-option inference is used to call peer verification disabled. Production configuration, grants, schema and application data were not changed.
