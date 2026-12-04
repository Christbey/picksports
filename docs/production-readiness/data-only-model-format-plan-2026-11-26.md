# Data-only learned-model artifact scope

Owner: root; PHP MLB inventory/registration/inference admission owner: operations agent. This work addresses executable deserialization, separately from dataset timing, target provenance, calibration quality and host isolation. Existing model scores, targets, fitting windows, blend weights and promotion decisions must not change merely to pass serialization tests. No deployed training, artifact rewrite, promotion or provider refresh is authorized as a test.

## Current boundary and compatibility

MLB tabular inference deserializes six joblib objects; period inference deserializes a whole joblib bundle. NFL has an independent copy of the tabular pattern and needs the same separately traced repair. Their model packages are self-contained; changing MLB must not silently alter NFL imports or its residual-total model. Remote worker authentication is a separate capability from application-host code execution. Hashes, an authenticated uploader and a matching ZIP inventory do not make executable objects safe.

New trusted inference must accept an explicit execution-format version and data-only files. Old files/statuses/history remain retained; the new loader declines unsupported execution formats before any estimator load. No automatic unpickle/conversion fallback or implicit reapproval is permitted. Operators can later produce new versioned artifacts from approved datasets through normal reviewed workflows. The existing enabled flags are not silently changed.

## Concrete MLB tabular representation

Manifest `execution_format` will be `picksports-tabular-numeric-v1`. Replace the six joblib inventory entries with JSON entries at corresponding paths: preprocessor.json, models/logistic_classifier.json and four calibrators/*.json. Replace the three native XGBoost UBJ paths with fixed .json paths containing wrapped native tree JSON. Bound and validate declared feature/class/tree/node counts and array lengths before constructing a native estimator. Deploy a JSON feature_schema.json with the same semantic schema/hash; the source-controlled training configuration can remain YAML. The inference loader must not parse an artifact-supplied general YAML document. Evaluation/example/manifest remain JSON and retain their lineage and output contracts.

| Numeric component | Allowed persisted state | Required invariants |
| --- | --- | --- |
| Median imputation + standard scaling | Ordered feature names, medians, means and scales | Exact supported pipeline, matching lengths, finite numbers, positive scale; observed zero and all-missing fitted columns retain current semantics |
| Logistic classification | Ordered class labels, coefficients, intercepts, explicit binary/multinomial/OVR mode | Known literal mode, supported ordered labels, shape consistent with features/classes, finite values; no class/module/function references |
| Platt calibration | One-feature binary logistic numeric state | Existing clipped-logit transform and probability clipping preserved |
| Isotonic calibration | Fitted X/Y thresholds | Equal nonempty lengths, strictly increasing X, nondecreasing probability-valued Y; endpoint clipping/interpolation matches current fitted estimator |

Inference uses fixed implementation classes constructed from checked arrays. No object factory names, imports, pickle/joblib/NumPy object arrays or arbitrary callable descriptors are accepted from files. The native tree parser remains a separate resource surface. The checked JSON wrapper must admit dimensions/objective/tree shape before native load; removing pickle does not certify third-party native-library safety or a host sandbox.

## Concrete period representation

Manifest `execution_format` will be `picksports-period-numeric-v1`. Replace whole-object serialization with one bounded JSON document containing the fixed market names, ordered features, numeric preprocessing/logistic/calibration states and bounded wrapped native tree JSON classifiers. Reconstruct only the fixed supported estimator interfaces. Multiclass ordering, normalization, selected classifier/calibrator, tie probability, conditional probabilities and original output lineage remain unchanged. Rename produced local output to .json and trace CLI/registrar/worker/file-type consumers; do not reinterpret old .joblib bytes as certified JSON. The period PHP entry must explicitly require the new format, independent of its observed-start timing policy.

## Admission budgets and execution order

Admit filesystem identity, declared size and fixed inventory before reads/hashes. Use expected-length-plus-one reads and strict UTF-8. Proposed initial ceilings: numeric component8MiB, manifest/schema/report JSON2MiB with50,000 structural tokens, period document32MiB, at most512 features, three classifier classes,100,000 numeric threshold values per component,1,000,000 structural tokens and depth24. Tighten by component shape after parsing. These are refusal limits requiring controlled boundary tests, not a measured fleet capacity promise. Oversized scope is rejected, never truncated.

Before decoding, bound bytes/structural depth/tokens. Reject duplicate keys, nonfinite literals, unbounded integer text, noncanonical paths, symlinks, unknown format/kind/keys, unsupported class labels, inconsistent feature counts, zero/negative scales and mismatched native tree-feature counts. Validate all numeric components before invoking native model loaders. Fixed tree JSON byte/token/node limits apply before native parsing; only supported fixed objectives and plain numeric trees are admitted. No executable deserializer may be called even on a malformed or legacy-format input.

The PHP inspector owns matching version/fixed-inventory checks and retains the current dataset/source fence. Runtime process execution remains outside SQL. Existing artifact, run, dataset and feature lineage validation stays in place. A data-only model is not evidence that its dataset or targets were available at forecast time, that it is calibrated or that it should be promoted.

## Verification and exit gates

1. Establish an untouched complete Python-package baseline on an isolated copy with the pinned numerical dependencies and synthetic fixtures. Record source/dependency identities and environment; no application/database/provider credentials enter the process.
2. Add a genuine before-test that traps any executable deserializer call; do not execute a malicious payload. Add strict-format failures and positive numerical-state fixtures.
3. Compare the new numeric components against fitted synthetic current estimators across missing/zero/constant values, binary and multiclass probabilities, extreme logits and isotonic boundaries. Preserve deployment-refit chronology and all current scientific/output assertions. Any material drift requires diagnosis, not tolerance inflation.
4. Run the complete affected Python suite, PHP fake-CLI/archive/registration/shadow/cohort consumers and worker packaging tests. Preserve failed hypotheses/assembly errors separately. Native-parser/resource limits need dedicated controls.
5. Record deployment order and explicit legacy refusal; verify scheduler/worker compatibility without running customer training or promoting an artifact. NFL is a separate traced package work item, not implicitly covered by MLB parity.

The narrow environment repair already has actual synthetic child and registered fake-CLI evidence. It is not substituted for these format and parity gates.
