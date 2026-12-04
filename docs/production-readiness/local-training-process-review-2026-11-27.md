# Local training subprocess and manifest admission

Reviewed November 27, 2026. Local remediation; production runtime and full-candidate acceptance remain open.

`LocalTrainingExecutor` previously inherited application variables into its child process and decoded the complete manifest before bounding its structure. Actual synthetic child-process controls failed for both MLB and NFL. Three manifest controls also failed: an oversized body, excessive tokens and excessive nesting. The strengthened before run had five failures and three positive controls passing.

The executor now uses the shared restricted Python environment, with its own source path, configured thread limits and unbuffered output. It retains the explicit nonsecret code-version label used by the pipelines. Four synthetic application/provider variable sentinels are absent from the actual child. This is environment restriction, not an operating-system sandbox or source attestation.

Manifest admission captures only `manifest.json` through the bounded source inventory, checks its identity and digest, reads at most the admitted size plus one, and applies a 2 MiB, 100,000-token, depth-24 lexical budget before JSON decoding. The original string and constant-time lineage comparisons remain. Numeric model bodies retain their separate artifact limits; they are not read by the manifest selector. The inventory's directory entry and depth limits still apply.

Final focused result: **8 tests, 21 assertions passed**, 1.94 seconds reported by Pest, PHP memory limit 128 MiB. Positives include real zero/null metadata, both sports and wrong-lineage refusal. The child executable was PHP producing synthetic manifests; no Python model import or fitting occurred. An independent full-source peer found no additional defect in this delta. Existing filesystem race limitations, producer trust and effective production Python configuration remain open.

Immutable receipts: [initial before](local-training-process-before-2026-11-27-verification.json), [strengthened before](local-training-process-before2-2026-11-27-verification.json), [initial after](local-training-process-after-2026-11-27-verification.json), [final](local-training-process-final-2026-11-27-verification.json). These are scoped proofs, not a current whole-application green run.
