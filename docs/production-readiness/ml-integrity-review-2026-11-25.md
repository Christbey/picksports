# ML integrity continuation — November 25, 2026

## Verified correction: OQ-15 path admission

Both NFL and MLB inventory verifiers previously followed symlinked serialized artifact files: a matching size/hash in the adjacent manifest admitted an external target, which the loader subsequently passed to joblib. The correction rejects symlinked run roots/manifests before manifest parsing, and all symlink entries before artifact verification/deserialization. Inventory paths must be canonical relative paths; descriptors require a nonnegative integer byte count and a lowercase 64-character SHA-256. No model weights, calibration method, probability, selection policy, approval or registered production artifact changed.

Synthetic tests create matching-hash external symlinks, invalid canonical paths/descriptors, and invalid-JSON symlinked manifests/run roots. Rejection occurs without deserialization; ordinary inventories still validate. Complete offline Python 3.12 suites passed: **NFL 58 tests; MLB 40 tests**, separately with package-specific PYTHONPATH in the existing isolated readiness virtual environment. An initial invocation omitted PYTHONPATH and failed collection; the corrected invocations passed. `git diff --check` passed. No package installation, advisory lookup or production/provider call occurred.

This is path integrity hardening, not artifact authenticity certification. The manifest remains colocated with the payload; joblib can execute code. Immutable trusted storage/producer identity and the independent PHP registration/hash boundary remain required. Concurrent malicious modification after hashing is not prevented by this path check. Symlinks in ancestor components above the supplied run root are also outside the direct-root admission rule. No claim is made that an exposed upload path existed.

## OQ-16 evaluation/refit disposition

Reviewed the complete chronological split modules and bounded training/refit provenance paths. NFL evaluates separate train/calibration/test seasons, freezes choices, then refits estimators on eligible settled rows while retaining pre-refit calibrators. MLB evaluates chronological weekly holdouts, freezes choices, refits calibrators using predictions from pre-refit estimators on calibration/test rows, then refits estimators. Both explicitly label historical metrics as pre-refit; test labels entering a subsequent disclosed deployment refit do not retroactively contaminate the frozen historical evaluation. This review found no basis to rewrite that scientific policy or assign calibration/approval status.

Remaining gate: promotion/readers must preserve that distinction and verify changed deployed score distributions on future shadow data. NFL season completeness inferred from prior coverage is a heuristic rather than authoritative provider coverage. Those scientific acceptance requirements remain open; no arbitrary strictness change was introduced without a reviewed source-coverage contract.

## OQ-17 reproducibility disposition

Read both requirements files, pyproject manifests and Dockerfiles. Listed dependencies/build tools are version-pinned, but the full transitive graph and downloadable wheel hashes/platform resolutions are not frozen; base images are tag-based and apt metadata is refreshed. Offline inspection cannot safely invent a complete Linux/macOS lock from the existing macOS Python 3.12 environment, nor certify advisory clearance. Existing locks are preserved. A platform-specific hashed resolution and clean image rehearsal remain required; outbound dependency audit remains separately blocked pending explicit metadata consent.

The accompanying coverage CSV records exact hashes and distinguishes complete-file review from bounded pipeline-path review; it does not promote the entire ML tree to semantically reviewed.
