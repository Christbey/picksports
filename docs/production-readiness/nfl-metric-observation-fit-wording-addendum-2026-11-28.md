# NFL metric proof wording addendum

The sealed final report’s “no model fit” wording was too broad. The actual31-case cohort includes the unchanged report test’s `min_sample=1` branch and a tiny, in-process PHP grid selecting a scalar shrink factor on settled synthetic samples. The test calls and grid algorithm predate this repair.

No external or heavy ML training ran. No calibration parameter/model artifact was registered, saved to application settings, deployed or activated, and no production/provider operation occurred. Existing tests wrote synthetic JSON reports in isolated storage; those reports are evidence, not activated model state.

This clarifies the same31 tests/154 assertions; no tests were rerun for this prose correction. The original report f18f…, manifest9dda…, archivef64f…, and adoption9270… remain unchanged. The archive contains the original wording; this later immutable addendum is separate. Exact source hashes and line locations are bound in the JSON companion. Both95-entry indices, owning guides and application source remain unchanged.
