# Database tooling and test-target safety — November 25, 2026

Scope: OQ-14 native MySQL connection translation and OQ-10 early PHP test database safeguards. Implemented in the working tree; no deployment, production query, real import/export, migration or provider request occurred. Changes preserve unrelated work. This report records targeted review and local synthetic evidence, not production transport or recovery certification.

## Native MySQL tooling

`app/Support/Database/MySqlCliConnection.php` is shared by `scripts/export-laravel-cloud-dump.php` and `scripts/import-mysql-dump.php`. It resolves the configured connection with Laravel's installed `ConfigurationUrlParser`, including DB_URL credential/host/port/database/query precedence and URL decoding. Helpers therefore use the same resolved target semantics as the framework, while refusing transport settings they cannot safely represent.

- One concrete MySQL connection is required. Multi-host/read/write or unknown connection settings are refused. The native commands do not silently choose one cluster member or ignore arbitrary URL options.
- Explicit `unix_socket` selects SOCKET transport; otherwise TCP uses the configured host/port. `localhost` without an explicit socket is refused because CLI/PDO default socket paths can differ. Charset is taken from the resolved configuration.
- TCP requires `--ssl-mode=VERIFY_IDENTITY`, forwarding supported PDO MySQL CA, CA directory, client certificate, key and cipher settings. Explicit disabled server verification and unsupported PDO options fail closed. Socket configurations with PDO options are refused rather than silently dropping them. This intentionally requires a compatible Oracle MySQL client and authenticated TLS for TCP; there is no fallback when a client or certificate cannot satisfy the contract.
- `--no-defaults` and `--no-login-paths` precede other client arguments, so user/client option files cannot redirect the target or weaken TLS. Passwords never appear in argv or helper errors; only MYSQL_PWD in a restricted child environment carries the configured password. Unrelated application secrets and ambient MySQL option environment variables are not copied. Object debug output redacts the password.
- Export still creates private 0700 directories/0600 exclusive files and refuses unsafe existing directories or overwriting evidence. Its database operand follows the option terminator.
- Import validates all transport settings and finds the client executable before the first existing-schema query or CREATE DATABASE. The framework's normal DB connection resolves the same URL configuration for those queries. Existing schema refusal and partial-import retention remain intact. Import is a trusted-SQL operator tool, not an untrusted-input sandbox.

## Early PHP test guard

`tests/TestCase.php` now registers bootstrap callbacks, with policy in `tests/Support/TestDatabaseSafety.php`:

1. Before LoadConfiguration, refuse any cached application configuration without evaluating its PHP contents. No cache is deleted or rewritten.
2. After environment and configuration loading, before service-provider registration and RefreshDatabase, require uncached APP_ENV=testing and resolve the configured default connection using the framework parser. Inherited DB_URL is included in validation.
3. Permit SQLite :memory: without additional settings. Persistent SQLite paths and other drivers are refused.
4. Permit a deliberate disposable MySQL target only when `PICKSPORTS_TEST_MYSQL_DATABASE` exactly matches its `picksports_test_*` schema and username is `picksports_test`. TCP is restricted to loopback. Read/write target configurations are refused.
5. A socket-only server additionally requires `PICKSPORTS_TEST_MYSQL_SOCKET` equal to DB_SOCKET, an absolute nonsymlink socket path under system temp or /tmp, and a current-user-owned parent directory with no group/other permission bits. This supports isolated skip-networking MySQL without granting a general remote-DB bypass.

The guard checks the initial configured default, not later intentional synthetic connection changes in tests. It does not issue a query to inspect grants: the disposable user must have grants scoped to test schemas when provisioned. It is an accidental-target safeguard, not permission to point tests at production or use production credentials through a local tunnel. Non-Laravel plain unit/architecture tests do not bootstrap an application or database.

## Local verification

`APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: CACHE_STORE=array QUEUE_CONNECTION=sync bash scripts/php85.sh vendor/bin/pest tests/Unit/Operations tests/Feature/Api/V2/AuthEndpointAliasTest.php tests/Feature/Predictions/PredictionCalculationLifecycleTest.php --compact`

Result: **53 tests / 192 assertions passed**, 3.94 seconds. This includes 31 operations tests plus authentication aliases and full canonical calculation lifecycle behavior through the changed test bootstrap.

