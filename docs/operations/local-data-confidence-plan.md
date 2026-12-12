# Local data-confidence work plan

Updated December 11, 2026. This is the working plan for the local repair branch. Commit each focused change with its checks; keep production untouched until the user requests deployment. Operational evidence and historical case IDs remain in the dated private review/checkpoint, not in this plan.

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
| Claim meaning versus citation linkage | Representative claims audited; catalog repair checked locally | `ResearchClaimGrounding::referenceCatalog`, producer prompt/shared schema | Found split claims citing season fields because exact split references were excluded. Catalog v2 exposes the exact metrics/windows within existing global caps; producer guidance requires one cited scalar fact. This does not establish general semantic entailment or repair old reports. |
| Calibration evidence source | Reviewed; local research routing fix checked | `ResearchPipeline::review`, `GeneratePredictionFromHistoricalElo::previewPregame` | Research was calling the historical compatibility preview. It now uses the existing pregame source selection with the same availability overlay. One read-only comparison found29canonical samples versus0legacy; outputs matched below existing thresholds. Historical/training behavior remains legacy-compatible; no release yet. |
| Rejected-quote quality | Pending qualification | Current research producer and existing diagnostics | Old rejected text was discarded. Check retained cases; use mocked source fixtures locally. Any later real generation must obey ordinary evidence/spend/attempt guards and requires user-directed scope. |
| Combined local review | Completed locally; release/application decision pending | Combined changed files and focused modules | 389distinct focused cases verified, with one missing-test-key failure closed by a targeted rerun. Fixed automatic QB-role writes preceding reviewed assertions.13starter decisions/8assertions/12command-service comparisons still pass. Generated model-output qualification remains separate. |
| Postgame QB source reconciliation | Local retained-source preview checked | `NflGameQuarterbackIdentitySync`, existing single-game command | 13/13 starter conclusions and8/8 assertions pass across12games; command/service parity passes. Finishing-source review complete: three terminal identities remain unavailable, not unresolved code defects. No production apply or release. |
| Frozen QB identity in stored research | Local review fix; capture/reader checks passed | `NflRecommendationInputBuilder::capture`, `ResearchPipeline::storedForecast` | Retain the forecast-provided qb_name beside qb_id/status in future captures. Existing missing names remain unknown; do not infer them from current game/roster data or rewrite snapshots. |

## NFL feed and feature inventory

[Source-to-storage-to-model inventory](nfl-feed-feature-inventory.md) now documents team/provider keys, local player versus GSIS QB identities, game mapping, actual QB selection, conditional features and frozen research inputs. Two local verifier fixes preserve existing behavior while accepting established ARZ/JAC aliases and rejecting an event ID changed before the locking read. Both regressions failed before correction; 70 focused checks/228 assertions passed in4.06seconds, formatting passed. No production access, push or deployment in this inventory step.

Schedule import collision/atomicity review is now complete locally (details below). Mixed QB namespace/source propagation and roster fallback review are now complete locally; see the examples below. Production coverage/freshness requires a separate read-only audit; code paths alone cannot certify it. No new tables, model settings or cleanup.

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

Current status: combined local release review completed; the daily QB hand-off is preview-only and the eight assertion files remain pinned and preview-checked. Next is the user’s release/application decision; no push or deployment is authorized. The feed/feature inventory, QB identity repairs and thirteen-case retained-source preview are complete locally. Three finishing-role evidence gaps remain explicit; actual generated-model output qualification remains separate. Do not push or deploy during this local phase. Numerical/evidence-source changes and UI direction require user review before implementation.


## Current local check record

- QB normalization: 50 checks /227 assertions,3.15seconds; targeted read-only comparison changed6 of45 questions with39 unchanged.
- Calibration query:54 checks /173 assertions,4.04seconds; the previously failing single-game full preview completed in2.51seconds with the10second session deadline and unchanged settings.
- Quotation contract:56 checks /302 assertions,3.64seconds; input preservation, shared-schema instructions and strict rejection verified with synthetic/mocked requests.
- Document-backed confirmation guidance:62 checks /321 assertions,3.52seconds; both research modes preserve the same source and injury/personnel boundaries. The normalizer is not changed to clear a document-backed concern merely because two player names match.

These scoped results are evidence for their listed changes, not a claim that all partial reports are resolved, all model claims are fact-checked, or a production release has occurred.


## Application-reference audit result

