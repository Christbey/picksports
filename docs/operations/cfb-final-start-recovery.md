# CFB final-start recovery: private candidate workflow

This describes the isolated readiness successor, not a deployed production capability. The scoped counts below describe dated private checkpoints, not whole-current-source acceptance. The CLI and clock-storage contracts passed47 SQLite and47 MySQL cases; actual apply/revoke and raw source-writer contention passed a separate overlapping nine-case native scope. See [continuing remediation](../production-readiness/continuing-remediation-2026-11-29.md) and current CLI evidence (private November 30 verification record `resumed-recovery-operator-state-2026-11-30.json`, retained separately from the source checkout). No command in this guide authorizes a production operation. Follow the existing [production access](production-access.md) and release procedures for a separately approved deployment and operational request.

The workflow separates provider acquisition, review, independent clock authorization, clock application, and subsequent Elo/metrics/forecast work. A late final-summary receipt remains retrospective evidence; it never establishes that the kickoff was available before the game. Apply changes only the reviewed Game clock/receipt and existing linked Event clock. It neither approves a scientific release nor rebuilds Elo or publishes predictions.

## Prepare and review

Use explicit existing Game IDs. The existing `cfb:inspect-final-start-recovery ID...` inspects without provider calls. Its `--fetch --output-directory=PATH` form explicitly acquires bounded final summaries and saves a review plan; acquisition is a separate authorized operation, not part of ordinary sports analysis. The directory must already exist, be owned by the operating user, be nonsymlink/canonical, and have0700 permissions. Retain the plan path and hash returned by that command.

Set `umask 077` before redirecting CLI output into the private directory. Inputs must be owned single-link0600 regular JSON files in an owned canonical0700 directory. The reader limits input to256 KiB and32 JSON levels; plan admission retains its stricter64 KiB limit. A plan's original ten-minute expiry is retained throughout review, authorization and apply; later steps do not extend it. If it expires or source facts change, obtain and review a new plan.

Preview the exact physical Game and linked Event changes without writing clocks or authorization:

```sh
php artisan cfb:final-start-recovery preview \
  --document=/absolute/private/plan.json \
  --document-hash=REVIEWED_PLAN_HASH \
  > /absolute/private/preview.json
```

Check the exit status before using the output. Review the complete preview, including target identity, SQL clock policy, preimages, patches, postimage hashes, original expiry, and linked/unlinked Event disposition. Game carriers use UTC; existing Event storage uses the application's established wall-clock convention. An unchanged receipt is not normalized unnecessarily. An unlinked Game does not acquire an invented Event. Independently retain the reviewed `preview_hash`.

## Authorize an exact preview

Prepare a private JSON release-expectation file with these exact keys and actual reviewed values:

```json
{
  "release_public_id": "ACTUAL_CURRENT_RELEASE_PUBLIC_ID",
  "configuration_hash": "ACTUAL_RELEASE_CONFIGURATION_HASH",
  "code_revision": "ACTUAL_RELEASE_CODE_REVISION",
  "write_target_fingerprint": "ACTUAL_BOUND_WRITE_TARGET_FINGERPRINT",
  "ledger_configuration_hash": "ACTUAL_BOUND_LEDGER_CONFIGURATION_HASH"
}
```

The expectation identifies an already approved, currently usable prospective CFB release and its bound target/code/ledger. This workflow does not create, approve, reopen or change a scientific release. Retired, invalidated, competing or mismatched current release authority refuses authorization/apply. The operator identity is a trusted internal audit label, not an independent login or role check; access to the application CLI and database remains an operational trust boundary.

```sh
php artisan cfb:final-start-recovery authorize \
  --document=/absolute/private/preview.json \
  --document-hash=INDEPENDENTLY_REVIEWED_PREVIEW_HASH \
  --release-expectation=/absolute/private/release-expectation.json \
  --actor=ACTUAL_REVIEWER --reason='Actual independent clock review reason' \
  > /absolute/private/authorization.json
```

Check success and independently retain the returned authorization `id` and `record_hash`. The service regenerates and compares the exact preview against current physical sources, obtains release-first authority, and appends the authorization without changing source clocks. Repeating an identical admitted request preserves the first record. Ordinary model mutation/deletion APIs refuse; privileged administrative SQL remains trusted.

## Apply or revoke

Apply only the independently retained authorization identity and hash:

