# NBA adapter deployment — November 21, 2026

**Deployed successfully with capture, structured adapter and new automation off.** Production is serving reviewed commit `f0c25a071dbe4209ba71bbba3c78fb5828c802d7` on deployment `depl-a3480bc1-1a76-409f-b403-54dcb8927684`. Cloud completed deployment at `2026-11-21T21:59:46.000000Z`. Activation is deferred pending review.

The exact clean candidate was fast-forwarded to `main`; Cloud automatically built and deployed it with the existing `php artisan migrate --force` deployment command. No Cloud environment settings were added or changed. The unrelated development workspace was not staged, reset or deployed. The [release candidate record](nba-adapter-release-candidate-2026-11-21.md) contains the prior 107-test MySQL/SQLite regressions, live nonproduction end-to-end canary and asset build.

## Subsequent limited activation

The [BOS/SAC production canary](nba-limited-production-canary-2026-11-21.md) now records a separately authorized, two-team, expiring scope on `41d2ab41`, with analysis automation still off. The original off-by-default deployment verification below remains historical evidence.

## Production verification

- Migration ledger advanced from **352 to 354**. Exactly `2026_11_21_120000_create_nba_injury_observation_tables` and `2026_11_21_130000_add_nba_injury_acquisition_ordering` were applied. No candidate migrations remain pending.
- All four NBA snapshot/entry/receipt/state tables exist with their foreign keys. Receipt acquisition/projection columns and unique acquisition index are installed. All four tables remain empty; no capture was activated.
- `nba.injuries.observations_enabled=false` and `nba.injuries.research_adapter_enabled=false` are verified in deployed cached configuration. Both variables remain absent from the unchanged Cloud environment, so the reviewed defaults apply. Analysis scheduler and publisher are both false.
- Private keyed comparisons verified **all 141 configured Cloud variable values** matched the running environment before deployment and remained unchanged afterward. Existing manual NBA research/review capability, NFL research, canonical readers/writers, daily AI settings and unrelated settings were preserved.
- **37 NFL table schemas** match their pre-deployment fingerprints, ignoring only ordinary auto-increment counters. **9 protected runtime source/config/route files** have identical before/after hashes, including the shared injury base/NFL retirement hook and NFL research compatibility path. The candidate's earlier isolation check covered 537 protected baseline files.
- Read-only production service checks for NFL games **1869 and 1857** returned the identical canonical prediction IDs, stored research revision IDs, compatibility policy and active injury counts observed before deployment. The verification produced zero database writes, provider calls or queued jobs. These were authorized console-service reads, not authenticated sports API responses; no API credentials were minted.
- The sampled NFL research summaries were already `unavailable`/`outdated` before deployment and remained so. This verifies compatibility and preservation, not fresh NFL research readiness. No research retry or provider refresh was run to change those statuses.
- The disabled source-only NBA command returned its expected refusal before game lookup. No structured ESPN sources were registered in production.
- Standard curl GETs returned **HTTP 200** for `/up`, `/api/v2/sports` and `/nfl`. A preliminary Python HTTP client received Cloudflare 1010; standard curl resolved the client-specific restriction without changing site security or authentication.

The prior available production snapshot was rechecked before deployment (`db-snapshot-a34696f4-669c-486d-9f7a-48903f962e57`, created `2026-11-21T04:35:56.000000Z`). It was not restored or modified. Migration execution occurred only through the authorized release pipeline; verification transactions were explicitly read-only.

See the [redacted command IDs and before/after evidence](nba-adapter-deployment-2026-11-21.json). No new NBA acquisition, structured source ingestion, AI review, PDF processing, source registration or analysis automation was enabled or dispatched.

## Next review and rollback boundary

Review production installation and the [unexecuted activation/rollback sequence](nba-adapter-release-candidate-2026-11-21.md#review-and-future-rollout-sequence--not-executed) before enabling either new gate. Capture activation affects all existing NBA injury jobs, including scheduled all-team ingestion; a limited production rollout needs an agreed admission scope. Material review deduplication/original interpretation validity, storage retention and overnight freshness remain gates before automation.

Both gates are already off, so no feature rollback is needed. If code rollback is required, the previous production commit `39807a44a55187fa3d7b2f15a54f3d876a2a0742` is compatible with the additive schema. Retain all tables/evidence and existing NFL/manual NBA settings; do not run destructive migration downs or purge queues/accounting as routine rollback.
