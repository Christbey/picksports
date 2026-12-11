# NFL research admission and cost controls

These controls apply to the `nfl_game_context_research` purpose, not every AI feature or the provider account. Inspect the effective configuration and approved target before an explicitly authorized paid operation. Ordinary game analysis does not authorize a refresh or a forced request.

The source default `NFL_RESEARCH_WEB_SEARCH_ENABLED=false` uses ingested supplied documents. Both teams need selected nonempty source documents without stale/missing source holds. A force request does not bypass that evidence check. An incomplete packet remains held rather than manufacturing a report or availability evidence.

`ResearchSpendGuard` reserves estimated spend while holding the shared budget lock and creates the durable usage reservation before the request. Missing usage tables or unmatched pricing fail closed. Unknown-cost attempts retain at least their reservation; completed attempts use their recorded estimate. Never erase usage or reset report timestamps to regain admission. These are estimated admission controls, not an invoice or guaranteed provider hard cap.

[The source configuration](../../config/nfl_research.php) defaults to a rolling $5 purpose budget, $0.75 per game and $0.15 reservation. General attempt limits are eight, with up to four additional reserved attempts during the configured 12-hour pregame window. Supplied-source mode tightens those limits to two plus at most one reserved attempt. Outside that window its retry spacing is at least 360 minutes; additional freshness, unchanged-evidence and other admission rules also apply. Source defaults are not a claim about current production overrides.

At this source version, an explicit force request bypasses reuse and retry/provider cooldown checks. It still requires the source-evidence, ledger/pricing, lock, monetary-budget and attempt-limit admissions. Force is not permission to spend, acquire providers or remove eligibility holds. Freshness and reuse preserve the original evidence/report clocks; numerical forecasts and source acquisition remain separate operations.

For an authorized read-only usage inspection, `php artisan nfl:research-costs --hours=24 --json` queries the existing ledger without calling an AI provider. Supported lookback is 1–168 hours; admission still uses its rolling 24-hour window. The output separates recorded estimates from unknown-cost reservations and reports by game/model. Reconcile provider billing separately before claiming savings.

This page replaces the dated deployment/cost snapshots and contradictory old freshness table. It does not publish historical deployment identifiers, event-level usage or a current production setting. Use [the research pipeline](nfl-research-pipeline.md) for the owning workflow and source-health boundaries.

Research grounding records bounded structural diagnostics before invalid claims are removed: section/index, a stable reason code, a numeric document identity where available, and a hash of a bounded application-reference path. It never records the rejected claim, copied excerpt, URL, or arbitrary provider error in these diagnostics. At most 32 entries and 8 KiB are retained, with an omitted-entry count. Older reports without these diagnostics remain historical; aggregate rejection totals cannot reconstruct their discarded claims. Do not rewrite those reports to manufacture detail or clearance.

The prompt receives a bounded catalog of existing, non-null application-reference paths under the verifier's existing prefixes. Catalog truncation does not authorize omitted paths, and the strict verifier still checks the actual input. Model forecasts and markets remain context rather than independent support for themselves. In either research mode, a tool citation alone has no admitted document body or identity: grounded document claims still require a selected supplied document, its exact URL and a copied passage. Unadmitted web findings remain unresolved research leads.

Recovery starts with read-only ledger accounting and source readiness. A count-only rolling-window expiry is not full admission: monetary budgets, retry spacing, source freshness, provider cooldown, per-game locking and the actual pregame cutoff must also pass. Preserve unknown-cost reservations and failed attempts. If no legal slot occurs before kickoff, retain the historical partial report; never regenerate retrospective pregame evidence or count a game aging out of readiness as successful recovery. Qualify any implementation repair prospectively on an explicitly scoped eligible game through the ordinary guard, without resetting counters or increasing limits to obtain a passing result.

Readiness coverage resolves the latest revision and report IDs before fetching their JSON payloads. This keeps payload reads on primary keys instead of nested historical `MAX(id)` subqueries. Older reports explicitly linked by the latest revision remain included; freshness, citations, data holds and paired-market requirements are unchanged. The read-only readiness command does not refresh research or prices.

### Supplied-source provenance choices

Supplied-source requests bind the structured schema's document IDs and application
reference values to the exact request packet and bounded grounding catalog. The
agent is cloned per request so choices cannot leak between games or worker calls.
Empty catalogs allow only null. Web-research mode retains its existing schema.
Both the Responses transport and SDK agent use the same request-local choices.

These enums restrict foreign IDs and unsupported reference values; nullable fields
and the flat response contract remain compatible. The bundled schema API cannot
express evidence-kind-dependent object branches. Missing IDs, evidence-kind-specific reference verification, exact copied
excerpts and actual claim support still require the unchanged post-generation
grounder; the schema does not add a rejection policy for irrelevant fields. Schema validity does not establish readiness,
clear availability/model-input conflicts, or authorize another paid attempt.


The December9 port reuses only the six-file provenance change from15335878;
the separate fixture rewrite is excluded. Focused qualification on current main:
**39 tests /245 assertions in3.20seconds** across ResearchProvenanceSchemaTest
and ResearchAnalysisQualityTest, explicit SQLite memory configuration, with
Pint and whitespace checks passing. No production/provider request was used
for this qualification. Existing partial reports and consumed attempts remain
unchanged; deployment is not evidence of a successful new research generation.


### Readiness versus successful execution