A representative retained-data audit found accurate values attached to the wrong scope: for example, a26.25 home-only margin cited a9.92 season margin, and a0.2 home-only margin cited a0.42 season margin. Some rows also combined records, scoring, date windows and comparisons under one scalar citation. Direct forecast/season-value examples matched their cited values; matching an application path alone did not establish every conclusion in a sentence.

The source contract contributed: the season catalog stopped at64 scalar paths, omitting exact home split margins/date windows while allowing references to individual game IDs. The local fix reserves96 season paths, skips game-ID citation leaves and keeps the global160-path/16KiB limits, traversal bounds and source data unchanged. Catalog selection is version2. Game IDs remain in the input for traceability. Prompt/shared schema guidance specifies the exact team, metric and sample window and separates scalar facts from interpretation.

- Reproduced the missing home-split paths before the fix using a production-shaped two-team local fixture.
- Focused checks:63tests/373assertions in3.30seconds; formatting/whitespace pass.
- Non-persisting catalog comparison on three stored/current context examples: all28 checked references per game became available, up from15. Retained-context catalogs contained101references/6673bytes, including90 season references. These are context-subset measurements, not reconstruction of full original requests.
- No model calls, changed reports, deployment, numerical setting changes or expanded global limits. Actual future model output still needs qualification; no generic natural-language truth parser or automatic historical rewrite was introduced.


## Calibration-source review result

The public historical `preview()` deliberately selects legacy history. Canonical input capture already calls `previewPregame()`, whose source follows the existing canonical pipeline/read flags. Current research incorrectly reused the historical entry point. The local routing correction calls `previewPregame()` too, accepting the same verified research availability through a shared wrapper that clears state on success or exception. No source-selection flag, threshold, model version or coefficient is changed. Historical/training previews remain on their prior path, and pregame compatibility still selects legacy when both canonical flags are off. Preview metadata now identifies the selected `forecast_source`.

For one current-input, read-only counterfactual, the selected corpus had0legacy versus29canonical samples at published/point/win stages. Outputs matched: point calibration required48samples and win calibration30, so neither applied yet. As the eligible corpus grows, alignment can legitimately change output; this one comparison is not an all-games equivalence claim. No reconstructed, wrong-model, withdrawn, late or otherwise ineligible samples are admitted.

Focused source-retirement, research-pipeline, research-cost-control and quarterback-availability checks:133tests/462assertions,6.41seconds; formatting/whitespace pass. Cost-control mocks were moved to the corrected pregame entry point while keeping their original admission assertions. The counterfactual used an in-memory entrypoint adapter with the production calculator/guards, identical availability inputs and a10second diagnostic statement limit; it did not deploy local source or rewrite reports.


## Combined review and remaining gaps

The review found a real interaction between frozen input capture and the new QB normalization. The direct research command can use `storedForecast()`. Its canonical capture kept qb_id/status but discarded the calculator's qb_name, so the downstream identity matcher received no name. The local repair adds only the supplied name to the existing metadata allowlist. It does not select another player, look up a current replacement, confirm a starter, change an output, or add a schema column. Historical snapshots are immutable; absent names remain absent.

Checks cover capture with/without supplied names, the canonical stored-reader path, unchanged snapshots, independence from a conflicting current game name, and unchanged numeric outputs/settings. The catalog fixture also includes both QBs, market quotes and weather so the season expansion is checked against those roots together. Combined focused modules: calibration observations/forecast integrity, canonical adaptive history/training capture/research-slate retirement, research pipeline/cost controls/analysis/provenance, and QB availability. Result:241passed/1035assertions in9.96seconds, formatting/whitespace pass. The known name-loss regression failed before its one-field allowlist correction.

Remaining proof gaps are explicit:

1. Prompt/schema improvements and catalog availability do not establish better actual model-generated quotations or conclusions. Existing historical wrong citations and partial statuses have not been rewritten.
2. `reference_verified` checks linkage, not general semantic entailment. Claims combining facts or inferences still require review/qualification; no generic natural-language truth parser was added.
3. Existing report freshness/reuse and attempt accounting remain intact. These local changes do not automatically invalidate all fresh reports or authorize extra attempts; activation/versioning behavior must be reviewed before a future generation/deployment step.
4. The source comparison checked one current-input game. Canonical history had29eligible observations, below win30/point48 thresholds. Future numbers can change when existing thresholds are met; do not generalize the equal-output example to the full slate or future data.
5. The production legacy-query benchmark used an empty eligible corpus. Nonempty history semantics were checked locally; no populated production corpus was manufactured for a benchmark.
6. Older canonical captures without QB names remain incomplete. Future captures preserve supplied names; no historical reconstruction or roster-based guess was applied.
7. Local checks are not a deployment, authenticated API/browser/UI validation, full-slate production replay or evidence of flawless coverage. Source/feature inventory, broader identity review, UI explanation and later model tweaks remain queued above. Database cleanup stays deferred.


