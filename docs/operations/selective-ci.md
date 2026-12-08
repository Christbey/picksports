# Selective CI

Routine PR updates and pushes run affected checks. The full test suite runs nightly at 08:00 UTC, on manual workflow dispatch, and when changed paths are high risk or cannot be classified safely. The nightly schedule uses the default branch; the manual `tests` workflow is an explicit full-suite escape hatch.

`scripts/select-ci.py` compares PR base/head commits or push before/head commits. Missing history, deleted paths and unknown changes select the full suite. Each run publishes its decision and reason in the Actions summary. Existing quality checks remain enabled.

| Change | Checks |
| --- | --- |
| Sport-specific actions or ESPN service implementation | Entire affected sport PHP cohort, directly importing tests outside its folders, and matching contracts from the native opt-in catalog |
| Frontend components/styles/browser tests | Frontend type checks, build, regression tests and synthetic browser flows |
| Documentation/operation evidence only | Quality and lightweight inventory/selector checks; no database suite |
| Shared code, models, migrations, routes/configuration, dependencies, CI/scripts, auth/billing, Elo/prediction/calibration/publication/locking, model runtime, unknown paths | Full existing suite |
| Nightly/manual | Full existing suite |

A sport cohort includes sport folders and flat sport-prefixed tests. It is intentionally broader than just the changed file. Direct PHP imports of a changed class add shared contracts. The native XML opt-in catalog remains authoritative. The specialized isolated interoperability cases remain in full qualification rather than running without their runtime fixture in a routine PHP job.

Selected jobs retain disposable database safety checks and actual native migration preflight. They record canonical discovery, planned IDs, execution events and JUnit results, then use the existing completeness verifier to reject missing, duplicate, skipped or unexpected cases. Evidence is retained for seven days. `ci (8.5)` and `MySQL integrity completeness` retain their names and explicitly require success from selected jobs; a failed selector cannot yield successful aggregate checks. The original full-suite partition selections and completeness checks are unchanged.

To inspect selection locally without running tests:

```sh
python3 scripts/select-ci.py --paths-json '["app/Actions/ESPN/CBB/SyncGameDetails.php"]'
python3 -B scripts/test_select_ci.py
```

The planner writes `ci-plan.json` locally. Do not commit this generated file. Changes to this policy or selector trigger full CI on their own PR. Branch protections, deployment configuration and currently running workflow executions are not changed by this policy. No PR evidence reuse or bypass of a required check is introduced.
