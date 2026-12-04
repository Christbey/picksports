# MLB numeric model format checkpoint — November 26, 2026

The MLB Python package now writes and reads versioned numeric JSON instead of joblib/pickle estimator objects. The tabular execution format is `picksports-tabular-numeric-v1`; the period format is `picksports-period-numeric-v1`. Legacy execution formats are refused rather than converted or deserialized. This is a scoped implementation checkpoint, not production approval.

## Behavior and ownership

The tabular archive has exactly twelve inventory members: nine numeric model/calibration components and `feature_schema.json`, `evaluation.json`, and `prediction_example.json`. `manifest.json` is outside its own inventory. Feature insertion order survives schema export. Source training configuration remains YAML.

Fixed numeric implementations preserve the median imputer, standard scaling, logistic probabilities, Platt/isotonic calibration and multiclass normalization. Native XGBoost models use wrapped JSON, with version 2.1.3, fixed roles/objectives, dimensions, vector types, child/parent ownership, connectivity and graph budgets validated before native construction/loading. All bundle components are validated before any native tree load. There is no module/class-name dispatch from artifact contents.

Parsing refuses duplicate keys, invalid UTF-8, nonfinite literals/numbers, excessive numeric text, nesting and structural tokens. File readers bound bytes before parsing and check file identity/size around reads. Model components are limited to 8 MiB, metadata to 2 MiB, and a period document to 32 MiB. Inventory traversal, counts, aggregate bytes, feature dimensions and native node counts have separate refusal budgets. These are admission limits, not measured operating capacity or a process sandbox.

PHP tabular gates, fixed archive inventory and synthetic fixtures were updated by the operations agent; see [PHP verification](mlb-tabular-numeric-format-php-2026-11-26.md). PHP period inference and registration now require the numeric execution-format marker, in addition to the existing observed-start/source-availability policy. The training command writes `period_bundle.json`. A marker is compatibility metadata, not producer authentication or independent proof that training inputs were trustworthy. Existing dataset/source and promotion gates remain separate work.

## Evidence

[Verification index](numeric-model-format-2026-11-26-verification.json) records immutable source manifests, outcomes and log hashes. Tests used synthetic owned datasets in a private Python 3.12 environment; they fit small synthetic estimators. They did not train on customer/production data, promote an artifact, call a provider or deploy anything. Deserializer/native-loader traps were used for negative controls; no malicious payload was executed.

| Checkpoint | Result |
| --- | --- |
| Untouched MLB package baseline | 40 passed |
| Legacy tabular desired contract, exact before manifest | 2 failed as expected |
| Numeric primitive parity and admission controls | 28 passed |
| Tabular implementation checkpoint | 70 passed |
| Legacy period desired contract | 1 failed as expected |
| Complete numeric tabular/period checkpoint | 75 passed, 8.80 seconds elapsed |
| PHP period legacy-format controls before repair | 2 failed, 3 assertions |
| PHP period early-refusal replay | 2 passed, 5 assertions |
| PHP period refusal/positive-policy companions | 4 passed, 11 assertions |
| Peer role controls before repair | 3 failed at native-loader traps |
| Post-inventory component replacement before repair | 1 failed at native-loader trap |
| Manifest execution-selection controls before repair | 6 failed at native-loader traps |
| Final numeric implementation with peer fixes | 86 passed, 14.85 seconds elapsed |

The initial tabular before receipt did not include its new test in the original manifest; the exact 30-file before replay corrects that evidence gap without replacing the original receipt. The first PHP period attempt had a stale private `MlbGameStart` helper and failed during fixture assembly; the corrected before replay reproduced the intended semantic failures. That inference before control reached the configured Python entry point with no bundle, then failed; it did not load a real estimator. The after control refuses before materialization.

The successful 75-test source manifest has SHA-256 `fd9c47773fe5e0a44c5d8dbef8a84271e6b5d56d0e5b8652f52b765f86a50701`. Its eleven changed implementation/test files were copied into the checkout only after all original package hashes matched the baseline. Later documentation and PHP marker changes have their own scope and are not silently included in that Python result.

The [dependency capture](numeric-model-test-dependencies-2026-11-26.json) records 20 installed distributions and 7,976 non-pyc file hashes after successful verification. The separately approved install used the existing pinned MLB requirements plus fixed setuptools/wheel versions in a private virtual environment. This is not a hashed platform-specific transitive supply-chain attestation. Package metadata version is not the execution-format authority.

Root accidentally passed Pint `--dirty` with explicit paths; Pint also formatted `MlbTabularModelInferenceService.php`. The incidental formatting was retained and coordinated for a current-hash scoped replay, rather than restoring uncertain prior bytes. The earlier 27-case PHP acceptance predates that formatting.

## Independent review follow-up

The [independent review](numeric-artifacts-independent-review-2026-11-26.md) identified period binary-class admission, calibration role/method mismatches, component replacement between inventory verification and stable reading, and delayed manifest selection checks. Desired controls reproduced all four classes of gap before repair. They demonstrate admission/integrity defects, not arbitrary code execution.

