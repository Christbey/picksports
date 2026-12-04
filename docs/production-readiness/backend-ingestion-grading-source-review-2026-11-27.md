# Ingestion, grading and account source review — November 27, 2026

Twenty substantive previously current-hash-uncovered services/actions received full source reads. Two full dependencies clarify relationship and schedule behavior; targeted model/caller excerpts are not counted as complete model audits. Exact hashes and ownership invariants are recorded in coverage. No application code changed and no PHP/native/provider/model execution occurred. Private regression drafts remain unexecuted and outside the checkout. These later documentation additions are excluded from the running frozen full-suite checkpoint.

## Prioritized source concerns awaiting actual controls

**MLB score reconciliation.** ReconcileGameScoreFromTeamStats first queries exact game/team/side, then falls back to game/side without team identity. An unrelated team's home-labeled row can therefore become a proposed home score by source inspection. Supported ESPN SyncTeamStats and SyncGameDetails invoke this action, in addition to the operator CLI. Private controls cover dry-run and applied refusal with wrong-team rows and the genuine-zero exact-team positive. They have not run; no production malformed-row occurrence, concurrent race or remediation success is claimed. Later repair must preserve model/receipt guards and explicitly trace connection/lock ownership, rather than treating force as permission to guess identity.

**NFL quarterback identity repair.** matchesFinalGame uses is_numeric followed by integer coercion for source scores and does not compare createFromFormat's resulting date back to the original calendar text. A fractional score can collapse to a stored integer, and an invalid source calendar date can roll forward into a matching date. Private controls include direct identity checks and an actual local sync callback preserving all stored fields when the source score is fractional. No network source is required. These remain source-established hypotheses until execution.

**NFL depth links.** GameDepthChartLinkRecorder prefers a cached canonical kickoff and otherwise parses the raw legacy game clock. That path does not call the current NflGameStart imported-missing-clock classifier. A private paired test constructs exact missing-import metadata and a cached event, plus genuine observed-midnight control, to distinguish unavailable kickoff from zero clock. It has not run; cached event presence alone is not a new availability certificate. Existing link snapshots remain immutable and are not rewritten.

## Secondary concerns and explicit limits

NflBoxscoreSourceArchive verifies source/event/team identity, compressed and raw byte ceilings, and checksums. It still decodes up to eight MiB JSON without lexical token/depth admission; byte bounds alone do not certify allocation under128 MiB. Recording also starts from an already-materialized source array. A future dense checksummed fixture must prove the allocation boundary before extending the existing neutral JSON helper; no OOM or production failure was induced here.

NFL ResearchSpendGuard remains separate from the repaired generic review-spend path. It materializes last-day metadata before summing, and its accountedCost returns non-null negative costs unchanged. Callback-not-called and resource controls are needed before repair; no paid request was executed. Pricing, approval, quota policy and provider identity are not retuned by this review.

NflOddsHistory pins count/MAX(id) before selecting at most three bodies. This protects against later higher-ID appends but the GameOddsSnapshot model itself does not enforce append-only retention; concurrent deletion/update and source freshness are separate assumptions. CFB/CBB resolved-team schedule overrides update status/score fields while omitting date/time from existing rows; whether schedule reschedules should override other authoritative observations requires an actual source fixture and explicit policy, not a speculative clock rewrite.

## Invariants traced without new defect claims

UserBetPredictionReferenceResolver validates supported type/sport and numeric/ULID reference forms. The suspected missing nested relation is resolved by AllowedPredictionMorphTo, which loads game/event identity for both eager and lazy results; no defect was established there. Missing allowed legacy references remain representable without inventing another prediction.

Shadow prop grading validates frozen identity/fingerprint and records pending missing actuals instead of zero. SnapshotEvaluationProjector retains null unavailable values, push/winner distinctions and explicit bookmaker-versus-margin conversions; finite/range and full settlement acceptance require their owning producer tests. Player EPA is labeled a box-score estimator, not observed play EPA. MetricValidator logs warnings rather than refusing writes or certifying calibrated ranges.

Team-metric snapshot capture/backfill uses explicit caller dates and upsert identity; that does not establish immutable historical observations or race-safe cross-source reconstruction. Structured NBA injury evidence checks canary/config/source/receipt/roster/time gates and makes no numerical adjustment. Canonical release registration binds configuration/code evidence and delegates approval; reading it does not approve a release. Historical odds retain their explicit sport-key state in a try/finally and rely on the shared action's acquisition contract. No registration, backfill, provider fetch, grading or account mutation was performed in this source pass.

## Subsequent scoped evidence

The MLB wrong-team concern was subsequently reproduced and repaired in [MLB reconciliation exact-team identity](mlb-reconciliation-team-identity-2026-11-27.md). The QB/date and depth-clock concerns were subsequently reproduced and repaired in [NFL source identity and clock admission](nfl-source-identity-clock-admission-2026-11-27.md). Their later source hashes supersede those three runtime rows for current-source claims; this initial source-only receipt remains historical. Secondary source concerns above have not gained runtime acceptance from those repairs.