```sh
php artisan cfb:final-start-recovery apply \
  --authorization-id=ACTUAL_AUTHORIZATION_ID \
  --authorization-hash=RETAINED_AUTHORIZATION_RECORD_HASH \
  --actor=ACTUAL_EXECUTOR --reason='Actual authorized clock correction reason' \
  > /absolute/private/applied.json
```

Release/authorization/Event/Game/Team locking, exact preimage verification, clock updates, postimage verification and the applied audit record share an owned transaction. Audit failure or source substitution rolls back clock changes. Source timestamps are preserved. Retain the complete returned receipt. A repeated admitted apply returns `already_applied` with the historical receipt; it does not certify current source state or overwrite later corrections. It still requires current release authority and an unexpired preview. No automatic retry with altered inputs is permitted by this workflow.

To withdraw an unapplied authorization:

```sh
php artisan cfb:final-start-recovery revoke \
  --authorization-id=ACTUAL_AUTHORIZATION_ID \
  --authorization-hash=RETAINED_AUTHORIZATION_RECORD_HASH \
  --actor=ACTUAL_REVIEWER --reason='Actual revocation reason' \
  > /absolute/private/revocation.json
```

Revocation can be recorded after preview expiry or release closure. It changes no source clocks and cannot reverse an already applied correction. A later correction requires a separately reviewed fresh plan; do not remove receipts or silently rewrite history.

## Rebuild and publication remain separate

A successful clock apply does not repair existing Elo lineage, metrics, learned artifacts, snapshots or published forecasts. Stop affected generation until the required downstream review completes. The existing `cfb:rebuild-elo` writes an isolated deterministic candidate under current release authority; `cfb:rebuild-elo --activate=ID` is a separate explicit activation that preserves prior rating versions. Review candidate source/configuration digests and comparisons before any separately authorized activation. Source changes require a fresh candidate.

The subsequent isolated source passed two SQLite and two MySQL flow cases using the actual clock CLI, separate rebuild candidate/activation commands, both teams' metric batch, and real future canonical generation/publication with qualified retrospective-rebuild Elo evidence. A later score correction refused activation while preserving the clock audit. External metric responses were synthetic; this does not certify live provider coverage, learned artifacts, betting approval or production rollout. See the scoped flow evidence (private November 30 verification record `resumed-recovery-rebuild-flow-state-2026-11-30.json`, retained separately from the source checkout). Follow the [CFB pregame pipeline](cfb-pregame-pipeline.md) for separately scoped refresh/publication, retaining immutable prior forecasts and their original availability. Populated upgrades, final exact-source integration/hosted verification, production dependencies/recovery, fleet capacity and rollout approval also remain open.


## Later private acknowledgment qualification

The subsequent isolated successor reuses the bounded physical recovery-record reader for authorization insert acknowledgment, including the stored UTC creation timestamp and record hash. It rechecks the original expiry and SQL ownership immediately before returning either a new or existing authorization. Timestamp substitution and insertion-time expiry defects were reproduced before repair. Scoped validation passed52 SQLite and51 binary-log-enabled MySQL cases, including existing operator and rebuild/metrics/future-publication flows; the insertion-time clock callback is SQLite-specific. See the acknowledgment repair evidence (private November 30 verification record `resumed-auth-ack-repair-state-2026-11-30.json`, retained separately from the source checkout). This later source has not passed complete or hosted acceptance and is not deployed.


The later idempotent-apply repair also rechecks the original preview expiry and primary ownership after retrieving an already-applied receipt. The historical receipt does not waive current admission requirements or authorize rewriting later corrections. A SQLite read-time clock control reproduced the prior acknowledgment gap;50 SQLite and60 binary-log-enabled MySQL recovery/workflow/race contracts passed on the repaired source. See the idempotent expiry evidence (private November 30 verification record `resumed-idempotent-expiry-repair-state-2026-11-30.json`, retained separately from the source checkout). Complete and hosted acceptance remain separate.

## Canonical Event synchronization after recovery

A version-2 late-final receipt remains retrospective evidence. Canonical Event synchronization validates its hashes, complete current Game and Team identity/result facts, and exact UTC Game carriers before projecting the start. Identical provider polls and final schedule skips retain the recovered Event time and original first-observed receipt. A changed verified summary may reconcile the receipt through the existing producer policy; drift or invalid evidence refuses the transaction.

The Event `starts_at` column retains the existing application-wall timestamp storage convention. Both occurrences of a repeated daylight-saving hour share that wall value; the Game receipt retains the distinct UTC instant. Final synchronization verifies physical Event serialization and revalidates current source facts before acknowledgment. This projection does not register version-2 evidence with the version-1 live/pregame reader.