Meaningful regressions cover URL precedence and encoded credentials; configured socket selection; all supported TLS options; disabled/unknown TLS/PDO/multi-host settings; charset injection; no password in argv/debug/stdout/stderr; restricted child environment; real export script execution against a fake client with actual gzip; import unsupported-settings refusal before SQL; private export modes and evidence preservation; initial remote/default URL refusal; exact MySQL opt-in and privileged-user denial; matching private socket admission and unsafe-directory refusal. A subprocess points APP_CONFIG_CACHE at PHP that would write a marker; bootstrap refuses the cache and the marker is never created.

Installed local mysql/mysqldump help was inspected with --no-defaults --no-login-paths to verify supported flag shapes. No connection was attempted. Scoped Pint passed. Final diff whitespace checks and ledger refresh are recorded by the integrating agent. The parent owns disposable MySQL/CI/browser work and broader suite execution; this report does not borrow those results as its own.

## Remaining operational evidence

Verify the exact deployed client family/version, certificate identity/trust chain, socket/endpoint identity, least-privilege grants and approved SQL input on the intended environment before using native tools. Production backups/PITR/isolated restore evidence remains separate. The guard and synthetic CLI tests do not establish a successful live certificate handshake, backup recoverability, complete MySQL migration parity or production readiness of the whole application.


## OQ-18 and BE-04: retire unsupported legacy import entry points

Independent repository caller search (`db:import-from-sqlite`, its class and `db:import-sql`) found only command definitions, the SQLite unit test and readiness documentation; no application, scheduler, deployment or script caller was found. This is source evidence, not a claim that no external operator has ever saved the command.

**OQ-18, P1:** `ImportSqlDumpCommand` still constructed a shell command containing the configured password (`-p'...password...'`) and called exec. Besides exposing the credential through process arguments, an embedded single quote broke shell quoting. It bypassed the reviewed URL/socket/TLS translation. No exploit or real import was executed.

**BE-04:** the SQLite importer wrote all selected tables in independent chunks with foreign-key checks disabled, fixed source location and assumptions about an id column. The earlier finally restoration repaired session cleanup but could not undo partial writes or validate foreign-key relationships. Transactions alone would not establish immutable source provenance, compatible schema/identity, safe target admission or resumability.

Decision: retire both generic legacy writers rather than rebuild an unused competing recovery mechanism. Their names and signatures remain discoverable with [Retired] descriptions, but handle immediately returns FAILURE before file access, DB resolution, session changes, shell execution or network work. The SQL retirement message points to the reviewed native new-schema trusted-import script and database guide. SQLite migration requires a separately reviewed source/schema workflow. This is an intentional compatibility change: external callers now fail explicitly instead of writing an unverified current schema.

Tests replace the obsolete protected importTable session-restoration exercise with the stronger no-import contract across local/testing/production configurations and table options. Both real artisan entry points were also invoked against synthetic configuration with a fake mysql marker executable and synthetic SQL input: they returned the retirement error, did not invoke the client, preserved the input and exposed no synthetic password or SQLSTATE. No database connection or real import occurred.

Focused result after retirement: **42 tests / 157 assertions passed**, 2.24 seconds (retirement tests plus all operations tests). Scoped Pint passed. The parent owns shared finding/workitem status consolidation; this report preserves the prior cleanup rationale and new retirement decision.


## Independent review correction: SQLite read/write overrides

The frontend reviewer reproduced an initial safety-guard hole without opening a database: a SQLite :memory: base connection with URL-encoded read/write database overrides passed the early return even though Laravel would use persistent nested targets. The guard now rejects any read/write key immediately after URL parsing, before SQLite or MySQL admission. Direct read/write, encoded URL, null and empty override cases are explicit regressions. Focused guard/cache-bootstrap, real Sanctum admission and canonical lifecycle checks passed **45 tests / 135 assertions**, 4.46 seconds; scoped Pint passed. The independent reviewer rechecked the original exact URL and confirmed refusal, with no DB/file opened. This supersedes the earlier guard's narrower placement of the read/write check.


## Disposable server continuation

The later grading/settlement replay verified the temporary server's exact `@@datadir`, private classic `@@socket` and `@@port=0` before shutdown. Its final schema had360 migration rows and243 tables; native shutdown returned zero and the private socket disappeared. No production server was stopped. Future local launch instructions should include both `--skip-networking` and `--mysqlx=OFF` so the optional X plugin cannot create a separate default socket outside the owned temporary directory. The fixtures contain synthetic records and disposable credentials only.
