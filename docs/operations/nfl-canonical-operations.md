# NFL canonical operations

Scope: operating principles for canonical NFL forecast publication and evaluation. Reviewed November 17, 2026 from repository source references; no active production flags or deployment state were verified. Start with [production access](production-access.md).

## Inspect before changing anything

Confirm the selected calculation release, read/write flags, last successful pipeline heartbeat, worker backlog, published revision lineage, and target kickoff. Check command signatures with `--help` and inspect readiness for the requested season/week. A valid response must identify its forecast source; an imported legacy row alone is not proof of a verified native calculation.

Publication must retain immutable input, calculation, market and prediction identities. Keep stored source observation times distinct from query time. Do not run generation, evaluation, sync, or research retry merely to inspect a game. Any repair must preserve old records and have a bounded explicit scope.

## Recovery checks

A successful command or deployment is not sufficient: verify target-game completeness, safe published revision, correct release/source metadata, freshness, evaluation coverage, and retained research revision links. Confirm both queues have workers and distinguish dispatch from completed execution. Repeated forecast runs must not multiply independent game samples.

## Legacy rollback before managed release authority

The following historical procedure applies only before managed NFL release authority is enabled and after verifying the legacy reader remains qualified. For managed tabular activation, use the bound recovery procedure below; changing reader flags or downgrading to code that ignores authority is not a release rollback.

If generation or API smoke tests fail before managed authority:

1. Keep or restore `PREDICTION_LIFECYCLE_NFL_CANONICAL_READS=false`; this returns
   reads to the legacy path without deleting audit data.
2. Set `PREDICTION_LIFECYCLE_NFL_CANONICAL_PIPELINE=false` only to stop new
   canonical writes. Expect the independent readiness sentinel to fail and
   alert until the incident is resolved.
3. Leave research enabled unless it is the failing subsystem. To stop new web
   research, set `NFL_RESEARCH_PIPELINE_ENABLED=false`; existing evidence and
   revisions remain immutable and readable.
4. Do not delete or mutate published predictions, feature snapshots, market
   snapshots, decisions, or settlements. Roll back application code and
   environment configuration instead.
5. Do not reverse additive lineage migrations as an incident shortcut; retain the
   audit data while restoring a compatible release/configuration.


## Bound tabular release workflow

Source contract reviewed December 3, 2026. This describes the implementation, not a claim that it is deployed or that a candidate is ready. Use the [release procedure](production-release-procedure.md) for source/schema/runtime qualification and [production access](production-access.md) for the approved execution target. Preserve the approved baseline, original reports and real shadow evidence.

`nfl:tabular-release` prints JSON. With no operation it defaults to read-only `assess` and requires an explicit candidate public ULID. Inspection can materialize verified files in private cache but does not write approval, lifecycle or training state. A successful inspection exits zero even when eligibility is false: inspect the result fields. An apply failure is not a success receipt. If transport observation expires, inspect the same command and authoritative receipt rather than resubmitting an accepted mutation.

Candidate versions are explicitly bound `1.4.x` hybrids; recovery versions are separate `1.5.x` copies of the original full-model configuration. Do not use the generic rules registration/approval path for either. Each mutating operation requires the exact hash from its corresponding fresh inspection. Unexpected options are rejected; there are no threshold overrides, provider refreshes, training jobs, customer messages or artifact promotion actions in this command.

Standalone inference rechecks the fresh numeric frame after execution. The home/away depth-chart `as_of` values are advancing query cutoffs, not provider observation times: valid query clocks may advance no later than their respective capture clocks. The comparison still requires identical features, outputs, QB identities, source observation/update timestamps, source snapshots, availability and market binding. The original capture, query clocks and content hash remain intact in the frozen forecast. Invalid or backwards clocks, source changes, runtime changes and reaching kickoff refuse preparation; a passing preview grants neither publication authority nor live evidence credit.

### Neutral registration and read-only review

Resolve the exact artifact UUID and original baseline release public ULID from current registered evidence. The following variables stand for inspected identities and hashes; do not guess them. Registering drafts does not select them or change customer forecasts.

