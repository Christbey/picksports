# CBB intended-participant adjudication

This case-bound capability does not change model features, quality/calibration approvals, betting approval, snapshots, original results or prior evaluations. It uses existing source-file/import storage; no new table or general alias registry is introduced. Normal direct/reversed participant identities and other sports retain their existing grading contract.

## Two distinct decisions

Game7620's nine finite frozen revisions intend **Penn State Berks Nittany Lions** (local822/provider131640). Its retained event401921223 uses local887/provider124686 with the same identity; current provider team resources for both IDs return the identical unique slug and complete school names. The policy labels the conclusion a **derived reviewed intended-school inference**. ESPN did not publish a historical alias lineage; no equivalence of the frozen Elo/metrics is asserted or needed to grade the intended forecast. Its feature errors remain part of measured forecast quality.

Game7146's ten finite snapshots intend Paine Lions while the observed event uses Stillman Tigers. A reviewed withdrawal changes only the latest published forecast's publication_state, withdrawn_at and updated_at. All older superseded forecasts and existing evaluations remain unchanged. CBB current evaluation selection considers the latest originally published eligible revision including withdrawn, then stops at a withdrawn revision; it never revives an older superseded forecast. The command reports a reviewed withdrawn/ungradable forecast separately within skipped, never as evaluated success.

The literal policy pins exact event, phase, finite prediction/run/snapshot IDs and hashes, exact actual current official result, and retained event source hash/size. Inputs hashes are the exact stored MySQL JSON rendering, distinct from content_hash and provider wire bytes. Unknown cases, additional revisions, later results, source/body/provider-identity drift or unsupported policy refuse. A same-name runtime comparison never grants authority.

## Existing storage, honest authority

`picksports_review/cbb_evaluation_identity_v1` identifies normalized **internal reviewed authority**, not an ESPN observation. Its content-addressed decision body is pinned by the literal policy. Each application also retains a separate content-addressed `cbb_evaluation_identity_application_v1` body containing the exact target-bound reviewed plan/fingerprint, preimage digest, action, owned postimage and actual write clock. Both bodies have unique source registrations and one exact application link each. SQL source/link models are mutable: their status never grants authority or establishes immutable history. Every read verifies actual pinned bytes, exact registration/linkage and callback-free final evidence/identity/cohort seals.

The execution target includes physical UUID/database/environment (or explicit process-local SQLite identity), connection name and account hash on MySQL, plus producer code revision. This binds reviewed write plans; unrelated later code versions do not invalidate independently verified read-only facts. Current facts do not silently reattach a previous execution fingerprint to a new target.

The application clock is captured once at apply using application wall-clock UTC with six fractional digits. SQL owned fields receive the same captured instant projected to the explicitly recorded application timezone at seconds precision, preserving the existing framework local-naive timestamp convention; this is not a dry-run or provider timestamp. MySQL operator entry requires an already-UTC SQL clock; it does not change session/global settings. The application document preserves UTC6, the named SQL projection timezone and its exact seconds representation. Native timestamp/JSON parity must pass hosted CI; local native fixtures are not authorized for this task.

## Read-only versus operator capability

`CbbEvaluationIdentityAdjudication::inspect(gameId)` is the default preparation API. It reads existing retained evidence, returns the exact actual target/cohort-bound plan and fingerprint, and creates no object, source, link, result or grade. Normal grading/API/report consumers only read proof and never register or stage evidence. No HTTP, provider refresh, model replay or source acquisition is performed.

`apply(gameId, fingerprint)` is a standalone console-only internal operator capability. It is not invoked by API, scheduler or grading reads. Protected production-data approval and a separately reviewed bounded transport remain required before invoking it on production. No production execution is implied by deploying or testing the code. Actual operator commands/production wrappers and fresh fingerprints must be reviewed after code qualification; there is no invented existing CLI in this guide.

Apply locks the owned event, full finite prediction/run/snapshot/result/team cohorts and preserves all unowned fields, including existing evaluations. The exact reviewed fingerprint is rechecked under the owned transaction. A full callback-free postimage seal follows callbacks/proof IO. Failure rolls back SQL business/provenance rows; content-addressed objects written before rollback can remain as unregistered candidates, so this is not an all-storage atomicity claim. Do not delete arbitrary orphan objects during recovery.

On uncertain commit, use fresh read-only inspection/current proof and authenticated application fingerprint/target to determine whether the operation actually committed before retrying. A matching already-applied decision is a no-op; it never writes a second acquisition-time-only receipt. The original document/clock/linkage remains preserved.

## Exact conditional footprint and consumers

For each previously unregistered case: at most two private JSON objects (each<=64KiB), two source rows and two import links.7146 additionally updates only the latest published prediction's three lifecycle fields.7620 leaves forecasts/results untouched; ordinary grading subsequently appends an identity-qualified current-result evaluation using existing immutable evaluation revisions. Both stages require fresh actual inspection; the configuration contains source facts, not a live production execution fingerprint.

Current API/quality/calibration/backtest/readiness selection shares `CanonicalSportPredictionQuery`; verified7620 identity coverage is bound again inside the actual SQL to exact event/revision/run/snapshot JSON, current result head/hash/orientation/scores and complete source/application/link row predicates. An earlier successful proof is not a naked ID exception. Current evaluation requires the adjudication decision/application provenance.7146 withdrawal naturally removes published current coverage, while historical/as-of archive readers and prior result lineage remain unchanged.

No deployment, source registration, withdrawal, grading, provider request, production data mutation or cleanup is authorized by this document alone. Source interpretation and native/whole-suite qualification must be independently reviewed before any production operator action.
