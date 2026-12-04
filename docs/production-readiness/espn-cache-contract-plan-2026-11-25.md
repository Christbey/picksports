# Existing ESPN summary cache contract plan — November 25, 2026

**Offline conclusion: do not execute a speculative production Redis probe.** Source at the verified deployed Git lineage61158114 has `BaseEspnService::getGame` call the summary getter with cache disabled. Its complete file and ESPN config are byte-identical to the current checkout; NBA/CBB/WNBA/WCBB adapters inherit that method. The deployed Git lock and current lock both select Laravel framework v12.66.0, source82a53323c701a668f9054cbeb1d6b6cdbb6a5e10. Exact source hashes are in the accompanying JSON. This is Git/lock lineage evidence, not a fresh read of the running filesystem.

Therefore normal basketball summary requests do not populate Redis through this method; a cache miss would be expected and would not establish absent provider boxscores. No raw archived summary has been verified for the strict parser's actual stored-layout gate. That gate remains open. No Redis/SQL/provider request or application bootstrap was executed for this plan. No production cached config or environment values were read. No test runner was started.

## Reviewed key derivation, only if a future source establishes a cache-producing path

`buildUrl` substitutes the league's sport/league values into the configured site base, then appends `/summary?event={eventId}`. The ordinary cache key would be `espn.<sport>.` plus MD5 of that exact URL. NBA uses nba, CBB mens-college-basketball, WNBA wnba and WCBB womens-college-basketball, all under basketball. No provider request is needed to derive this string.

Actual Laravel RedisTagSet uses the deterministic namespace `tag:espn.<sport>:entries`. It is a sorted-set entry index, not TagSet's scalar tag-ID value. TaggedCache's item key is SHA1(namespace), colon, ordinary cache key. RedisStore prepends its configured cache prefix, and the native connection can prepend its own Redis prefix. Thus the physical key is:

```text
redis_connection_prefix + cache_store_prefix
  + sha1("tag:espn." + sport + ":entries")
  + ":espn." + sport + "." + md5(exact_summary_url)
```

Do not GET the tag index as a string: it can return WRONGTYPE and provides no tag ID. Do not call Cache::tags/getNamespace/tagId through an unknown store; generic TagSet can create a missing ID. Do not use remember, fetch, TTL extension, SCAN, KEYS, pipeline callbacks, provider clients or warmup. Native Redis GET of explicitly derived existing payload keys would be sufficient only after the deployed vendor key contract is verified. There is no reason to probe nonexistent summaries merely to produce a successful Redis connection claim.

## Future optional bounded script specification — not implemented or approved for execution

1. Outer read-only control-plane preflight validates returned application/environment/deployment IDs, exact deployed commit and current DB/cache associations. Never use missing-ID fallback resolution. Only the existing privately mapped Cloud token may be used; no token/key output or minting.
2. Remote script loads reviewed cached config directly without Laravel providers. Before connecting, require expected source/vendor hashes, app/environment identity, current DB host/schema/user hashes and Redis endpoint/association hashes. Reject unknown driver, cluster topology, URL translation, serializer/compression or prefix rules. Do not guess or weaken TLS. Restrict connections to the already configured internal database/cache services.
3. In one PDO read-only transaction, select at most two recent completed score-complete game IDs and numeric ESPN IDs per allowlisted basketball table, eight total. Use bounded SELECTs/order/limits and statement deadlines; close the transaction on success/failure. No athlete, user or provider record values leave the process.
4. Construct exact summary URLs and deterministic Redis namespaces only in memory. Native Redis connections must preserve reviewed auth/TLS/database settings while disabling unsafe object deserialization; support only the reviewed none/PHP-array serialization contract, otherwise stop. At most eight payload GETs; no tag read/write is required with RedisTagSet. Use a hard30-second process bound plus bounded connect/read timeouts, with no retry loop.
5. Missing keys report missing existing cache evidence. Existing payloads must be size-bounded before safe `unserialize(..., ['allowed_classes'=>false])`, then structurally validated; nested objects are refused. Output only sport/game/event IDs, payload hash/byte count, category names, labels, row/category counts and source-observed timestamps actually present. Never output athlete rows, user data, credentials, raw payloads, URLs containing credentials or full config.
6. Parent independently reviews the concrete script/target manifest before any execution. A stored sample proves only the observed label layout for that sample, not provider completeness, fresh ingestion, queue health or all-season coverage. The current Git finding removes the reason to build/execute this speculative script in this batch.

The local restore-verification PDO script was inspected as a read-only transaction/error-redaction pattern only; its clone IDs/destination/credential inputs must not be reused against production. Existing private wrappers are not evidence that a new remote action ran. This plan intentionally leaves the stored-contract acceptance gate open instead of manufacturing coverage from an expected empty cache.
