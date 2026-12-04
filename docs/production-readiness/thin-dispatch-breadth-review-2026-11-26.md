# Thin command/calculation wrapper review — November 26, 2026

Read all 74 selected previously hash-unreviewed small files, plus the three shared command parents. The [coverage](thin-dispatch-breadth-coverage-2026-11-26.csv) records exact hashes. Seven sport evaluation actions, calculator/readiness wrappers, ESPN concrete command bindings and three small command concerns were inspected completely. Static inspection resolved 151 App imports to existing files and found no duplicate command name within this selected set; [machine receipt](thin-dispatch-static-check-2026-11-26.json).

This establishes the selected literal sport/model/job/parent mappings. It does not certify every parent implementation, provider, argument combination, queue, timeout, runtime command registration, sport parity, live cutover readiness or model calculation. WCBB evaluation also delegates settlement to its tracking service; its existence is not independent grading acceptance.

## Repaired defaults

The MLB game-sync command defaulted to season type 1 and described it as regular season, while the owning MLB configuration defines 1 as spring training and 2 as regular. Schedule commands also hardcoded MLB 2025/WCBB 2026 independently of the configured sport season. Initial definition/registered-dispatch controls failed 3 cases / 4 assertions. Refined actual command-execution controls failed 4 cases / 9 assertions while confirming explicit season overrides still reached the fake implementation.

The MLB default is now 2 with corrected help text. Schedule defaults resolve the current configured sport season at execution; explicit overrides remain available. Missing/malformed season values refuse before schedule calls. Validation is deferred until that command executes so unrelated console discovery does not fail during construction. No wall-clock guess replaces missing configured season evidence.

The final **6 tests /19 assertions** passed at 128 MiB in 0.40 seconds elapsed: both concrete schedule implementations with faked fetch boundaries, preserved explicit overrides, missing configuration, malformed explicit values, actual registered MLB dispatch default 2 and explicit spring training 1. No provider request, schedule refresh or queue job ran. Earlier 3-case after evidence predates the execution-time validation refinement and remains a separate receipt.

## Remaining source concerns

The shared week-number command uses native `date('Y')` and an approximate fixed calendar season start rather than an observed current slate/week. Cross-year/provider-week behavior remains a separate scoped task; this static read is not endorsement of that approximation. The CFB player wrapper dispatches for all stored ESPN team IDs, so bounded fan-out and intended subdivision/season population still belong to the parent/provider/resource review. Concrete command arguments and configuration across the other parent families are not newly certified by reading constant bindings.

No tests were added for unchanged wrappers merely to mirror their constants. No operational command was run against production. The complete application checkpoint predates these default fixes; integrated acceptance remains open.
