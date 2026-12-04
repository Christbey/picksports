# Source instants, probability endpoints and executor test contracts

Reviewed November 27, 2026. Five source/test paths were adopted only after live preimages matched the frozen parent and final proof hashes. Two additional shared prediction services received full source reads. This is scoped local acceptance; the failed full checkpoint remains failed.

## Source instant ordering

`CanonicalTeamInputSnapshotBuilder::latestTimestamp` sorted ISO timestamp strings lexically. The builder mixes ordinary application-offset timestamps with MLB UTC schedule-observation evidence. Two deterministic actual-method controls selected the wrong instant: a 01:00 −05:00 update lost to 05:30 Z, and a later civil date at +02:00 beat a later actual UTC instant. Before: two failures, two positive controls, seven assertions. The method now parses each supplied timestamp and compares instants, retaining the winning value's original timezone representation. This avoids an unrelated conversion of legacy SQL carriers. Equal-offset ordering and all-unknown inputs remain supported.

The source timestamps themselves and numerical model weights are unchanged; newly captured maximum-availability metadata is corrected. Mutable updated_at fields remain mutable record timestamps, not externally attested provider observations. Historical snapshots were not rewritten. The lexical timestamp issue was not a claim that all current capture clocks or inputs were invalid.

## Certain playoff outcomes

`NflPlayoffRandom` uses an inclusive high-31-bit draw and divides by that same maximum. A deterministic extreme-draw control showed probability one returning false. Before: one failure, four positive controls, six assertions. The fix still consumes the draw before accepting certainty, preserving stream advancement and the existing interior-probability comparison. It does not change the denominator, fit weights or seed policy. Real seeded construction still demonstrates independent score/outcome streams. This endpoint correction is not a calibration or predictive-performance certificate.

## Existing executor test expectations

The November 27 complete suite's three failures came from the existing LocalTrainingExecutor unit file omitted from the earlier focused repair cohort. Two exact environment-map assertions expected only six entries; they now check all intended thread/path/runtime controls plus explicit synthetic secret removal. Argument, working-directory, timeout, NFL option and failure checks remain. The incomplete JSON fixture now expects the earlier structural refusal, and an additive balanced-but-malformed fixture still requires JsonException from the decoder. No process restriction or input guard was weakened.

## Verification and review limits

Final combined scoped result: **73 tests / 367 assertions passed**, 5.50 seconds reported by Pest, PHP memory limit **128 MiB**. It includes the original executor tests, actual synthetic PHP-child environment tests, new instant/endpoint controls, existing canonical college/football lifecycles, playoff units and NFL forecast command/API consumers. The proof derives from the completed immutable 6,416-file checkpoint plus exactly five declared overlays; all 6,418 effective source hashes stayed unchanged. It does not include later source-fence, ingestion, presentation or serializer changes. No production or paid-provider work occurred, and no new model fit was performed.

An independent source peer confirmed the instant comparison and consumed-draw preservation, without claiming an independent test run. The existing canonical game evaluator and rules registrar were read fully: final-status/clock/linked-start checks and release definition/configuration evidence remain delegated to their owning recorders/managers. Default-query connection ownership, physical concurrent grading, transitive code provenance, semantic-version rollout and new-release approval are not closed by these source reads. No release was registered or approved.

Receipts: [source-time before](root-source-time-before-2026-11-27-verification.json), [initial source-time after](root-source-time-after-2026-11-27-verification.json), [endpoint before](root-playoff-endpoint-before-2026-11-27-verification.json), [initial endpoint after](root-playoff-endpoint-after-2026-11-27-verification.json), [executor test repair](root-local-executor-unit-repair-after-2026-11-27-verification.json), [final combined proof](root-nov27-root-repair-after-2026-11-27-verification.json) and [declared overlays](root-repair-overlay-2026-11-27.json). Earlier receipts retain pre-format test hashes; the final combined proof binds the adopted formatted files.
