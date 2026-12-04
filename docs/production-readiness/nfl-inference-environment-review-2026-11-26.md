# NFL inference environment — 2026-11-26

The NFL inference service passed an additive PYTHONPATH override to Symfony Process, inheriting ambient application environment variables and appending ambient Python import paths. An actual registered synthetic bundle and PHP fake predictor reproduced child visibility of a unique synthetic sentinel. The desired positive failed with the fake child’s explicit diagnostic (one failure, zero assertions, 1.93 seconds); this is a reached runtime boundary, not an artifact-registration setup failure. No existing secret value was printed or used as a test sentinel.

The service now reuses the unchanged `InferenceProcessEnvironment::forPython` helper and supplies only its configured package source directory as PYTHONPATH. The test poisons both the synthetic sentinel and PYTHONPATH in process/ENV/SERVER, restores the original parent state in finally, and retains the exact registered artifact/dataset/output checks. Every fake NFL CLI also checks the controlled package path. No real Python model, training, provider request or promotion ran.

The complete existing NFL integration file plus shared helper controls passed nine tests / 72 assertions in 2.21 seconds. Original bundle registration, tamper rejection, numerical output, lineage, private shadow and cohort assertions remain intact. Exact two-path Pint passed. Four full-file source hashes and execution-log hashes are in the companion coverage/verification receipts.

This is an environment-disclosure/import-path repair, not a sandbox for executable model artifacts. It does not certify process output/resource budgets, artifact trust, every inference/training launcher or the whole application. The helper remains root-owned and was not modified.
