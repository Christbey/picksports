# Production column prerequisites — November 26, 2026

At 11:42:59–11:43:01 p.m. America/Chicago (November 27 05:42:59–05:43:01 UTC), public Laravel `db:table` JSON inspections succeeded on literal Cloud production environment `env-a27d3483-e0d2-445f-9993-e61fffd04683`. Deployment `depl-a3520bf3-045b-49e3-8fac-8bc491150648` remained unchanged before/after.

| Column | Observed type | Nullable | Default | Collation |
| --- | --- | --- | --- | --- |
| submissions.page_url | varchar(255) | yes | NULL | utf8mb4_unicode_ci |
| nfl_games.game_time | time (no fractional precision shown) | no | NULL metadata | not applicable |

Commands: submissions `comm-a352c0d7-5ddd-4bea-9bf5-3a920d75c358`; NFL games `comm-a352c0d6-dc07-4982-b4f7-d8731c13db3e`. Received outputs were 1,716 and 7,098 bytes. Only target column attributes and command metadata are published; no stored row values were queried. Column comments are not exposed by this framework command. NULL default metadata on a NOT NULL column is not a promise that explicit NULL inserts succeed.

Local framework source was checked first: TableCommand requests schema tables/columns/indexes/foreign keys and formats metadata. MySQL grammar reads information_schema; local getColumns uses the write connection. The exact deployed framework source and actual PDO/primary role, SQL identity, grants and TLS were not separately verified, so this is scoped public-command evidence rather than primary schema or transport certification. Companion JSON binds source and result hashes.

These observations complement the deployed 356-name status and the separate 24-additive local fixture. They do not establish candidate deployment, upgrade safety or absence of unrelated manual schema drift. No private source upload, app config/environment/key dump, stored user/provider records, DDL, migration, setting change, restart or deployment occurred.
