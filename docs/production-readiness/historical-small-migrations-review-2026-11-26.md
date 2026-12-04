# Historical small migration breadth — November 26, 2026

Read all 20 complete migration files in the [coverage record](historical-small-migrations-coverage-2026-11-26.csv), spanning March7–16, 2026. This is a source review of historical migration bodies; none was rewritten or run against production.

The cohort covers removal of digest/onboarding records; submissions; futures team references; last-active/age fields; bet selections and a retired field; CFBD/odds mappings; CFB ratings, affiliation and postseason fields; CBB seed/bracket/group fields; and invitations. Explicit local FK targets, nullable reference deletion behavior, index scopes and rollback bodies were read. The source review exposed the submission page_url255 versus accepted2048 mismatch, now repaired through a separate [forward-only migration and native controls](submission-context-capacity-review-2026-11-26.md).

Historical data effects must remain visible:

- Digest cleanup deletes matching template/default records and has no restoration body. Onboarding cleanup drops progress and removes matching queued/failed job payloads; its comment explicitly supplies no restore path. No claim is made here that every historical payload encoding matched the SQL LIKE pattern or that all retired jobs were removed from production.
- Dropping publics_side discards its values. Down recreates a nullable column; it does not recover that data. Other drop-column/table down methods likewise are not a data recovery plan.
- The age_verified_at migration fills missing values from created_at/current time. Those backfilled values alone do not prove a contemporaneous user age attestation. The current account flow and any legacy provenance claims require their own evidence; this review did not reclassify users or change signup policy.
- Futures nullable polymorphic references do not themselves enforce an allowed class or cross-sport ownership. Dedicated nullable CBB/WCBB FKs and their deletion behavior have a different scope from the morph columns.
- CFBD mapping uniqueness is by provider team ID; season affiliation uniqueness is team+season. These declarations do not validate provider identity completeness or conference history.
- The initial bracket user+season uniqueness and subsequent nullable group reference were read as chronological schema declarations. This review does not infer that a single migration is the final current bracket product contract; current API/UI and later migrations remain authoritative.

The disposable native schema runs associated with the submission repair installed the chronological history, but they did not replay every historical destructive migration over a populated predecessor or execute all down methods. Source-read status must not be substituted for that missing behavior evidence. The complete 24-candidate upgrade proof has a separate, explicit preservation scope. No new provider, source-data refresh or deployment occurred.