## Schedule importer collision and atomicity review

The [inventory command contract](nfl-feed-feature-inventory.md#schedule-importer-collision-and-transaction-contract) records the local repairs. Five concrete collision cases previously selected arbitrary/conflicting records or masked duplicate team codes. The importer now refuses them before mutation, requires a unique fallback, and checks participants/season/populated provider identities. A row-level transaction covers locked discovery, game writes, canonical synchronization, odds and weather; previously completed rows remain committed if a later row fails.

Create/update canonical failures reproduced partial writes before correction. The focused checks also inject a late weather failure and verify complete rollback, while preserving valid enrichment, archived-line protection and unknown-clock behavior. Result:45tests/245assertions in3.48seconds; Pint/diff pass. No new tables, production reads/writes, push or deployment. SQLite does not establish native concurrent-writer performance or production identity coverage. Next: review the documented QB examples and remaining observation-time limits; keep database cleanup deferred.


## Mixed QB IDs and roster time scope — local result

[Concrete before/after examples and code lineage](nfl-feed-feature-inventory.md#qb-identifier-and-roster-scope-review-examples-for-user-review) are ready for user review. Reproduced a2026forecast borrowing8years of experience from a2027roster, and stale/other-team fallbacks. Removed that fallback using the existing season/team query. Matching roster data remains usable; missing experience uses the existing unknown bucket. Calculator contexts now label local versus GSIS IDs, and frozen capture retains supplied namespace/source metadata without changing ID types or numeric outputs. Existing injury-by-name and different-identity behavior stays guarded.

Checks:167tests/609assertions in6.82seconds; formatting/whitespace passed. The offending roster fallback predates the local stack (`b9957fa7`); source loss also exists at the production base. Our earlier name-only capture fix was incomplete as a provenance review, which this step now documents explicitly. No push, deployment, production access, schema addition or cleanup.

Historical ESPN mutable-experience usage is now repaired locally; see the next result and its concrete examples. Timestamped roster history and production coverage/impact remain unverified. Do not claim a production pick improvement or affected count without measured evidence.


## ESPN historical QB experience — local result

[Before/after cases and tenure wording](nfl-feed-feature-inventory.md#historical-espn-experience-repair-and-tenure-wording) are documented for user review. Historical ESPN contexts no longer read current player experience: the existing season roster must uniquely match athlete ID, target season and normalized team, otherwise experience stays unknown. Depth and prior-game selectors are covered, including invariance when the current player row changes8→15. Valid future-game current-player behavior remains supported.

The8year bucket now says `long_tenured`, not `elite_veteran`; existing0.75score and compatibility reads remain unchanged. Tenure does not establish elite ability or a confirmed starter. The user's Seattle concern is treated as a distinction between tenure, performance and starter stability, not as authorization to invent a Darnold/Lock history or retune coefficients.

Seven initial regressions failed before repair. Final153tests/626assertions in8.19seconds, Pint/diff passed. The owning calculation suite includes explicit2025roster evidence for its historical rookie scenario. Base source lineage confirms the mutable experience read predates this local stack (`809a60f9`). No new tables, settings, production access, push, deployment or cleanup.

Next review: read-only production coverage and bounded impact of these local changes, followed by a decision about the existing tenure premium based on evidence. Season-roster rows are not full point-in-time snapshots; do not claim that broader limitation is solved. The premium remains in the model and its predictive value has not been established by these checks.


## QB starter, finisher and injury consistency

[Owning flow contract](nfl-quarterback-identity-flow.md) now traces pregame selection separately from observed postgame roles. Production read-only inspection confirms Lock's current IR designation is returned by the existing availability service, while his generic roster status remains day-to-day. That roster field is not the injury selector. Existing plays identify an early Darnold/late Lock change and multiple conflicts with schedule labels; dated cases and receipts are retained privately.

Concrete local repairs: gate both target-game passing-line branches with availability; enforce local-ID injuries against a stored GSIS forecast through an exact scoped athlete mapping; reconcile qualified starting/finishing observations into the existing game evidence JSON, preserve prior labels/sources, and hold ambiguous roles instead of selecting the passing leader. Existing CSV/schedule refreshes preserve the reconciliation. The existing daily PBP flow previews roles only after its source/import/coverage checks; persistence requires explicit reviewed single-game application. Both API v2 representations and the legacy NFL resource expose the same optional postgame role object. No new tables/jobs/provider calls/coefficients.

A nonpersisting local-source preview on all12Seattle final games proposed2opening-action label corrections and3unresolved starter conflicts, with distinct first/last participation. It did not modify production. Releasing this candidate will enable postgame evidence writes through the existing daily command; the review must include that behavior, not only the API field. Original frozen forecasts are not rewritten. Unknown finishers, incomplete source coverage and exact-snap personnel gaps remain explicit.


Validation for this step:166focused tests/1458assertions in8.80seconds; Pint, generated OpenAPI and whitespace checks passed. Covers injury branch bypasses, exact GSIS injury matching, start/finish separation, source mismatch/incomplete-feed refusal, non-QB terminal actions, source preservation, repeated-run idempotence, CSV/schedule protection, daily import hand-off, API model/summary parity and historical QB trend readers. Production native read-only checks confirm Lock IR at Weeks13/14cutoffs, no retroactive IR at Weeks9/10/12, and an exact GSIS→local1665mapping. Seattle preview:2opening-action corrections,3unresolved starters,4unresolved finishers. No production writes or release. Full-league postgame-role qualification and resolution of the three incomplete starting-snap identities are not claimed complete.

## Three Seattle starter identities — stored-source review

The source review now resolves two of the three cases in a nonpersisting local-code preview: the Week3official inactives article explicitly places Darnold in the starting lineup with Lock backing him up; the Week10official pregame update says Lock is preparing to start for injured Darnold, and the inactives article independently lists Darnold out. Both agree with the observed QB identities in stored plays. A reviewed, one-game document assertion can now resolve an opening-handoff conflict through the existing service/JSON, with exact source linkage and retained prior evidence. This does not automate prose interpretation or modify original forecasts.

Week5remains strictly unresolved. Official previews/postgame accounts support Darnold's participation, and a following-week report calls Lock the backup, but the inspected sources do not explicitly establish the Week5opening QB. No exact-game retained ESPN boxscore archive exists for these three games. The archived participation source is2025and cannot establish2026personnel. Source review deduplicated article URLs and excluded related-link/photo/sidebar text from conclusions. Dated document IDs, hashes, passages, source inventory and two prepared assertions remain in the private review evidence.

Checks:72focused tests/345assertions in4.18seconds, Pint/diff passed. Covers reviewed-source replay/idempotence, source/quote/hash/team/domain/date/event/player mismatch refusal, command scoping/no HTTP/no writes, existing play gates, daily import, CSV/schedule protection and API representation parity. Native read-only preview validates the two assertions against actual stored documents and plays; the third remains held. Nothing pushed/deployed or written to production. After any future controlled release/application, one of the original three will still require stronger retained evidence or an explicitly labeled inference; it is not silently promoted to confirmed.

## Week5 Seattle remaining-source review — December11

The remaining-source review supports Darnold as a **corroborated opening-drive starter**, not an explicitly lineup-confirmed starter. A retained official postgame recap identifies Darnold on Seattle's first possession, and stored opening-drive actions contain a handoff followed by two Darnold passing actions, with exactly one roster-resolved QB on that drive. Both the original schedule archive and the latest archived copy still list Lock, so the discrepancy is not merely a missed later CSV correction. Exact IDs/hashes and the bounded assertion are in the private dated review.

The existing reviewed-source path now supports an explicit lower-strength `corroborated_opening_drive` conclusion level. It requires a known opening drive with one observed QB, retains all prior source evidence, and reports `reviewed_corroborated_starter`; missing/ambiguous/later-drive evidence remains held. New CSV-only fills say schedule-listed rather than confirmed. This addresses evidence qualification without adding a new table, job, model coefficient or automatic prose parser. The first-snap personnel gap remains visible, and the postgame recap is not retroactive pregame knowledge.

76focused tests/359assertions passed in4.88seconds; Pint/diff pass. Production facts were checked through bounded read-only queries and the changed logic was tested locally. An automatic approval review rejected sending the local service implementation to Cloud; that transfer was not retried. The safer facts-only query completed without application-code transfer or production writes. No external source refresh, push or deployment.

## All-team NFL QB consistency audit — December11 local result

The [QB flow contract](nfl-quarterback-identity-flow.md#league-wide-historical-cutoff-and-identity-qualification) records the fixes and limits. Read-only production scope:32teams,194regular-season finals/388team sides; no missing play-action/QB-mapping sides, no duplicate scoped QB roster mappings,13listed-vs-first-observed disagreements across9teams,57first/last changes. All32teams have retained injury snapshots. Current14published next-game forecasts cover28teams, with no selected unavailable exact-ID match; the four without a published forecast remain separate coverage gaps.

Concrete fix1: historical injury cutoffs were bound as UTC strings against app-time observation columns.328snapshot selections differ with the correct binding;221ofthose have pre-kickoff QB entries, not221wrong picks. Actual Atlanta, Washington and Philadelphia examples show valid pregame exclusions absent from the deployed reader. The local correction preserves the cutoff instant, selects the appropriate snapshot and passes an end-to-end historical backup-selection regression.

Concrete fix2: the previous exact-GSIS injury mapping covered frozen designation checks but not every selection path. The existing helper is now reused by nflverse target/depth/prior selection, secondary GSIS facts retain identity, and valid status precedence is applied by identity rather than differing suffix names. Native roster variants are documented; current depth/weekly queries showed no matching variant rows, so this is a reproduced local guard defect rather than a claimed current pick failure. The secondary nflverse injury table remains empty; no feed was populated or refreshed.

Validation:191focused tests/751assertions in8.91seconds; formatting/whitespace pass. Three timezone and four suffix/clearance cases failed before their corrections; reverse secondary injury mapping and historical selection were also checked. Original forecasts, source bodies and production data remain untouched. No push/deploy, model coefficients, tables, jobs or cleanup changes. Detailed32team matrix, all13discrepancies, source/clock examples and native receipts remain in the private report. Release planning must keep source-label disagreements separate from code defects and unresolved first-snap evidence.


## Thirteen starter-source cases — December 11 local result

All thirteen listed/first-observed disagreements now have supported postgame identity conclusions in the dated private review: twelve proposed label corrections, one valid existing Giants label. Five corrections use opening QB actions; seven use reviewed official documents, including the previously completed Seattle cases. Eight single-game document assertion files are prepared privately. No production apply, provider refresh, push or deployment occurred.

The Giants case explains why this cannot be a blanket first-observed overwrite. Winston takes an early third-and-short run; McCarthy then passes on the same drive, and official lineup/postgame accounts identify McCarthy as starter. The existing reconciliation now accepts an explicit reviewed lineup backed by that same opening-drive participation while preserving first-observed, participants and the listed identity. A conflicting identified opener, missing drive, later-only participation and ambiguous weaker corroboration remain held. No pregame/injury logic or schema changed.

The pre-fix regression failed;61focused checks/257assertions passed in4.20seconds. Detailed before/after examples and source hashes/clocks are retained privately and the owning QB flow guide contains the case matrix. Remaining work is controlled local release review and eventual explicitly directed application/production verification; these prepared conclusions are not production corrections. Database cleanup stays deferred.


## Thirteen-case preview completion — December 11

Approved read-only production source projection: twelve games,2,074play rows,81QB roster rows and eight verified document excerpts. Actual current local service and single-game commands ran against the projection in SQLite memory with query-only mode; all seven source-table hashes stayed unchanged.13/13starter decisions and8/8assertions passed; all12command outputs matched their service outputs. The eight starting holds present without reviewed assertions resolved when those assertions were supplied. No additional code/assertion correction was necessary.

Remaining evidence holds are finishing roles only: Giants Week7, Dallas Week7 and Chargers Week10. Their terminal actions do not identify a roster QB; last-observed stays separate. These holds do not contradict the supported starter conclusions. Exact rows, native excerpt/hash checks and before/after previews remain in the private report. Local fingerprints are not native production repair payloads. Future production application must re-read/revalidate the eight assertions, and is not authorized by this preview. No push/deploy, persistent database write, new schema or cleanup.


## Three finishing holds — bounded source review complete

Both stored play feeds and retained official accounts were inspected for Giants Week7, Dallas Week7 and Chargers Week10. Fresh terminal identity/action fields match the prior preview. No explicit terminal-snap QB evidence was found: last-observed remains McCarthy, Prescott and Herbert respectively, while finishing remains null. All thirteen starter conclusions remain intact. No application-code or assertion change was needed, and no new table/test scaffolding or provider refresh was added.

Concrete exclusions are documented: a related Dallas link about Milton in another game is not a substitution here; a Chargers recap's generic clock-ending summary does not override the punt/final Ravens plays in the sequence. The stored participation archive in the scoped inventory is from2025and was not used for2026. This review item is complete within the stored evidence scope. Reopen only for new game-specific terminal personnel/gamebook or explicit QB-on-terminal-action evidence; do not repeat the same checks or infer a finisher from the last passer. Production application/release remains separately directed, and database cleanup remains deferred.


## Combined candidate release result — December 11

Concrete interaction fixed: the new automatic PBP postgame step now previews instead of writing whole-season QB evidence before reviewed document assertions have been admitted. Existing provider import/coverage continues; explicit reviewed single-game application remains available. Two pre-fix regressions failed; the corrected cases preserve QB IDs/names and source JSON. No new table, setting, queue or provider call was introduced.

The combined focused run covered389cases:388passed with one missing-test-encryption-key failure; the two-test read-model file passed on targeted rerun with a test-only key. Formatting across changed PHP and generated OpenAPI comparison pass. The retained production-source replay still passes13/13starter decisions,8/8unchanged assertions and12/12command/service comparisons, with unchanged copied-table hashes. All eight assertion files have pinned byte hashes and remain within the existing8KiBsingle-game input limit.

Local code/assertion review is complete. Future release remains an explicit user decision and must reconcile the then-current production/main revision. Deployment alone neither applies the12label corrections nor admits the eight private assertions. Subsequent separately authorized single-game application must re-read source hashes/quotes, preserve prior labels and confirm role/API delivery. Three finishing identities stay unknown; they are bounded evidence limits, not reasons to invent personnel. Old partial research reports are unchanged, and prompt improvements do not certify newly generated output. Native concurrent-writer behavior and post-release runtime/API health are not claimed by this local review. No push/deploy or cleanup.


## Authorized release follow-up — native JSON repeatability

After the authorized release and reviewed starter application, native verification confirmed all13starter outcomes and resource parity but found JSON object key ordering caused repeat previews to propose unchanged evidence writes. The local correction compares typed evidence independent of object-key order, preserves list order, and avoids reassigning identical JSON. It fixes repeatability without changing the reviewed identities or requiring another data application. Exact release/native receipts remain in the private execution record. User-confirmed application is supported through the existing explicit apply workflow; no admin UI or new approval bypass is claimed.

## NFL research readiness — December 11 bounded review

Production baseline `4947edfe`: the two-day window had 1/12 ready reports; the eight-day window had 1/16 ready, 14 partial and one missing outside the two-day window. Existing partial reports had each reached the configured two-attempt source-analysis limit, despite only approximately $0.025–$0.034 estimated spend per game. Current source/candidate fingerprints differed from those reports; reuse was correctly refused. This is an attempt-limit deferral, not missing source data or a stuck reuse loop. Readiness diagnostics now expose bounded refresh-defer reason codes separately from data holds, without changing status or limits.

Concrete examples: Atlanta–Cleveland report3228 called Andy Dalton a blocking starter conflict even though the cited official statement named Dalton and his projected identity matched. Pittsburgh–Jacksonville report3227 similarly held matching Lawrence/Rudolph identities without a documented alternative. Chicago–Miami report3239 had five rejected quote matches; those guards remain required. Rejected claim text is not retained, so no unsupported reconstruction of those claims is presented.

The user approved one additional stored-source analysis per partial game, starting with three pilots, retaining the existing model, $50/day and $0.75/game limits, provider cooldown protection and a $2.10 maximum reservation. Only Atlanta–Cleveland ran: new report3241 has 15 verified facts and zero rejected facts, removes the false Dalton conflict, but remains partial with two uncited questions. The batch stopped; the other13 extra attempts remain unused. Old reports and forecasts were preserved.

A concrete local hand-off defect was then found in `EvidencePacket::forGame` / `reconcile`: official availability records knew their team, but appended report facts always used `team_side=game`. Both-team cited coverage could therefore fail despite official facts from both teams. The existing path now carries the known home/away side for roster and transaction records; legacy/unknown sides remain game. No lookup, table, availability override or grounding relaxation was added. Regression coverage demonstrates both-team completeness, refusal to invent missing sides, and preservation of missing-source holds. The six-file focused run passed180tests/819assertions; the expanded completeness regression passed6assertions separately. Formatting and whitespace pass.

Local corrections require release before production can use them. Do not inject modified application classes into Cloud. Continue the remaining approved pilots only after verifying the deployed revision; stop for rejected claims, unverified questions or provider/budget guards. Never repeat Atlanta's extra attempt under this approval. Database cleanup remains deferred.
