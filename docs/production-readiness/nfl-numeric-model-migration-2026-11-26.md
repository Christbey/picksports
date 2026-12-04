# NFL numeric model migration

`NFLEXEC-01` is fixed locally with scoped acceptance. The live checkout now contains the verified NFL numeric package and its PHP adapters. Whole-current integration, rollout and the separate MLB remote/cohort work remain open. No production access, provider request, real training job, activation or approval change occurred.

## Boundary and compatibility

NFL tabular artifacts now use `picksports-nfl-tabular-numeric-v1`, manifest version 2 and source package version `0.3.0`. Six executable joblib components and three UBJ components were replaced by numeric preprocessing/logistic/calibration state and role-validated native XGBoost JSON. Runtime code has no old-format fallback or automatic conversion. An old run must be regenerated through the reviewed producer and its normal challenger/shadow gates; this work did not do that for production artifacts.

The loader admits the exact 16 run members. SHAP Parquet remains nonexecuted evidence. Descriptor bytes and hashes bind the actual consumed JSON, including the schema. Inventory hashing reads at most the admitted size plus one and checks file identity and post-read state. Feature insertion order is retained and separately hashed. Every native state, calibration role, manifest selection policy and consumed baseline declaration is checked before XGBoost construction.

The original NFL binary model, chronological calibration, deployment refit, baseline blend, total residual strategy, fitted fallback, selected residual weight, residual standard deviations, CDF and rounding remain intact. The one optimizer correction floors a non-tenth maximum rather than rounding it upward. The original default `0.5` policy and objective/tie rules are unchanged. Source version reporting now uses the executing package's `__version__`, not stale installed-distribution metadata. Existing artifacts were not relabeled or reweighted.

PHP validates the numeric header and exact inventory, uses fixed role bounds, preflights ZIP central-directory allocation, and extracts counted/hash-verified streams. It archives private sealed copies rather than rereading mutable originals. Parsed manifest/evaluation bytes are bound to their descriptors; dataset/report storage uses the captured copies. The Python directory contains exactly the manifest and 16 run members. Wrapper and optional dataset files stay outside it.

NFL registration supplies complete optional storage byte/hash expectations. Existing generic defaults are unchanged. Inference materialization has a byte cap and does not mutate SQL cache-path fields. PHP admits at most 512 numeric/null inputs with bounded UTF-8 names before artifact IO or JSON construction. Cache identities require a UUID and SHA-256 before archive/destination IO.

## Remote schema scope

The NFL branch compares returned JSON to the exact hash-bound requested YAML, preserving feature order, version, list order, boolean/string distinctions and exact supported numeric equivalence. It does **not** compute or certify Python's canonical schema hash; the actual Python loader still verifies that hash before native admission.

Plain mappings use inert `stdClass` ASTs to preserve `{}` versus `[]`. Symfony's `PARSE_OBJECT_FOR_MAP` is used only for those inert mappings. `PARSE_OBJECT` and arbitrary/custom-tag object construction are never enabled. The compiled subset conservatively refuses `&`, `*` and `!` syntax, even unusual quoted/comment spellings. Schema transfer/semantic admission is limited to 64 KiB, 10,000 nodes, depth 16 and numeric magnitude at most `2^53`; uncertain larger numeric representations refuse. Both current NFL schemas and cross-language decimal, exponent, Unicode, order, empty-map/list and scalar-type controls passed.

Only the nine exact numeric component transfer paths receive the 8 MiB cap. Unknown JSON filenames retain the smaller report policy. Metadata remains conservatively bounded, and NFL manifest materialization refuses over 2 MiB before reading it. This is NFL-specific remote acceptance, not certification of the old worker protocol or the separate MLB staged-completion/cohort workflow.

## Evidence

- Original untouched NFL package: **58 tests**, 38 source files.
- Final numeric package: **131 tests passed in 7.13 seconds**, source unchanged during the run. The source-bound receipt SHA-256 is `3640a5ab3444ab3acfbff95bdb6eea3b8eda648af184bd04feaa07d784496ff9`.
- Exact original-versus-numeric comparison: **123 synthetic rows** match all six rounded prediction fields and `feature_hash`: 116 fitted rows, four omitted-nullable rows and three saturation/zero controls. No production artifact was converted.
- Final merged PHP: **66 tests / 410 assertions**, under `memory_limit=128M`: NFL bundle/schema/real-Python cases 31/137, related legacy/lifecycle/selector/default-storage cases 31/189, NFL remote cases 4/84. Exact-path Pint passed. The two real-Python PHP cases use an explicit synthetic fixture root; other container/guard regressions run without scientific dependencies.
- Actual PHP extraction and registered inference invoked the real pinned Python CLI and matched the reference outputs. Fake-CLI environment, lineage and shadow/cohort contracts were also preserved.
- Offline wheel build, separate target installation, installed imports, executing-source/producer/distribution version agreement and CLI help passed. Wheel SHA-256: `be8d6b3002744fb1fb4b4a8c7274daef9b16dbf5082f2019b834e834354b8651`. This smoke did not fit or load a model.
- The private PHP clone verified the immutable 6,120-file parent, all 15,860 actual dependency files, synthetic environment and declared overlays. It contained no real `.env` or cached application configuration.
- Adoption checked every current preimage immediately before replacement and all 29 postimages against the accepted candidate. Shared registry/remote deltas were rebased onto the latest owner-acknowledged files; storage dependencies were not overwritten from the old clone.

Genuine original and private-prototype before failures remain separately retained. These include reaching the harmless object-loader trap, an extra self-declared executable inventory member, inventory growth beyond admitted bytes, manifest/schema policy drift, undeclared consumed baselines, optimizer over-cap selection, stale installed version provenance, false empty-map/list equivalence, input admission after artifact IO and the numeric component transfer-cap mismatch. Initial fixture/message-boundary failures are not counted as semantic evidence. No malicious object was deserialized.

See the [receipt](nfl-numeric-model-migration-2026-11-26.json), [hash-bound coverage](nfl-numeric-model-migration-2026-11-26-coverage.csv) and the coordinator's earlier [independent source review](nfl-numeric-independent-source-review-2026-11-26.md). That independent review remains explicitly bound to its historical private checkpoint; the adoption receipt bridges unchanged hashes rather than rewriting its history.

## Remaining gates

Hashes are not cryptographic producer attestation. Approval, source ownership, current deployment/fleet acceptance and whole-current integration remain separate. The existing NFL registrar still encloses object-storage work in its SQL transaction; bounded copies do not certify external-write rollback, orphan cleanup or lock-duration behavior. No new native MySQL/concurrency claim is made for this migration.

The fresh decoder-only hostile-input process peaked at approximately 58 MB; it does not certify maximum full inference/training memory or wall-clock/SLO performance. Operator CSV/Parquet input capacity and cross-platform/native-library acceptance also remain open. Limits are refusal ceilings, not a promise that every maximum can be combined. Subsequent shared-file edits require their own receipts. The separate prop-shadow format and Elo activation gates are unchanged.

## Later PHP registrar clock boundary

The adoption-time receipts remain historical. [NFL generation-clock admission](nfl-registrar-generation-clock-2026-11-27.md) records a later proven UTC/default parsing defect and its narrow PHP repair, including current retained-model inference controls. It does not change the 131 Python source/parity acceptance or certify the broader storage transaction lifecycle.