Period logistic classes must now be exactly[0,1,2] with the existing away/tie/home interpretation, and every calibration key must match its numeric method. Runtime schema and component reads bind SHA-256 and byte count to the exact loaded bytes, including a same-size replacement control. The tabular manifest now validates classifier/calibrator selection, blend weights/floor/anchor features, residual standard deviations and output lineage before any native tree load. The final 33-file private package manifest is `17cc9ca7a38e0577edf008be06b5ceb9362aef56c8b5d73902a250f598e17437`; all 86 tests passed with source unchanged. Its four changed files were copied after verifying the previous live checkpoint hashes. Read-only peer reinspection and application integration remain separate evidence.

## NFL cross-review follow-up

The independent NFL migration audit identified two analogous MLB admission gaps: a manifest feature-schema version could differ from the consumed schema, and binary native base scores0/1/-1 reached construction. Four actual constructor-trap controls reproduced these failures. The binary base score must now be strictly between zero and one, while regressor/multiclass behavior remains unchanged. The semantic schema hash remains the first check, followed by version equality before native loading.

The first combined replay had89 passes and one existing message-order assertion failure because the new version check preceded the stronger schema-hash check. Restoring that check order preserved the original regression without weakening it. The complete current package then passed **90 tests**,15.31 seconds elapsed, all33 package source hashes unchanged. Manifest SHA-256 is `3ed899ed44898709e3588188768e5c5d32a00b1d4d94dea158762a748c0e5f2f`. Current README bytes are included in this checkpoint. Independent90-delta source review is recorded separately; no Python execution is attributed to that reviewer.

## Consumed anchor-policy follow-up

NFL peer work prompted the analogous MLB check. Two constructor-trap cases proved that a manifest could exceed the consumed schema's maximum anchor weight or retain an anchor weight when that schema disabled anchors. The manifest now respects the actual finite schema bound and enable flag before native construction. Existing fitted weights and blending arithmetic are unchanged. The complete current package passed **92 tests** in19.65 seconds elapsed, source unchanged, manifest`c843c52b8a4819ffda92c7d8ba0ec76d73970a28df4c0dc7f679cab300651a8d`. The two files were copied only after the prior90 live hashes matched. Final peer delta acceptance remains separate.

## Producer grid and package provenance

The92-delta peer identified two follow-ups. Disabled anchors now require exactly zero weight, including a tested1e-15 case. The actual producer search also rounded a maximum0.66 up to0.7; a direct optimizer control reproduced that violation. Its unchanged tenth-step search grid now stops at the floor of the declared maximum. This corrects the bound rather than changing the objective or reweighting an old artifact. The current default0.7 is unchanged. The complete94-test replay passed before the packaging changes below.

Two source-version controls then reproduced stale installed metadata overriding the version of the executed source package in both producers. They now use the imported source version; the tabular manifest records it explicitly. Package metadata, source version and Docker examples are0.3.0 for the incompatible artifact-format release. No old artifact was relabeled. All96 tests passed,21.05 seconds elapsed, source unchanged,34-file manifest`e7208621df5068bfe04ed5803968a2733135dd1dbe8277a4e8ae967ad2731eb3`.

A subsequent packaging-only overlay declares the already-tested SciPy1.14.1 pin as a direct dependency. Runtime Python bytes are unchanged from that96-test checkpoint. An offline wheel build (`--no-index --no-deps --no-build-isolation`) verified version0.3.0, supported Python range, numeric module inclusion and the direct SciPy requirement. The final wheel SHA-256 is`51d97c045cd3ddca8479f34d7d95537220e3a82a9109f10949c49d145a4339d6`; the34-file packaging manifest is`50a2a74c47791741c3c04e4144ac2d3801a695f22dbead9923f87abc825f8078`. This is not a Docker/Linux/runtime rollout or reproducible-byte build certification. The initial wheel receipt remains separately preserved.

The ten changed package paths were copied only after every prior92 live package hash matched. Current package bytes match the final packaging manifest. Numerical/format tests, package metadata verification and PHP application integration remain distinct evidence.

An additional [installed-wheel smoke receipt](numeric-model-installed-wheel-smoke-2026-11-26-verification.json) records offline target installation, imports from the installed wheel, source/metadata/producer version agreement at0.3.0, and actual CLI help success in2.25 seconds. It used the existing private pinned dependency environment and no checkout package imports, model fitting, provider or production access. It does not add numerical, Docker or Linux acceptance.

## Remaining gates

Current-source PHP/Python integration and final peer reinspection; period source/target evidence and registration lifecycle; generic/weekly/remote/promotion paths; actual primary-session/source fencing; and a fresh whole-application test run remain open. Legacy artifacts require reviewed regeneration and normal challenger/shadow acceptance, not automatic conversion or promotion. The separate NFL package still uses its own estimator serialization boundary and is not covered by the MLB change. Neither matching hashes nor this test result authenticates a producer, establishes calibration, changes an approval status or authorizes rollout.
