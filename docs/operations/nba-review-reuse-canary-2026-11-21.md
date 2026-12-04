# Limited NBA review reuse canary — November 21, 2026

**Passed for new identical injury observations in SAC–BOS, game 1710.** Exactly **one OpenAI request** produced one immutable review. A genuine second injury acquisition appended provenance to the same review with **zero further OpenAI requests**. The application read path returned that review as current, preserving its original paid time, expiry and accounting. This is a limited injury-observation proof using a freshly acquired, retained context packet; it does not certify full context recapture reuse.

Production remains on `4df92d68`. Only `NBA_REVIEW_PROVENANCE_REUSE_ENABLED=true` was added, applied by successful Cloud deployment `depl-a3485047-ec10-4722-8c72-7733e8d95827` at **7:11:20 p.m. Central**. All **145 unrelated staged and running environment values are unchanged**. Analysis scheduler and publisher remain **false**. The existing source gate still admits only internal teams **2/BOS and 26/SAC**, expiring at **7:55:04 p.m. Central**. Neither team admission nor time was expanded. The NBA reuse flag is enabled; it does not itself schedule acquisition, research or paid work.

## Source revalidation

At 7:07 p.m., a canonical forecast was available but research was outdated after a newer injury ingestion. The source-only phase reacquired the two already-approved ESPN injury collections and the nine approved event/depth/history context responses. **17 ESPN requests** completed without an AI call, queue dispatch, forecast generation, approval write or NFL write. Source registration/approval was not changed, and no PDFs were used. Shared cache settings were untouched; a process-only cache bypass ensured genuine network observations.

Research report **2609**, assessed at **7:08:22 p.m.**, was current/partial with availability, lineup, rotation and rest/travel coverage on both sides. Context snapshot **3** retains all raw response envelopes and original observation times. Lineups remain projected and unconfirmed; conflicts and missing two-sided evidence were retained.

After the paid review, another **8 ESPN requests** obtained genuinely new injury observations at **7:12:47 p.m.**. BOS receipt **17 → 19** and SAC receipt **18 → 20** retained their original content snapshots **1 and 2**. Report **2610** was current and had an identical material/content comparison hash. The still-fresh context packet was not recaptured or timestamp-refreshed during this second phase.

## Paid review and no-purchase reuse proof

| Check | First review | After new observation/reconciliation |
| --- | --- | --- |
| Work item | 2, succeeded | Same 2, succeeded / `unchanged_evidence_revalidated` |
| AI generation | 3966 | Same 3966; generation count remains 1 |
| Immutable review | 2 | Same 2; revision count remains 1 |
| Provenance associations | 1 | 2, both referencing review 2 |
| OpenAI requests | 1 | 0 additional |
| Paid review time | 7:12:27 p.m. Central | Unchanged |
| Review expiry | 9:00 p.m. Central, kickoff | Unchanged |
| Decision | Pass; no selection | Same pass; no approval granted |

The new full desired fingerprint differs, while the material comparison hash is identical. The runner returns `not_due` for the revalidated successful work. Repeated reconciliation is idempotent. Full original review and generation/accounting row hashes match before and after. Provider requests and writes to immutable reviews, paid accounting, NFL tables, forecasts and approvals were explicitly blocked during the reuse phase. Game-page service reads detected zero writes and retained the original `reviewed_at`. No jobs were dispatched.

Generation 3966 records **7,223 input tokens and 173 output tokens**. Its measured dollar cost remains unavailable (`cost_usd=null`, `unpriced_reserved`), so the existing **$0.05 reservation** remains intact. That is a reservation, not a measured charge or claimed dollar saving. No second generation or reservation was created. Generated narrative/confidence is interpretation, not validated betting probability; the deterministic decision remains pass.

The intrinsic review expiry does not extend source applicability. Gate expiry at 7:55 p.m., changed observations, expired/revoked evidence, forecast/approval changes or later game state can make presentation outdated before 9 p.m. With automation off, further ingestion may require an explicit assessment/reconciliation; this canary did not enable that orchestration.

## Preservation and remaining gates

The two NFL smoke samples (games **1867** and **1857**) retain their canonical prediction IDs, research revision IDs, schema, compatibility policy and active-injury counts. All **37 NFL schemas** match the pre-canary deployment snapshot. Both NFL checks were read-only with zero provider calls/jobs/writes. No NFL switch or schedule changed. Ledger remains **356**, no pending candidate migrations. `/up`, `/api/v2/sports` and `/nfl` returned HTTP 200.

**Keep automation off.** Before broader activation, review these results and address full context recapture identity plus overnight/pregame acquisition. Code inspection found that the historical-team synthetic content hash in `GameContextEvidence` includes raw-boxscore references containing the context snapshot ID. A new context packet can therefore invalidate reuse even when bodies/claims match. The conservative service will require new work rather than ignoring that hash. This path was not exercised by the retained-context injury canary. The [source refresh plan](nba-source-refresh-plan.md) records the needed producer fix and cross-packet regression. No extra paid request was made to test or bypass this limitation.

Recovery: set only `NBA_REVIEW_PROVENANCE_REUSE_ENABLED=false` in Laravel Cloud and apply configuration through the normal deployment. Keep analysis scheduler/publisher false and preserve all NFL/source settings. Retain immutable reviews, source packets, associations and accounting; do not erase the paid review or run migration down. The existing team/source expiry automatically stops admission without erasing evidence. See [the activation and rollback runbook](nba-review-provenance-reuse.md).

[Redacted source, accounting, lineage and verification evidence](nba-review-reuse-canary-2026-11-21.json).
