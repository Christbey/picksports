# NBA review reuse deployment — November 21, 2026

Deployed **`4df92d6802cb8ba1356ad888d500347b4f2c6b56`** to Laravel Cloud production, deployment **`depl-a3484db5-60c1-4020-a293-005673bb16ec`**. Cloud completed successfully at **7:04:09 p.m. Central**. The isolated candidate was clean and the remote production branch still matched the expected `2dbf544c` baseline before promotion. The unrelated shared-workspace changes were not deployed.

**NBA review reuse remains disabled. Both analysis automation flags remain false.** All **145** staged environment values and their running-release counterparts matched the private keyed pre-deployment baseline. No production environment keys or values were changed. Private comparison guards were removed after verification.

## Post-deployment checks

Verified at **7:04:34 p.m. Central**, using authorized Laravel Cloud read-only console/database access and public HTTP checks:

- Exactly one additive migration applied: `2026_11_22_010000_create_nba_review_revalidations`. Ledger **355 → 356**; no candidate migrations pending. Both lineage foreign keys and the three-column unique identity are present. The new table contains **zero rows**.
- Effective `prediction_review.nba_provenance_reuse_enabled=false`; the reuse service returns false for both NBA and NFL. Source capture/research remain on their existing two-team gate, internal teams **2 and 26**, with the original **7:55:04 p.m. Central** expiry. No scope was widened or renewed.
- All **37 production NFL schemas** match the baseline. Protected NFL ingest/research/routes/config files remain unchanged; the two shared review files match the reviewed candidate. NFL game samples **1867** and **1857** retain their canonical prediction IDs **73992** and **73982**, research revision IDs **18642** and **18624**, schemas, compatibility policy and active-injury counts. Their existing outdated research applicability remains visible; deployment did not refresh or promote it.
- The NFL smoke executed with provider calls and queued jobs blocked, and detected **zero writes, provider calls or dispatches**. No NBA source refresh, research assessment or paid AI canary was run during this deployment. Existing NBA context remains two packets for game **1710**; observation/state teams remain 2 and 26.
- Public `/up`, `/api/v2/sports` and `/nfl` each returned **HTTP 200**. No API/frontend response contract changed. Pre-release regression coverage passed **233 tests / 1,336 assertions on both SQLite and MySQL**; disposable MySQL migration rollback/reapply was already verified and cleaned up.

## Next gate and recovery

Review these results before enabling reuse. The [single-game activation and rollback runbook](nba-review-provenance-reuse.md) remains authoritative. A bounded, explicitly authorized production reuse canary requires a future selected matchup, current approved evidence and an unexpired team gate. The existing gate must not be silently extended. Confirmed starters were unavailable in the previously archived packet; projections remain unconfirmed. Overnight/pregame acquisition and the production reuse canary remain gates before any automation activation. PDFs remain optional.

No immediate rollback is required by these checks. To stop future reuse after a later activation, set only `NBA_REVIEW_PROVENANCE_REUSE_ENABLED=false` and apply configuration through the normal Cloud deployment; it is already effectively false. Keep both automation flags false and preserve NFL/source settings. For code recovery, redeploy the prior successful `2dbf544c` release through Laravel Cloud. The additive unused table is compatible with that release. Retain all provenance, reviews and accounting; do not run migration down in production.

[Redacted deployment and verification evidence](nba-review-reuse-deployment-2026-11-21.json).