A successful queue heartbeat establishes that a command ran; it does not certify research or betting readiness. Readiness coverage counts fresh, cited **ready** reports with linked revisions and reports partial/insufficient coverage separately. For example, all15 games can have fresh cited reports while only1 has ready coverage and14 remain partial. Inspect `partial_game_ids` and stored `analysis_quality.grounding_diagnostics` before proposing a retry. Unmatched excerpts are rejected; documented material uncertainty can also keep an otherwise grounded report partial. Neither should be represented as missing/stale research, nor should fresh partial research be promoted to ready. The readiness command remains read-only.


### Routine quarterback confirmation: narrow normalization

The existing regular-season/postseason normalizer can classify an application-only `model_input_conflict` as routine confirmation when its sole reference is the matched quarterback's `projected_player` or `identity_status`, the identity is `projected_not_confirmed_starter`, and no different reported starter exists. This additionally requires a known player ID, explicit `unavailable=false`, a present null designation, and supplied injury/verified-availability collections without a matching concern. A name-only injury match also prevents the new normalization. For example, citing the current projected name with no alternative is not evidence that the forecast uses the wrong starter.

This path does not clear preseason participation, injury concerns, different players, other-side/other-field references, unknown players, incomplete availability inputs or ungrounded questions. It leaves document-backed classifications on their existing path. Existing reports are not rewritten or promoted, and quoted evidence must still pass the unchanged exact-document checks. This change alone cannot establish research readiness.


### Calibration-history query shape

The legacy calibration reader joins the existing grouped latest-eligible snapshot IDs as a derived relation, then fetches snapshots by primary key. It retains the same model version, observed-pregame/safety/timestamp requirements, final regular-season results, date cutoff, ordering, sample capacity and post-load kickoff checks. This is a query-only change: it does not switch legacy/canonical evidence sources, admit older-model samples, add calibration data or change numerical settings. Read-only preview qualification keeps the same explicit10second statement deadline; a fresh Cloud command session may default to0, so the diagnostic session limit must be set explicitly without changing production configuration.


### Quotable source text

The research prompt and shared response schema explicitly identify `official_documents[].text` as the source for `evidence_excerpt`. Copy one contiguous passage of at least12characters. Structured rows, titles and metadata remain supplied for analysis; they must not be serialized or combined into invented quotation text. Application evidence continues to use an admitted application reference with a null document excerpt.

The strict document-ID, URL and exact-text verifier is unchanged. Local prompt/schema checks establish that all supplied data is retained and structured-only pseudo-quotes remain rejected. They do not establish improved model output quality, semantic entailment, report readiness, or permission for additional research attempts. Existing reports, retry accounting and model settings retain their current behavior.


### Document-backed quarterback confirmation

For regular-season/postseason research, a source confirming the same projected player is confirmation of that identity; the application's unconfirmed-identity flag alone is not evidence of a starter change. Producer instructions and the unresolved concern-type description explicitly distinguish this case from separately sourced injury, availability, workload, benching, competition, rotation or a different reported starter. Preseason participation retains its existing treatment.

The verifier still requires the selected document, exact URL and copied passage. Its routine normalization does not automatically clear a document-backed `starter_change` simply because projected and reported names match: an injury passage can name that same player. Existing reports remain unchanged. Local synthetic cases check both valid routine classification and preserved ambiguous/injury/different-player/invalid-passage holds; actual improved model classification remains a separate qualification. See the [local work plan](local-data-confidence-plan.md) for scope and pending review.


### Application citation scope and catalog coverage

The version2 reference catalog reserves96paths for season evidence and omits individual `game_ids` citation leaves. Those IDs remain in the supplied input for traceability. The existing160-reference,16KiB catalog, depth, queue and traversal limits still apply; other roots retain their allocations. This exposes both teams' normal season, last-five and same-venue measurements/date windows without spending the season allocation on identifiers. A truncated catalog still does not authorize omitted paths.

Application claims should cite the exact scalar team/window/metric path. A season margin cannot cite a home-only margin or a last-five margin; a matching last date alone does not establish that sample's first date, size and scoring. State individual scalar facts separately, then label comparisons and matchup implications as interpretation. The shared schema and prompt carry these instructions. This repairs citation availability and guidance, not arbitrary natural-language claim entailment. Existing reports and readiness statuses are not rewritten. See the [local work plan](local-data-confidence-plan.md) for evidence and pending qualification.


### Research pregame calibration source

Current research uses `previewPregame($game, $verifiedAvailability)`, the same pregame source-selection path as canonical input capture. Existing canonical pipeline/read flags determine the history source; the compatibility path remains legacy when both flags are disabled. The existing historical/training `preview()` path stays legacy-compatible. A shared preview wrapper applies the existing availability overlay and clears its temporary state even if calculation throws.

`model_metadata.calibration_corpus.forecast_source` records the selected history source. Source alignment can affect future numeric outputs when enough eligible observations exist; it is not a coefficient or threshold change. Keep original model-version, source safety, publication, timing, stage-input and sample-size requirements. Existing reports and forecasts are not rewritten, and this path grants no extra research attempt. See the [local work plan](local-data-confidence-plan.md) for qualification scope and release status.


### Frozen quarterback names in direct research

Future canonical recommendation captures retain the calculator-supplied `qb_name` with its existing `qb_id` and `identity_status`. This lets the direct stored-forecast research path carry the same frozen identity name as the prediction that selected it. The name does not establish confirmed starter status. Missing historical names remain unknown; do not fill them from current game names or rosters, mutate old snapshots, or rerun research solely to clear them. Numeric outputs, source choices and admission controls are unchanged by retaining this metadata field. See the local work plan for combined review results and outstanding qualification.
