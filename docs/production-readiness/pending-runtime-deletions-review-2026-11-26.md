# Pending runtime deletion source review

Read the complete HEAD versions of four deleted runtime classes and the removed profile test. None of the four runtime class names has a literal app/routes/tests/resources/config reference in the current tree. This is useful evidence, not proof against external integrations, dynamic class construction or deployment archives.

- `TunePossessionCoefficient` is an unbounded exploratory coefficient search, with repeated per-team queries and no step/range admission. Its removal does not alter a located live model path. No external data or calibration job was run.
- `TeamLogoStorage` is an empty alias of `SportsAssetStorage`; no current alias caller was found. The current asset service is not certified by reading the deleted alias.
- `NotificationTemplatePreviewService` is an unused preview implementation that could render stored Blade markup and used fallback sample betting values. No current preview route/class caller was found. Removal does not by itself certify the active notification rendering/transport path.
- `TeamRecordService` is an unused dynamic-table record patcher using default connections, one final-status spelling, no as-of cutoff, and tie/missing-score ambiguity. Retaining its deletion avoids reintroducing those semantics. Current query/metric owners require separate review.
- The five original profile tests remain in `tests/Integration/SQLite/ProfileUpdateTest.php`. The diff adds only standalone SQLite migration/test lifecycle setup required for the real account-deletion commit boundary; the original five test bodies are retained. Earlier focused profile/billing verification has its own receipts. No test-body coverage was removed here.

The forty pending deletions remain visible in the inventory. This report does not restore files, infer who deleted unrelated documents, or certify every deletion's release intent. The companion JSON records prior source hashes and scope for these five paths.
