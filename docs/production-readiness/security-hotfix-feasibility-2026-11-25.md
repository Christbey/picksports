# Isolated security hotfix feasibility

Date: November 25, 2026. **Candidate prepared and tested locally; not deployed.** No production code, schema, environment setting or Git ref was changed by this feasibility work.

## Candidate and compatibility

Base: verified deployed `611581146f240c5e038d47a8faa76bd08b0c0c22`. The coordinator assembled an isolated `git archive` checkout, not a Git worktree or branch, with an independent vendor copy and no production environment file. Its nine changed files are recorded in the [patch](security-hotfix-2026-11-25.patch) and [SHA-256 manifest](security-hotfix-manifest-2026-11-25.json).

The six runtime files are `AuthenticateApiV2Client.php`, `WebPushService.php`, `WebPushSubscriptionStoreRequest.php`, and the new `PushEndpointPolicy`, `PushDnsResolver`, and `PushHttpTransport` helpers. The remaining three are the new Sanctum/Web Push security tests and one existing push-controller fixture adjustment. Existing middleware/service/Form Request blobs in HEAD match the deployed base; the changes do not require unrelated branch history. Import retirement and research changes are excluded.

Existing schema, controller/model, asset storage, dependencies, VAPID configuration and DI container support the patch. The deployed push table already has the unique endpoint and 255-character storage contract. Composer lock/dependencies are unchanged. No migration, package, build configuration or environment change is included.

Independent hash verification confirmed all nine archived candidate files match the manifest, the patch hash matches, and all **356 migration filenames and bytes match deployed commit 611 exactly**. Those names equal the captured production ledger: zero pending migrations for this hotfix. Do not substitute the broader 359-migration readiness worktree.

The coordinator reported candidate-bound explicit SQLite-memory validation: **79 tests / 371 assertions in 3.98 seconds**, covering the scope/push fixes, native device-token compatibility and baseline OAuth configuration. Broader worktree totals are separate evidence, not a substitute for this candidate result.

## Later readiness findings

This minimal archive covers the six runtime files listed above. Subsequent account verification, tier lifecycle, publication delivery, result/settlement and grading findings are documented in the [continuation record](continuation-2026-11-25.md) and are not included in this archive. The archive is not a complete replacement for the broader readiness candidate or evidence that every newly identified P1 is remediated in production.

## Current official deployment capability

The current official [Initiate deployment API reference](https://laravel.com/cloud/docs/api/deployments/initiate-deployment) documents `POST /api/environments/{environment}/deployments` with an environment path parameter and no commit/ref request selector. Its returned `commit_hash` is response metadata; there is no documented SHA field to add speculatively to that API body. The installed CLI likewise accepts an environment ID and sends no SHA selector, verified in its unpacked source and compiled PHAR.

An exact commit **is documented through an enabled deploy hook**, using the `commit_hash` query parameter. The commit must belong to the environment's configured branch. That is a deploy-hook query contract, not an initiate-API JSON field. The same deployment guide explains that environment changes are staged until deployment and that deployment incorporates environment settings. Pinning code therefore does not independently exclude staged settings. [Official deployment and hook documentation](https://laravel.com/cloud/docs/deployments#deploy-hooks)

## Current blocker and controlled next steps

The coordinator's read-only remote lookup observed `main` at **`88e12ff4fee3127fb4c9e649d6a54f6d840a7187`**, different from deployed `61158114`. The archive candidate is not a published commit belonging to the configured branch. Do not overwrite/reset main, push this candidate into automatic deployment, assume a branch switch is harmless, or call a deploy hook to test its existence.

A controlled release must first review the remote/main divergence or explicitly review a branch/ref strategy; verify the exact environment and existing hook state; compare private keyed configured-versus-running settings, secrets/resource bindings, build/deploy commands and workers; and establish rollback to the previous exact release. No unrelated staged changes may be activated. Only then may a reviewed candidate commit be published and an authorized exact-SHA hook used if its branch-membership requirement is satisfied. Re-read resulting deployment/environment IDs and SHA, health and runtime file hashes; confirm worker replacement and unchanged migration ledger/settings.

## Exact resource identity for infrastructure actions

Do not use smart CLI name/branch/default resolvers for destructive or target-sensitive actions. Installed `EnvironmentResolver::from()` falls back after identifier resolution fails, and its base resolver catches lookup exceptions. Operations observed a deleted clone lookup resolving to the source object; no mutation followed that mismatch.

Use exact SDK resource requests or direct authenticated requests with literal IDs, reject non-success responses, and require returned resource type/ID, parent application and database/environment relationships to equal the requested allowlisted values before any subsequent operation. Never accept a fallback object, redirect to another target, inferred default, or successful response with the wrong ID. Validate resource deletion with an exact GET/404 rather than a resolver. This is a target-verification requirement, not a new production action performed here.

The coordinator separately completed the backup/restore drill and three migrations on an isolated clone and deleted that clone. Those results do not change the fact that the original production release/schema/settings remain unchanged and its security hotfix is still pending controlled rollout.
