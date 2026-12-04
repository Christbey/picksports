# Correction integrity checkpoint

This is a local, undeployed checkpoint within the [full scope](scope-of-work.md). Further ingestion, relationship and outbound fixes are in progress. It is not final application certification.

## Completed correction behavior

- [MLB candidate settlements](mlb-candidate-settlement-2026-11-25.md): one authoritative locked transaction updates candidate, decision and settlement; preserves first settlement and quote provenance; audits corrected outcomes; rejects ambiguous decisions and repairs corrupted projections.
- [Legacy forecast corrections](legacy-forecast-correction-recovery-2026-11-25.md): append-only score/forecast/evaluation revisions, imported unknown baselines, current per-game correction discovery, and duplicate nullable evaluation identity refusal. Bulk season grading remains ungraded-only.
- [Player prop corrections](../operations/player-prop-corrections.md): frozen entries, current stat fingerprints, correction and pending revisions, and exact unambiguous athlete matching. Missing observations cannot silently grade as zero. Changed provider row IDs alone do not create corrections.
- [Basketball ingestion](basketball-boxscore-integrity-2026-11-25.md): strict labeled observed values, explicit zero/DNP handling, complete-batch validation before replacement, and current locked game identity.
- [Database guardrails](database-guardrail-correction-2026-11-25.md): fail-closed migration/version health, metadata-aware index hints and named-connection evaluation transactions.

New ledgers are additive and forward-only. Model-level append-only guards do not establish database-level protection against arbitrary SQL or query-builder writes. Provider-monotonic revisions and universal historical correction discovery are not claimed.

## Operator repair boundaries

The following commands use stored data only and require explicit identifiers. They do not refresh providers. Inspect the command's help and select a reviewed scope before applying:

| Command | Default behavior | Applying changes |
| --- | --- | --- |
| `sports:repair-legacy-prediction-grades nfl --game=123` | Validates existing selected games; does not compute a projected outcome | `--apply`; at most 100 game IDs; safety admission rechecked under locks |
| `sports:reconcile-player-prop-grades nfl --ids=123,124` | Computes inspection without committed changes | `--apply`; at most 100 props; scope validated first; each ID atomic, batch not atomic |
| `mlb:reconcile-pick-settlements --ids=123,124` | Existence-only selection preview; no outcome computed | `--apply`; at most 100 candidates; each candidate transaction independently admitted |

The old `sports:rebuild-prediction-evaluations` compatibility command no longer admits unbounded historical rewriting. Read its current help for required scope. No historical repair command was run against production.

## Verification and remaining gates

Full PHP: **5,277 passed / 41,766 assertions**, with two documented shared-process memory skips. Their isolated file passed **13 / 52** without skips. The initial actual MySQL run passed **565 tests** and failed 13 ingestion query-count assertions because their SQL listeners assumed SQLite quote syntax. Connection-grammar listeners corrected the instrumentation; the affected file then passed **69 / 251** on each engine. The full MySQL suite was not rerun after that test-only correction. [Machine-readable checkpoint](verification-correction-checkpoint-2026-11-25.json) preserves this distinction.

These results apply to the frozen correction checkpoint. Changes made afterward require separate evidence. Prior frontend/browser/ML results remain earlier evidence, not newly executed checks. Hosted CI remains unverified.

The two correction ledgers bring the local candidate to six additive migrations beyond the measured deployed baseline, 362 total migration files and an expected 245 tables. The earlier Cloud copy rehearsed only three candidate migrations; it does not validate all six. Further additive migrations must update this release accounting. No deployment or production data mutation occurred.

Actual basketball provider header/minutes/DNP layouts remain a compatibility gate: the parser tests use synthetic payloads, and the ESPN summary path was found not to cache responses. No production cache absence or actual provider payload compatibility is asserted. Further verified [football/baseball ingestion](nonbasketball-boxscore-review-2026-11-25.md), [relationship inspection](relationship-database-tools-review-2026-11-25.md), and [outbound fetching](outbound-assets-research-full-review-2026-11-25.md) findings are under active remediation.

Every file still needs a current hash-bound disposition, and every route and enabled connection still needs its acceptance evidence. Release intent for pending deletions/artifacts, clean candidate integration, hosted checks, recovery acceptance, worker/scheduler/connection certification and controlled rollout remain open. Public Composer/npm advisory checks remain blocked by automatic approval review of package-metadata disclosure; no vulnerability-clear result is claimed.

Subsequent test-isolation finding: the earlier full PHP/MySQL checkpoint used concurrent processes. Later CFB tests demonstrated that shared fake archive paths can overwrite fixtures across engines. Those outcomes remain historical observations; final candidate certification requires sequential, exclusively reserved replays. No source hash/archive checks were weakened to hide interference.
