# Local data-confidence work plan

Updated December 10, 2026. This is the working plan for the local repair branch. Commit each focused change with its checks; keep production untouched until the user requests deployment. Operational evidence and historical case IDs remain in the dated private review/checkpoint, not in this plan.

## Outcome

Make the existing Laravel flow understandable and dependable: provider identity → stored observations → model inputs → calculation → cited analysis → user-facing explanation. A successful job, a generated prediction, research readiness and betting eligibility are separate results.

## Working boundaries

- Reuse existing services, models, commands and schema. No new tables or cleanup.
- Keep model settings, evidence-source choices, timeouts, paid-attempt limits and grounding protections unchanged unless separately reviewed.
- Use synthetic local checks and non-persisting previews. Do not promote old reports or invent missing historical inputs.
- Keep the original dirty checkout and older branch work separate from this candidate.
- No push, deployment, paid research call or database cleanup in this local phase.

## Work queue

| Item | Status | Owning code | Evidence and next action |
| --- | --- | --- | --- |
| Application-only QB confirmation | Local commit `01532c04`; preview checked | `ResearchClaimGrounding::quarterbackQuestion` | 50 checks; targeted production-input comparison changed 6 of 45 questions, preserving injury/different-player holds. Review included examples before release. |
| Calibration-query timeout | Local commit `9efc80f9`; bounded full preview checked | `NflCalibrationHistory::legacy` | 54 checks; prior failing full preview completed in 2.51 seconds under the same 10-second diagnostic limit. Keep the same eligible corpus. |
| Exact source quotation contract | Local commit `6b77af6d`; prompt/schema checks passed | `NflGameContextResearchAgent`, `NflWebContextResearchService::prompt` | 56 checks; structured fields remain available, but excerpts must come from contiguous document text. Actual model improvement is not yet measured. |
| Document-backed QB confirmation | Local producer-guidance fix; guard checks passed | Same producer plus `ResearchClaimGrounding` and `ResearchUncertaintyPolicy` | 62 focused checks cover both research modes, correctly classified same-player confirmation, same-name injury, different starter, unmatched passage and unsafe mislabeled questions. No automatic name-only clearance; actual generated-output qualification remains pending. |
| Claim meaning versus citation linkage | Pending local review | `ResearchClaimGrounding::rejectionReason`, `ResearchUncertaintyPolicy` | A valid document URL/passage or application path does not establish every inferred claim. Catalogue concrete false-inference examples before proposing any additional rules. |
| Calibration evidence source | Pending review; no source switch authorized | `GeneratePredictionFromHistoricalElo::preview`, `NflCalibrationHistory::prior` | Explain why this research path requests legacy history and why its current model has zero eligible legacy samples. Compare with canonical evidence without changing calculations. |
| Rejected-quote quality | Pending qualification | Current research producer and existing diagnostics | Old rejected text was discarded. Check retained cases; use mocked source fixtures locally. Any later real generation must obey ordinary evidence/spend/attempt guards and requires user-directed scope. |
| NFL local release review | Deferred until local fixes are reviewed | Changed files, existing focused checks | Review the combined diff, evidence and remaining limitations. A release is not proof that partial reports became ready. |

## Wider application review after the immediate NFL fixes

| Item | Concrete output | Review boundary |
| --- | --- | --- |
| Cross-source team/event identity | Trace existing provider IDs, aliases, season/conference/division and game participants through one representative matchup per sport; document conflicts and missing mappings. | Do not guess affiliations or merge teams by name alone. |
| Feed and feature coverage | A compact inventory of the existing inputs: producer, stored field, timestamp, coverage, model consumer and missing-data behavior. Include handicaps/situational factors already recorded. | Separate stored-but-unused data from unavailable or stale observations before adding logic. |
| Explainable matchup output | Review an existing game end to end: Team A's situation, Team B's situation, independent support, counterargument, line/price and material uncertainty. | Review examples with the user before redesigning UI or changing model weights. |
| Model tweaks | Small non-persisting comparisons of explicitly selected settings on identical inputs. | Establish trustworthy inputs first; no silent default, evidence-source or probability changes. |
| WCBB historical coverage | Keep the documented 20 non-Division-I/no-history cases separate from failed ingestion. | Broader history or finer classification needs an actual trusted source; do not fabricate efficiency/tempo. |
| Database cleanup | Deferred. | No tables or data removed during this work. |

## Completion record for each item

Record the symptom, example, owning producer/consumer, exact local change, focused check result, preview result and limitation, and commit. Mark work as **local**, **preview-checked**, **model-output-qualified**, or **deployed** explicitly; these are not interchangeable.

Next local item: audit representative application-reference claims for inference beyond the referenced value; record source-shaped examples before proposing a rule. Next user review: the document-backed same-player confirmation example beside an injury example and a different-starter example. Numerical/evidence-source changes and UI direction should be reviewed with the user before implementation.


## Current local check record

- QB normalization: 50 checks /227 assertions,3.15seconds; targeted read-only comparison changed6 of45 questions with39 unchanged.
- Calibration query:54 checks /173 assertions,4.04seconds; the previously failing single-game full preview completed in2.51seconds with the10second session deadline and unchanged settings.
- Quotation contract:56 checks /302 assertions,3.64seconds; input preservation, shared-schema instructions and strict rejection verified with synthetic/mocked requests.
- Document-backed confirmation guidance:62 checks /321 assertions,3.52seconds; both research modes preserve the same source and injury/personnel boundaries. The normalizer is not changed to clear a document-backed concern merely because two player names match.

These scoped results are evidence for their listed changes, not a claim that all partial reports are resolved, all model claims are fact-checked, or a production release has occurred.
