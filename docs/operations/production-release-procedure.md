# Production release and recovery procedure

Status: preparation only; execution is not authorized. Staging creation is excluded. The final candidate is still changing, so this procedure cannot yet identify an approved release. See [readiness gates](../release-readiness.md) and [worker contracts](laravel-cloud-queue-workers.md).

## Freeze the release

Record the final PR head, actual tested merge checkout, tree, ordered migration inventory and artifact/dependency hashes. Reconcile every required case plan against its actual execution and terminal result. A cancelled lane, missing result, or passing older tree leaves the release open. Attach the per-file review ledger and exact reviewed deltas for changes after its baseline. Record enabled features independently of source defaults.

Bind that release to the existing application, environment, database schema, Redis and object-storage roles using current read-only identity observations. Refuse a target/deployment mismatch. Retain only sanitized identifiers and typed configuration facts; never put connection strings, signing keys, cached configuration or customer rows in the release packet.

## Establish recoverability before changing writers

The release packet must identify the current recovery point, database restore mechanism, object versions/prefixes and required encryption/signing-key access. Require a mutually consistent database recovery point, object versions/key access and queue watermark, rather than unrelated snapshots taken across ongoing writes. Record an actual scoped recovery result and measured recovery-point/recovery-time limits. A successful database connection, bucket HEAD or historical partial restore does not establish full recovery. Do not create staging resources to satisfy this step. If the existing authorized facilities cannot provide recovery evidence, present that exact operational decision before production mutation.

Classify each pending migration by additive/schema/data effect and rollback behavior. Retained authority/receipt tables and forward-only migrations must not be dropped to make old binaries run. Explain which old binaries safely ignore additive columns and which require a forward repair. Rehearse the final ordered inventory against the populated synthetic baseline in the existing hosted isolated service; retain old rows, NULL provenance for legacy data, exact seeded defaults and failure/resume behavior. Use a sanitized synthetic representation of the observed schema and data shapes; this procedure does not authorize uploading customer rows or production credentials to CI. Synthetic acceptance does not replace live writer coordination.

## Drain and replace writers

Before authorizing execution, inventory every actual producer: web requests, managed queue consumers, scheduler/background commands and any external or legacy host. Name the operator and platform controls that stop dispatch, drain active work and prevent duplicate scheduler/consumer admission. Write the exact platform order for closing web write admission, disabling automatic scheduler/dispatch admission, draining active jobs and replacing consumers; include how each step is observed and reversed. Determine how in-flight serialized payloads remain compatible or are quarantined. Do not assume queue depth zero proves no active SQL transaction or background writer.

The drain acceptance must include all affected writers, observed completion or an explicit bounded failure procedure, and recovery of shared locks/reservations through their existing ownership rules. Do not flush queues, delete locks, kill unknown sessions, replay jobs or dispatch provider/model work as a substitute. Keep the retained one-live/one-bulk baseline; measurements and separate review are required before scaling it.

Only after source-bound authorization: apply the reviewed migration sequence once through the approved deployment mechanism, replace binaries/processes, and verify the actual deployment/tree and schema, effective cached configuration, and the running web/PHP-FPM and worker revisions. A single observed CLI PHP version does not attest those process fleets. Do not enable managed Elo, new scientific/model roles, remote training or optional consumers as an incidental deployment step. Existing disabled roles remain disabled unless separately qualified and approved.

## Observe the released system

Use bounded authenticated reads and the existing health/telemetry surfaces first. Check application errors, database/cache availability, queue age and active consumers, scheduler uniqueness, resource/storage headroom, and the specific changed routes. Compare against a recorded pre-release observation and the agreed workload/SLO; do not invent acceptance thresholds after seeing results. The packet must state the representative request/job mix, concurrency, duration, p95 latency/error criterion and resource/storage limits. An availability percentage alone is not a load or headroom budget.

Any synthetic write, delivery, billing/provider request or production load exercise needs its exact data, side effects, cleanup and bounds included in the execution authorization. Do not use real customer traffic or charges as an undocumented smoke test. Confirm sensitive-page CSP and supported keyboard/accessibility behavior against the built release; automated fixture acceptance alone is narrower than manual qualification.

## Refuse, roll back or repair

Define the stop conditions, operator and escalation path before execution. On a failed migration or post-release acceptance, stop new affected work and preserve the actual schema, migration ledger, deployment and error evidence. Do not blindly retry DDL or run a blanket migration rollback: MySQL DDL can commit partially, and retained-authority migrations intentionally refuse reversal.

A binary rollback is allowed only where its compatibility with the observed schema and in-flight payloads was reviewed. Otherwise use the reviewed forward repair or the authorized full recovery procedure. Quarantine replay until restored idempotency ledgers are reconciled with billing, notification and delivery effects already completed outside the restored database; restoring SQL does not retract them. Reconcile object/SQL pointers, worker payloads and lock owners as part of recovery; a binary switch alone cannot undo published data or external side effects. Record the actual recovery point, resulting data loss if any, measured duration and post-recovery checks before reopening writers.

## Execution decision packet

The final request must provide the frozen release/tree, migration and compatibility results, current target identities, recovery evidence, exact writer-drain/platform actions, bounded post-release checks, stop conditions and responsible operator. List unresolved decisions explicitly. Until that packet is complete, continue independent fixes and hosted qualification; this document grants no merge, deployment, schema mutation or resource-creation authority.
