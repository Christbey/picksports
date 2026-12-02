# NFL training completion and uploads

Local weekly training and remote NFL completion use the same staged registration boundary. This changes persistence, not model formulas, promotion criteria, schedules or feature enablement. Registration alone does not promote a model or approve a betting selection.

## Preparation and publication

Bundle inspection, bounded JSON/report admission, dataset/source fingerprints, file copies and private object reads/writes finish before publication acquires SQL locks. Each NFL preparation uses a fresh server-owned object namespace on a cloned storage instance; it does not change shared storage configuration, the default storage namespace or the MLB completion protocol. Independent preparations cannot select one another’s new keys. Local cache coordinates are compact deterministic hashes of the full storage disk and object key, preserving supported file extensions of up to 16 alphanumeric characters (.json, .csv, .zip and .ubj included). The protected object namespace remains unchanged; distinct prepared objects retain distinct local cache identities. Prepared absolute cache paths must fit the existing 255-byte persisted path limit; an excessively deep cache root is refused explicitly. Existing non-prepared cache coordinates and verified legacy absolute paths remain supported.

The SQL publication step rechecks the current credential when remote, frozen cycle, latest attempt and original running lease, uploaded receipts, exact prepared payload, and original connection/PDO. It then records the run, artifact decision and attempt/cycle receipt. Acknowledged run/artifact fields and the complete cycle metadata must match the intended result. Fixed JSON/scalar bounds apply at the initial and post-callback SQL read points and before result/metadata writes.

NFL run-context and stored JSON comparisons use the owned MySQL connection’s exact native JSON representation. The original prepared values remain the callback expectation at run creation, artifact creation, run updates and final artifact-decision updates. Bounds apply before decoding either representation. The constant codec query dispatches no application query callbacks; report and bundle hashes continue to identify the original immutable objects.

Direct NFL `register` callers must enter without an existing SQL transaction. The prepared APIs require their creating registrar/registry instance and original connection; serializing or reconstructing a prepared value does not transfer authority. The completion coordinator requires one coherent default connection. Its supported SQL paths are SQLite for portable tests and MySQL with repeatable-read isolation for artifact-cohort publication. The explicit disposable MySQL test profile uses the existing database-safety guard; it is not production authorization.

This uses the existing training, worker, transfer and artifact tables; it introduces no schema migration. Required schema, runtime, storage permissions and activation checks remain deployment prerequisites. The YAML parser is a production Composer dependency because both NFL and MLB remote completion validate the requested schema. Run `php scripts/check-ml-schema-runtime.php` after `composer install --no-dev --no-scripts`; a development install can hide a missing production parser.

## Uploads and retry behavior

Uploads reserve bounded staging before consuming the request stream. Object writes and expired local staging-directory cleanup happen outside SQL. A fresh credential/attempt/slot/sport check looks for an exact existing path, hash and byte-count receipt before another object put. An identical active-attempt retry returns that receipt without an additional object put; conflicting bytes refuse. New objects use server-owned transfer keys and receive a final fresh owner/lease/slot/PDO and persisted-pointer check before acknowledgement.

Worker routes retain their existing refusal contracts, including `401` for revoked credentials and `409` for ownership, lease or persistence conflicts. Direct CLI registration reports failure rather than publishing a partial SQL result. A matching completed request rechecks its credential and completion hash, then returns the stored receipt without repeating artifact I/O.

## Failure and acceptance limits

SQL and object storage are not atomic together. Failed, cancelled or ambiguous publication can retain unreferenced private objects. Object existence is not activation authority. Cleanup removes only owned local temporary bytes; it does not blindly delete shared objects or assume SQL rollback undoes external writes. Reconcile durable receipts and object ownership before any separately authorized garbage collection.

Regression controls exercise real delegated storage at transaction level zero, revoked/expired owners, cancelled or rewritten acknowledgements, oversized post-callback JSON, exact receipt replay, and a deterministic interleaving where another preparation publishes before a stale put fails. That interleaving is not a physical concurrency or distributed-storage certificate. Portable synthetic results do not establish MySQL execution, numerical interop, aggregate capacity, producer authenticity or production deployment. The explicit MySQL profile and real numeric interoperability lane must pass on the final candidate before release acceptance.