```bash
php artisan nfl:tabular-release inspect-draft \
  --artifact="$NFL_ARTIFACT_UUID" --baseline="$NFL_BASELINE_PUBLIC_ID" \
  --market=win_probability --market=spread --release-version=1.4.0
php artisan nfl:tabular-release register-draft \
  --artifact="$NFL_ARTIFACT_UUID" --baseline="$NFL_BASELINE_PUBLIC_ID" \
  --market=win_probability --market=spread --release-version=1.4.0 \
  --plan-sha256="$NFL_DRAFT_PLAN_SHA256"
php artisan nfl:tabular-release inspect-recovery-draft \
  --candidate="$NFL_CANDIDATE_PUBLIC_ID" --release-version=1.5.0
php artisan nfl:tabular-release register-recovery-draft \
  --candidate="$NFL_CANDIDATE_PUBLIC_ID" --release-version=1.5.0 \
  --plan-sha256="$NFL_RECOVERY_DRAFT_PLAN_SHA256"
php artisan nfl:tabular-release inspect-source --candidate="$NFL_CANDIDATE_PUBLIC_ID"
php artisan nfl:tabular-release assess --candidate="$NFL_CANDIDATE_PUBLIC_ID"
php artisan nfl:tabular-release review-activation \
  --candidate="$NFL_CANDIDATE_PUBLIC_ID" --recovery="$NFL_RECOVERY_PUBLIC_ID"
```

Review the exact report/dataset/schema/package/producer bindings, current qualified code, at least three valid chronological windows, unchanged per-market performance thresholds, and actual source-matched live witnesses. Existing minimums are 25 distinct qualified pregame observations and 10 settled decisions per selected market; stored criteria may be stricter. Synthetic fixture controls, repeated observations of one game and future settlements supply no credit. Total remains on its original baseline. Selected forecasts do not inherit baseline confidence or betting approval; their separate betting policy remains explicitly unqualified.

### Separate artifact promotion and activation

Verify cached `app.code_version` matches the current deployed commit before registering or qualifying a release. Cloud uses its validated `LARAVEL_CLOUD_COMMIT_SHA`; non-Cloud environments retain the existing source-version fallbacks. Missing or malformed Cloud metadata must not be replaced with a guessed manual value. Recheck both web and worker deployment/configuration after rollout.

Cloud may inject its commit after build-time configuration caching. Application service registration reconciles this one provenance value with raw, validated platform metadata after loading the cache. A present invalid value clears the effective revision; absent platform metadata retains the cached non-Cloud behavior. Verify `config('app.code_version')` after full application bootstrap on CLI, web and managed workers. Reading the generated cache file alone does not verify the effective serving revision. This reconciliation does not rewrite the cache file or alter model approval.

Keep `NFL_ML_CANONICAL_ACTIVATION_ENABLED=false` and the qualified-code pin unset during ordinary deployment and private evidence collection. Neither an enabled flag nor a passing report selects a release. `eligible_for_promotion_review` separates scientific/live evidence from actual artifact promotion; `eligible_for_activation_review` additionally requires the selected markets to be promoted.

The existing `sports:evaluate-model-promotion` command **writes evaluation/cache/status state even without `--promote`**. Do not use it for read-only inspection. After the concrete scientific review passes and explicit user approval names the exact artifact and markets, the existing promotion action is:

```bash
php artisan sports:evaluate-model-promotion "$NFL_ARTIFACT_UUID" \
  --market=win_probability --market=spread --promote
```

Use only the approved passing markets and unchanged criteria; do not supply report replacements or threshold overrides. This action can retire overlapping promoted markets on other artifacts: include those exact affected identities in the approval review and preserve their prior evidence. A zero exit code is not proof of promotion; verify actual per-market status. It does not activate the canonical release.

Then re-inspect after promotion/cache changes. Under separately qualified final deployment configuration, set `NFL_ML_CANONICAL_QUALIFIED_CODE_REVISION` to the exact running application revision and explicitly enable the activation action. Configuration changes invalidate old review hashes: perform a fresh `review-activation` under the final configuration, present that concrete plan and recovery identity for explicit user approval, and apply only its reviewed hash/reference.

