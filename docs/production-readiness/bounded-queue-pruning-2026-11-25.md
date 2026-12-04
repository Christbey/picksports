# OPDB05 bounded ready-queue pruning — November 25, 2026

The prior command fetched the complete ready list into PHP and rebuilt it with unbounded Lua LRANGE/DEL/RPUSH. Removal matched UUIDs, so a replacement payload reusing an inspected UUID could be removed. Unique locks were then force-released outside the queue mutation, risking a different current owner (and using the cache data connection instead of its distinct lock connection). This review verified those source boundaries; no pre-fix production experiment was performed.

The corrected command uses hard limits: **1000 entries, 256 KiB per payload and 4 MiB total**. Snapshot Lua checks LLEN before reading entries one at a time with LINDEX. A rejected snapshot returns only status/count/byte metadata, not payloads; PHP repeats validation before parsing or querying games. Recognized malformed serialized jobs, non-string UUIDs and ambiguous duplicate UUIDs fail closed before game lookup/mutation. Exact duplicate payloads retain their multiplicity.

Execution Lua rechecks candidate/current count and byte budgets plus queue/notify key types before any mutation. Exact raw bytes and multiplicities, not UUIDs, determine removal. LREM preserves unrelated relative order without DEL/rebuild. Anonymous notifications are trimmed only by min(actual removed, available tokens). A changed payload with the same UUID is preserved; additional identical copies beyond the requested multiplicity remain. Delayed/reserved work is untouched.

All unique-lock release paths were removed. Both target job classes default uniqueFor to 3600 seconds; retaining those locks may delay immediate requeue until their remaining TTL expires. This command neither deletes nor normalizes a nonstandard/no-expiry lock. Such a lock requires its own explicitly reviewed recovery. Cache topology no longer participates in this maintenance command.

## Verification

- Mock/application cases: **9 passed / 54 assertions / 1.81 s**. They verify exact request payload multiplicities, actual removed reporting, budget/malformed reply rejection without SQL, malformed serialized data and UUID types, and duplicate identity refusal. They no longer merely inspect Lua substrings.
- Actual native Redis Lua cases: **9 passed / 37 assertions / 0.07 s**. They exercise snapshot count/single/total byte rejection; growth past current budgets before mutation; exact duplicate removal/order and notify counts; same-UUID replacement preservation; wrong notification key type; unchanged unique lock value/TTL; untouched delayed/reserved sentinels.
- Scoped Pint and diff checks passed. This is scoped local evidence after the earlier full checkpoint, not a repeated whole-application or hosted CI result.

The actual fixture was one newly launched Redis process with TCP disabled, no persistence, a 32 MiB maximum and a private owned 0700 temporary directory/socket. The tests require explicit opt-in, canonical temporary-root path, ownership/permissions, exact socket, expected run ID/child PID and tcp_port=0; a wrong target fails rather than skips. The launcher verified identity again for shutdown, stopped only its own child and removed only its owned directory. Cleanup was confirmed. No production/default Redis connection or server configuration was touched.

The engine test file is outside the default PHP suites and runs only through an explicitly selected Redis integration path and guarded fixture. No hosted Redis CI job/execution was introduced or certified. The launcher was private test tooling, not a production maintenance command.

## Capacity and consistency limits

One already oversized Redis list element must be materialized inside Redis before Lua can measure its length; these limits bound payload transfer/PHP work and list iterations, not a hard Redis VM peak or measured latency SLO. Lua still blocks the Redis event loop while its bounded work runs. Database date classification precedes queue mutation; this is not a distributed transaction across database and Redis. Exact queue bytes are fenced, while a concurrent game-date correction remains an operator consistency boundary.

The Lua scripts are atomic with respect to other Redis clients, not a rollback transaction for arbitrary runtime/server failures. All predictable type/capacity checks precede removals and mutation only removes memory, but an unexpected Redis error still requires state inspection before retry. Configured client prefixes, cluster key-slot topology, production availability and under-load performance remain deployment contracts; the private single-server proof does not certify every topology.
