# Provider refresh ordering proposal — November 26

Status: architecture approved and implemented as a local, default-disabled candidate; see [the implementation and scoped evidence](provider-refresh-fencing-implementation-2026-11-26.md). The design below remains the rationale; no real scope has been activated. The local injury/depth-chart repairs serialize current database replacement; they do **not** order overlapping remote acquisitions. An older request can finish last and overwrite a newer committed result despite each replacement taking the same team lock. Queue uniqueness is an admission optimization and cannot establish source ordering for direct action callers or expired locks.

## Existing primitives and compatibility boundary

NBA structured injuries already reserve a sequence before remote I/O through `InjuryAcquisitionOrder` and `nba_injury_team_states`, then compare the current issued sequence before applying the prepared response. Newer failed acquisitions also fence older responses. That policy, its original observations and its canary remain unchanged. `ProviderSourceFile` preserves archived source identity, not an acquisition owner/sequence. Calculation attempts provide useful method-level terminal/quiet/stale guard patterns but should not be reused as a storage table for unrelated refreshes.

Use the same conservative latest-issued policy initially for NFL/CFB/CBB/MLB/WNBA/WCBB injuries and for NFL/NBA/MLB depth charts. NBA injury projection is excluded from activation until both its legacy fallback and structured capture share one compatible fence; they write the same projection and cannot be treated as independent safe scopes. Scope key: provider `espn`, validated sport, component `injuries` or `depth_chart`, canonical team ID and season. Injuries use an explicit season key `0`; depth charts require their already frozen positive season. A nonnullable key avoids MySQL NULL uniqueness gaps. Do not activate a generic NBA injury scope while only its legacy fallback is adapted. Its structured receipts and both writer modes must switch together under a separately reviewed compatibility adapter.

## Proposed additive storage

`provider_refresh_heads`:

- `id` unsigned bigint; unique `(provider, sport, component, team_id, season_key)` with a short explicit index name.
- `protocol_version`, `issued_sequence`, `latest_terminal_sequence`, `latest_applied_sequence`, nullable `latest_terminal_attempt_id` and `latest_applied_attempt_id`.
- Durable activation state and activation/drain evidence, target fingerprint and timestamps. No credential, URL or customer content.

`provider_refresh_attempts`:

- `id` UUID/ULID or bigint plus unique opaque attempt UUID; restrictive head FK; unique `(head_id, sequence)`; immutable provider/team/season/protocol/source-identity snapshot.
- Owner token hash, `started_at`, bounded `expires_at`, terminal timestamp and outcome (`applied`, `unavailable`, `rejected`, `superseded`, `expired`, `failed`). A running attempt has no terminal outcome.
- Observed/reliable flags, normalized row count, source-content fingerprint and bounded nonsecret refusal/error code. Record response/source timestamps separately from the reservation time; do not label cache hits as fresh acquisition.
- Nullable exact existing source-manifest or historical snapshot linkage when actually produced. Unknown provenance stays unknown. Do not look up an arbitrary same-hash manifest and attribute it to this attempt.

Add restrictive head-to-attempt receipt FKs only after both tables exist. Polymorphic team IDs cannot honestly have a single FK to seven different team tables; current team identity is checked under its actual model connection. Named connections must contain the head, attempt and projection schema together, or refuse before reservation. Schema rollback is forward-only after introduction; ordinary `down` must not erase ordering/audit history or silently restore an unsafe legacy writer. Migration number remains unreserved pending root review.

## Cooperative protocol and lock order

1. Validate scope and write-target identity, source limits and supported protocol before any acquisition. In a short transaction, lock the current team, then resolve/lock its refresh head. Validate current provider team identity, activation and drain evidence. Allocate the next sequence and running attempt; commit before remote work.
2. Acquire and validate the entire bounded payload outside SQL transactions. Carry the opaque attempt identity, frozen season, exact normalized source fingerprint, reliable/partial state and observed source metadata into commit admission.
3. In a new transaction lock team → head → attempt → mapped players in ID order → projection/history. Refetch current values with locking reads. Require unchanged canonical/provider identity, the same physical target/protocol, running owner, unexpired lease and `attempt.sequence === head.issued_sequence`. A failed newer attempt still prevents an older result from applying. Never fall back to an older response simply because it succeeded.
4. A current reliable response replaces/reconciles projection and supported history atomically, then records terminal `applied` and advances applied/terminal pointers. An explicitly empty, verified complete response is a real applied result. An unavailable or rejected response records a terminal receipt without altering the projection. Superseded responses may record bounded metadata but cannot change the current projection or shared response cache.
5. On projection/storage failure, roll back all projection/history changes. A separate short, owner-checked transaction may record terminal `failed`; if the database itself is unavailable, leave a running receipt for later bounded expiry. Do not falsely claim every failure was recorded while the database was down.

Do not reuse or reclaim an attempt for a new acquisition. Each invocation gets a new sequence and owner. A crashed latest attempt therefore cannot permit an older one to apply; a later approved invocation can supersede it without inventing history. A bounded explicit expiry command should accept IDs or a limited due page, dry-run by default, and change only current expired running attempts. It must not initiate provider work or automatically delete prior receipts. Lease duration and aggregate acquisition deadline need alignment with actual worker timeouts; a lease alone does not bound network/DNS work.

## Admission, retention and rollout

The protocol begins disabled and cannot be called an integrity closure while legacy uncoordinated writers remain active. Require complete adapters for every supported command/job/direct action, schema on the exact target, current-source acceptance, verified old-worker drain and actual-engine races before activation. Once a durable scope is activated, flag-off or missing code/schema must refuse its write, not silently choose the old writer. An old binary cannot enforce a marker it does not understand; rollback/deployment admission must therefore exclude incompatible old workers explicitly.

No automatic source refresh, historical replay, receipt backfill, baseline inference or cleanup is authorized by activation. Existing projections remain the last pre-protocol projection with unknown historical acquisition order until the first new admitted refresh; do not fabricate receipt zero. Retain heads and terminal attempts by default. Any future pruning needs reviewed audit retention and must preserve all restrictive snapshot/application references and monotonic counters; deletion is not part of this slice. Source bodies remain in existing source/snapshot stores only when those stores actually received them. A normalized fingerprint is not a full raw-provider archive.

## Required tests and remaining acceptance

Before/after tests must force older acquisition → newer commit → older commit, and older acquisition → newer failure → older commit. Verify the older attempt never replaces projection or publishes a cache value. Additional controls: same-scope first reservation race, different teams/seasons do not block or overwrite each other, owner/lease expiry, direct action versus queued action, current team/player identity drift, insertion/history failure rollback, current reads after an older repeatable-read snapshot, unsupported/mixed named connections, disabled/missing schema, activated flag-off refusal and terminal/quiet/stale/numeric/delete model guards.

Actual MySQL independent-connection races are required; SQLite callbacks alone are not concurrency acceptance. Resource ceilings, aggregate deadlines, maximum supported volume/lock duration and stored provider format/completeness remain separate release gates. This design does not claim a full transitive prediction/Elo correction protocol or full application certification.
