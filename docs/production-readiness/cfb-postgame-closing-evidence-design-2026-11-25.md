# CFB postgame closing evidence — implementation proposal

Source-only proposal; no migration, CFB grade/resource or capture-recorder edits have been made. IMM05 establishes a real legacy snapshot overwrite and API evidence conflation; the inspected training consumers do not establish a training leak.

## Exact schema proposal

Reserve `2026_11_26_070000_create_prediction_postgame_enrichments.php`, forward-only retention on rollback. One table `prediction_postgame_enrichments`:

| Field | Type / constraint | Meaning |
| --- | --- | --- |
| id | unsigned bigint primary | Observed receipt order |
| prediction_feature_snapshot_id | FK restrict to prediction_feature_snapshots | Exact captured entry |
| sport / prediction_table / prediction_id | varchar16 / varchar64 / unsigned bigint, indexed together | Legacy forecast identity |
| game_table / game_id | varchar64 / unsigned bigint, indexed together | Explicit legacy game identity |
| evidence_type | varchar64 | Exact supported type closing_market_v1 |
| revision | unsigned int | Per snapshot/type append revision |
| supersedes_enrichment_id | nullable self FK restrict | Prior observed receipt |
| source_feature_hash | nullable char64 | Original claimed legacy hash, not falsely certified |
| entry_payload_hash | char64 | Canonical captured entry fingerprint |
| game_context_hash | char64 | Current final-game normalized context |
| quote_context_hash | char64 | Copied selected stored quote identity/observations |
| semantic_hash | char64 | Latest-receipt semantic comparison only; no global unique hash |
| source_integrity_status | varchar32 | verified_capture_v2 / legacy_unverified / mismatch |
| availability_status | varchar24 | available / unavailable |
| reason_codes | JSON | Explicit missing entry/quote, limits, hash/provenance admission |
| entry_context / source_quotes / output | JSON | Typed copied entry, stored quote evidence and normalized CLV |
| evidence_hash | char64 | Canonical hash of receipt identity/input/output evidence |
| observed_at | UTC DATETIME(6) | Actual evidence recording time |
| source_max_captured_at | nullable UTC DATETIME(6) | Actual selected quote observation time |

Only unique(snapshot,type,revision), lookup(snapshot,type,id), no cascade deletes, no ORM update/delete/numeric mutation (including quiet). This receipt is evidence, not a mutable grade or approval. Historical import baseline is not invented.

## Capture compatibility

Legacy recorder uses plain json_encode insertion order for feature_hash; MySQL JSON can reorder keys. A recompute mismatch alone is not proof of tampering. Prefer a CFB-only future capture marker in model_metadata.snapshot_integrity: schema=cfb-entry-payload-v2, algorithm=canonical-json-sha256-v1, content_hash over the exact features+outputs+market_context triple. The original legacy feature_hash remains unchanged. The new typed recorder requires the explicit capture marker and matching canonical hash for verified evidence. Old absent-marker rows remain legacy_unverified; no silent historical digest, feature or provenance rewrite. Future canonical checksum survives associative key reordering; desired SQLite/native-JSON tests must demonstrate that contract. Arbitrary trusted SQL can still rewrite both data and hashes; this is not a cryptographic authenticity claim.

## Recorder and grading diff

Add `CfbClosingMarketEvidenceRecorder::recordForPrediction(Prediction, Game): PredictionPostgameEnrichment` and a bounded game entry. Validate exact CFB model/table/game identity, same connection, final state and score presence. Lock game→legacy prediction→entry snapshot→current enrichment; acquire no provider work or new event lock inside those existing legacy locks. Copy entry side/line/capture identity from the source snapshot; query only stored CFB home-spread MarketQuote rows. Cap1000 rows and1MiB normalized evidence before receipt writes; limit+1 detects incomplete selection and records unavailable instead of silently truncating. Selection and decimal/timestamp normalization must retain current closing-point/CLV semantics, including existing pregame and kickoff cutoffs. Bind exact quote IDs and copied observation values to quote_context_hash; do not pretend mutable quote rows are universally immutable.

Remove CFB GradePredictions::additionalGradingUpdates' update of features/market_context/model_metadata. Record closing evidence after successful grading, independently from the grade idempotency decision so corrected stored closing evidence does not fabricate a new grade or rewrite a previous receipt. A duplicate bounded game execution reuses only the latest matching semantic identity while holding game→forecast→snapshot locks; any change appends. A→B→A appends revision3 supersedingB, never reuses obsoleteA. Concurrent duplicates serialize at the snapshot and converge on one current receipt. Scope remains explicit one game / bounded forecast set; no season backfill/provider refresh. Missing entry, legacy checksum or closing data is explicit unavailable evidence, not invented zero CLV. Historical already-enriched snapshots remain untouched.

## Read/API adapter diff

Add a fixed typed batch query keyed by feature snapshot IDs, filtering evidence_type=closing_market_v1 and selecting latest observed revision. `SportPredictionPresentationService` already batches feature snapshots; it would batch these receipts once and supply optional `closingMarketEvidence` via `SportPredictionPresentationData`. `SportPredictionResource::cfbSignalContext` retains pregame movement from the entry snapshot and adds a separately labeled `closing_market_evidence` object with type, phase=postgame, status/reasons, receipt/revision, source capture timestamps and CLV output. Existing closing aliases in market_movement, if retained for external compatibility, must be sourced from this receipt with explicit postgame provenance; historical values with no receipt must be visibly legacy_unverified, not silently certified or discarded. No resources/js usages of the closing fields were found, but external clients remain unknown.

The read path never records/retries evidence or contacts providers. UpdateAdaptiveCalibration's inspected snapshot usage selects preseason components, which stays unchanged. CFB scoring-training export uses canonical EventInputSnapshot, and generic TrustedSnapshotDataset supports NBA/NFL only; do not claim this proposal fixed a demonstrated training leak.

## Acceptance before deployment

Prove current snapshot overwrite first, then require raw snapshot triple/hash unchanged after grading; retain known CLV1.0 example using separately typed receipt. Verify exact capture/quote identity, final/current admission, missing/hash/legacy/over-budget unavailable states, duplicate semantic idempotence, append corrections, same-second observed ordering, immutable quiet/numeric/delete behavior, rollback on receipt failure, and batch query cost independent of page row count. Validate SQLite and disposable MySQL canonical checksum roundtrips, additive upgrade and current-lock behavior. API tests must show explicit postgame source and no write/provider side effects. No automatic historical repair, artifact update, retraining, approval or production operation is part of this proposal.

Approved corrections: all new observation dates use explicit UTC casts and UTC DATETIME(6), avoiding SQL TIMESTAMP session conversion; legacy quote timestamps remain copied/labeled existing storage semantics. Capture-integrity metadata is always computed/overridden by the recorder, never accepted from caller input. An existing firstOrCreate legacy row is not silently certified.