```bash
php artisan nfl:tabular-release review-activation \
  --candidate="$NFL_CANDIDATE_PUBLIC_ID" --recovery="$NFL_RECOVERY_PUBLIC_ID"
php artisan nfl:tabular-release activate \
  --candidate="$NFL_CANDIDATE_PUBLIC_ID" --recovery="$NFL_RECOVERY_PUBLIC_ID" \
  --plan-sha256="$NFL_ACTIVATION_PLAN_SHA256" \
  --actor="$NFL_OPERATOR" --reason="$NFL_ACTIVATION_REASON" \
  --approval-reference="$NFL_ACTIVATION_APPROVAL_REFERENCE"
php artisan nfl:tabular-release receipt
```

Activation atomically retires the original baseline, approves the selected hybrid, advances managed authority and appends the exact transition receipt. It neither promotes an artifact nor generates a forecast. Verify receipt generation/source/target and active release, then verify fresh pregame revisions from the existing approved pipeline: selected values and per-market provenance, actual baseline total, SQL/UTC6 chronology, frozen quotes, API/dashboard visibility and grading. Do not add provider refreshes or research retries. Preserve public shadow/auto-selection/auto-promotion safeguards. Keep the qualified-code pin valid while the selected candidate publishes; the activation-enable flag alone is not a runtime stop switch.

### Bound recovery after managed activation

Retain the managed authority fence and use the pre-registered recovery identity. Do not resurrect the retired baseline row, clear authority, delete evidence, roll back additive migrations, or restore binaries that cannot honor the managed protocol. The recovery path does not need candidate files, reports, live-evidence counts or activation enablement; it still requires the original baseline configuration and numeric producer to match the qualified runtime. Restore compatible authority-aware code/configuration first if that binding has drifted.

```bash
php artisan nfl:tabular-release review-recovery
php artisan nfl:tabular-release recover \
  --plan-sha256="$NFL_RECOVERY_PLAN_SHA256" \
  --actor="$NFL_OPERATOR" --reason="$NFL_RECOVERY_REASON" \
  --approval-reference="$NFL_RECOVERY_APPROVAL_REFERENCE"
php artisan nfl:tabular-release receipt
```

Obtain explicit approval of the concrete recovery plan, then verify the new receipt, incremented generation, retired candidate and approved distinct recovery release. Existing published history stays immutable and readable; fresh pipeline revisions must establish restored baseline coverage. Clearing the candidate qualified-code pin refuses new candidate publications while investigating, but does not restore forecasts by itself. Keep canonical reads and the shared authority fencing intact, and verify baseline publication, health and queue/scheduler behavior before closing recovery.

### Native JSON capture representation

New NFL input captures normalize through the destination MySQL JSON representation before the snapshot content hash is computed. This uses only bounded `SELECT CAST(? AS JSON)` reads on the captured physical PDO and requires a second conversion to be a fixed point. MySQL can change more than one binary double by one ULP during JSON storage; a pre-storage PHP hash alone therefore does not prove the retained representation. No numerical rounding heuristic or global hash-policy change is used.

The capture metadata records `nfl-native-json-capture-v1`, the original canonical and normalized input hashes, driver/storage-version fingerprint and code revision. The original canonical hash explicitly covers builder inputs before the optional clock envelope; the normalized hash covers the final stored inputs including that envelope. Business inputs normalize before the owning clock envelope is created, and the final envelope must remain strictly JSON-type/float-bit stable. Original clocks, source timestamps, Elo provenance and normal publication guards remain intact. Recommendation configuration hashes are computed at their owning boundary after storage normalization. Independently hashed tabular/training capsules are never silently rehashed; conversion drift in those capsules refuses capture until their own contract is qualified. The existing persisted-input guard still runs before calculation.

Historical snapshots are not rewritten or rehashed. Snapshot104960's failure was tied exactly to two original calibration-input doubles through read-only diagnosis; fixing the producer does not attest that row or authorize regeneration. Subsequent ordinary pipeline attempts must create or reuse independently valid stored inputs under all existing source/release guards. Local SQLite verifies the text-storage control; native MySQL qualification is required for the double-conversion regression. This change does not activate Elo, grant forecast/research approval or certify full pipeline health.
