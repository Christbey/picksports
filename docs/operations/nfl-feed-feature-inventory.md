# NFL feed, identity and feature inventory

Reviewed locally December 10, 2026. This traces existing code, not current production completeness or freshness. See the [local work plan](local-data-confidence-plan.md). No provider refresh, production write, model setting change or schema addition is part of this review.

## Identity namespaces

| Identity | Storage and meaning | Matching boundary |
| --- | --- | --- |
| Team | `nfl_teams.id` is the local key; `espn_id` is ESPN's team key | ESPN ingestion resolves exact provider IDs. nflverse resolves normalized abbreviations to local teams, not display-name similarity. |
| Player | `nfl_players.id` is a local integer; `espn_id` is the athlete key; `team_id` is current roster affiliation | Current roster membership does not prove historical affiliation or a pregame starter. |
| nflverse QB | GSIS string such as `00-0000001` | Game QB labels and nflverse forecast contexts can carry this string. It is not a local player ID. Never cast it to an integer to join players. |
| Game | `nfl_games.id` is local; `espn_event_id` and `nflverse_game_id` are provider identities | `sport_event_id` links the canonical event and its provider mappings. A synthetic `nflverse:` ESPN-field value is not a real ESPN mapping. |
| Forecast QB context | `qb_id` depends on the selected source | ESPN contexts use local player IDs; nflverse contexts use GSIS strings. New contexts explicitly label `qb_id_namespace` as `nfl_players.id` or `gsis`; preserve source/type when interpreting this field. |

For example, local player `123` and GSIS `00-0000123` are unrelated identifiers unless an explicit source mapping establishes otherwise. A matching name alone does not create that mapping.

## Sources → storage → consumers

| Source / owning code | Storage and resolution | Actual consumer and limits |
| --- | --- | --- |
| [ESPN team/player actions](../../app/Actions/ESPN/NFL) | Teams and athletes keyed by provider IDs; player team becomes a local FK | Rosters, player stats, depth and injury resolution. Missing teams must not be replaced with guessed identities. |
| ESPN game/scoreboard actions in the same directory | Provider participants resolve to local teams; game identity flows through [canonical synchronization](../../app/Services/Sports/SportEventIdentitySynchronizer.php) | Schedule, results, forecast target and canonical event linkage. Mutable state preservation is separate from identity validation. |
| [nflverse schedules importer](../../app/Console/Commands/NFL/ImportNflverseSchedulesCommand.php) | Existing provider IDs first, otherwise unique season/participants/date matching; synthetic IDs support records without ESPN IDs | Schedule coverage, final results and QB labels. Existing populated QB identity survives missing source values. |
| [nflverse layer importer](../../app/Console/Commands/NFL/ImportNflverseLayerCommand.php) | Exact nflverse game ID first; constrained regular-season fallback requires one matching candidate and source-calendar date | Roster, weekly player and other layer records feed configured model paths. Merely importing a layer does not activate its feature. |
| [Final QB identity sync](../../app/Services/NFL/NflGameQuarterbackIdentitySync.php) | Unique ESPN source row, final status, season/type/week, participants, date and known scores; fills missing GSIS/name only | Historical starter labels, with `pregame_observed=false`. These labels do not prove what was known before kickoff. Conflicting existing identities stay held. |
| Depth snapshots, injury observations and [availability service](../../app/Services/NFL/QuarterbackAvailability.php) | Season/week/source clocks and team/player resolution constrain admissible observations | Projected QB selection and availability adjustments. Depth rank is not confirmation. Injury and different-starter guards remain intact. |

Aliases are boundary-specific. Importers and the calculator use ARZ→ARI, JAC→JAX, LA/STL→LAR, SD→LAC, OAK→LV and WAS→WSH. The final-QB verifier uses equivalent WSH→WAS normalization. Its missing ARZ/JAC aliases are repaired locally. Do not change every stored code to one convention without checking each consumer.

Game date/time fields are stored as UTC components. Source-calendar matching and user-facing Chicago dates have different purposes; do not equate them blindly. The layer fallback checks the source calendar in America/New_York. [Game state protection](../../app/Support/NflGameStateGuard.php) preserves known status/score/metadata; it does not establish provider or participant identity.

## What selects the forecast QB

The numerical owner is [GeneratePredictionFromHistoricalElo](../../app/Actions/NFL/GeneratePredictionFromHistoricalElo.php), especially `qbContextForGame`, `projectedQbContextFromDepthChart`, `nflverseQbContextFromPlayer` and `applyQbFormBlend`.

- For a final game or kickoff already reached: admissible pre-kickoff depth snapshot → prior-game fallback → unknown. A target game's passing leader or later final starter label is not substituted as pregame knowledge. Historical reconstruction cannot use mutable depth entries.
- For a future target: target ESPN passing line → target nflverse weekly line → depth → prior game → unknown, subject to the existing branch guards. A selected line is not itself starter confirmation.
- Depth selection excludes unavailable players and holds ambiguous rank ties. Current future selection can use mutable entries when snapshots are absent; nflverse fallback remains configuration dependent.
- ESPN prior stats aggregate prior regular-season career production across teams, with current-team coverage retained separately. nflverse contexts aggregate their own weekly records. These are different source paths, not an automatic merged career record.
- QB blending requires identities on both sides and sufficient prior attempts (default 30), then applies existing experience, sample, current-team and early-season weights/caps. Missing identity/sample does not establish zero ability.

Stored `home_qb_id/name` and `away_qb_id/name` are useful game/research context; they are not, by themselves, the forecast starter selector.

## Feature use and research hand-off

| Data | Numerical / explanatory use | Qualification |
| --- | --- | --- |
| Elo history and completed team stats | Ratings, rolling form, opponent/line profiles | Respect season, completed-game and target-time boundaries. |
| Player stats, depth and availability | QB identity, form and existing availability adjustments | Source namespace, sample and observation clock matter. |
| nflverse play-by-play and derived metrics | True EPA and related paths when enabled and ready | Stored rows do not prove active use or adequate coverage. |
| Venue, rest/travel, coaches and weather | Existing configuration-dependent context/adjustments | Missing observations must remain missing. |
| Sportsbook quotes | Market blending and comparisons | A market-blended direction is not independent market corroboration. |
| [ResearchAnalysisContext](../../app/Services/NFL/Research/ResearchAnalysisContext.php) | Completed current-season regular games before kickoff/as-of; season, last-five and venue-role summaries | Descriptive scoring averages are not automatically efficiency or opponent-adjusted evidence. |
| [Frozen input capture](../../app/Services/NFL/Predictions/NflRecommendationInputBuilder.php) | Canonical recommendation inputs → stored research reader | Future captures retain supplied QB names, ID namespace and source/prior-source fields. Older missing provenance remains unknown. |

Research uses the existing pregame preview source selection locally, including the verified availability overlay. The AI explains/cites supplied evidence; it does not own numerical adjustments. Reference linkage does not establish that every conclusion follows from a cited scalar. Official-document evidence has existing bounded selection/text and freshness guards; this inventory does not broaden them.

[Scheduled NFL work](../../routes/console/nfl.php) includes ESPN game/detail work, rosters/depth, nflverse layers, pregame metadata, odds and model windows. [Research scheduling](../../routes/console/nfl-research.php) is separate. Configured schedules are not proof of successful worker execution or fresh observations; manual repair/import commands are not automatically recurring feeds.

## Repairs and next review

Two local regressions failed before their fixes: equivalent ARZ/ARI and JAC/JAX identities were rejected by the final-QB verifier; changing an ESPN event ID between discovery and the locking read still allowed starter writes. The verifier now accepts those aliases and rechecks the exact ESPN source key before mutation. Unknown/swapped teams, mismatched scores/dates and conflicting starters remain rejected. Focused identity/import/availability checks: **70 passed, 228 assertions, 4.06 seconds**; formatting passed.

Remaining review points are explicit, not claims of production corruption:

1. Schedule import collision/atomicity review is complete locally; see the command contract below. Native concurrent-writer behavior has not been qualified by the SQLite checks.
2. The importer now refuses duplicate normalized team abbreviations instead of silently overwriting its lookup. A read-only production identity/coverage audit is still needed to determine whether duplicates actually exist.
3. Mixed QB namespaces are now explicit in new calculator contexts and retained by frozen capture. No identifiers are merged or converted; older snapshots remain unchanged.
4. nflverse roster lookup now requires the requested season/team; unsupported cross-season/team experience is unknown. Season-roster storage is not a timestamped pregame observation ledger; see the remaining limits below.
5. Production freshness, unmatched feed rows and per-game feature activation still need measured receipts. This code inventory does not certify the full slate or resolve all partial research reports.

Next: review these concrete examples and qualify the remaining observation-time limits before a release. Review the evidence and intended changes with the user before any release. Database cleanup remains deferred.


## Schedule importer collision and transaction contract

`nfl:import-nflverse-schedules <file>` keeps its existing options and source format. The local repair uses the existing database transactions and canonical synchronizer; no new resolver or table is introduced.

- Duplicate normalized team codes refuse the command before game writes. For example, simultaneous local OAK/LV rows cannot silently select the last row.
- All exact provider-key candidates are loaded with a locking read. If the CSV ESPN key resolves to game A while its nflverse key resolves to game B, the row is refused; neither game is selected arbitrarily.
- A single match must agree on home/away local team IDs and season. Populated nflverse IDs and real ESPN IDs cannot be reassigned by incidental enrichment.
- Fallback matching requires exactly one season/participants/date candidate. Matching scores no longer choose among duplicate games; ambiguous records require explicit identity review. Kickoff corrections for an otherwise compatible exact identity remain supported.
- Matching and the game update/create, canonical synchronization, closing snapshot and weather write share one row-level transaction. Any exception rolls back that row, including canonical events/mappings. Previously committed rows in the file remain committed; this is not file-wide atomicity.
- Identity refusal raises an error and stops the command. Inspect the conflicting identities before retrying; do not delete records or change provider IDs merely to make the import pass. Existing legacy-archive, missing-clock, known-result and QB-preservation guards remain in place. Dry-run performs identity checks but writes nothing.

Local regressions reproduced five collision classes and both create/update partial writes before repair. A late weather-write failure also verifies rollback of the already-written game, canonical links and closing line. Focused importer/archive/unknown-clock/canonical checks: **45 passed, 245 assertions, 3.48 seconds**; formatting and whitespace passed. An older completed-game fixture now specifies season2026 explicitly to match its source row. QB-preservation checks also assert that legitimate game enrichment still completes.

These are deterministic SQLite checks, not a native MySQL concurrency test or a production data audit. Existing database constraints and canonical conflict handling remain responsible for concurrent creation races; lock ordering/performance across live writers is not certified here. No production access, push, deployment, cleanup or model-setting change occurred.


## QB identifier and roster-scope review: examples for user review

These are deterministic synthetic cases, not claims about particular production players or affected pick counts.

| Case | Before this local fix | After | Practical effect |
| --- | --- | --- | --- |
| Forecast:2026 SEA; same GSIS exists only in2027 SEA with `years_exp=8` | Latest roster fallback supplies8 and `elite_veteran` | Experience is null; with no prior games, bucket is `unknown_limited_starter` | Removes future-season evidence from the experience adjustment. Does not remove the selected QB or fabricate a replacement. |
| Forecast:2026 SEA; only2025 SEA or2026 ARI roster exists | Same fallback supplies another season/team's experience | Unknown; source-supplied QB name survives | Stale experience or another team's roster is not treated as the requested roster. |
| Forecast:2026 SEA; matching2026 SEA roster has8years | Uses8 / `elite_veteran` | Uses8; now labeled `long_tenured` | Valid same-season/team coverage remains usable. |
| Local player123 versus GSIS `00-0000123` | Existing availability matcher already keeps string identities distinct | Still distinct; new contexts explicitly name their namespace | No evidence of a numeric-ID collision was reproduced in this path. Matching-name injury evidence still applies. |
| New frozen forecast: away GSIS `00-0000702` with nflverse source | ID/name/status retained, source discarded | ID/name/status plus supplied namespace/source/prior_source retained | Stored research can retain what kind of ID the calculator supplied; no current-roster lookup or historical rewrite is needed. |

The actual numerical path is `qbContextForGame` → selected source-specific context → `applyQbFormBlend`. The blend checks identities and prior attempts, then combines QB production with experience-score difference. The tenure score remains0.75 (`long_tenured`, formerly `elite_veteran`) and unknown=0; their difference is multiplied by configured experience weight and effective blend weight, subject to existing caps. This explains why the roster bug can affect a forecast; it does not establish a universal points change or a production pick reversal. No weight, threshold, model setting or calibration corpus changed.

New ESPN stat/depth/prior-game contexts label IDs `nfl_players.id`; nflverse contexts label them `gsis`. Frozen capture preserves those labels and existing source fields when supplied. It does not invent provenance for older snapshots. The stored-reader checks verify that captured contexts survive intact and numeric outputs/settings remain unchanged by metadata preservation.

### Origin and remaining limits

`git blame` traces the cross-season/team roster fallback to `b9957fa7` (July20,2026); it exists in the production-base source and predates this local repair stack. Production-base frozen capture already excluded source metadata. Our earlier local name-preservation repair addressed the name loss but did not complete source provenance; this step closes that narrower gap. Git attribution identifies code lineage, not who is personally responsible or how many production forecasts were affected.

The repair removes the fallback rather than adding an inferred experience calculation or provider merge. Focused regressions failed before repair: cross-season/team rows supplied8years and capture dropped namespace/source. Final focused availability, capture, canonical-reader, research-analysis and forecast-integrity checks: **167 passed,609 assertions,6.82seconds**; Pint/diff passed.

Known limits remain visible:

- The roster table is season-scoped and mutable, without a source observation timestamp suitable for reconstructing exact pregame roster knowledge. Matching season/team avoids the reproduced fallback, but is not a full point-in-time guarantee.
- Historical ESPN contexts now use an exact athlete-ID/season/team roster match or unknown, as detailed below. Future-game contexts retain the existing current-player experience path; neither source proves elite ability or starter certainty.
- No production audit or full-slate counterfactual was run, so affected-player counts, freshness and numerical changes remain unmeasured. Existing reports and immutable snapshots were not rewritten.

This step completes the identified mixed-ID hand-off and cross-season/team fallback repairs locally. User review should focus on the conservative missing-experience behavior and the remaining historical-time limits before expanding the scope or releasing.


## Historical ESPN experience repair and tenure wording

The historical selector already respects pregame QB identity snapshots/prior games, but its experience value came from the mutable current `nfl_players.experience` field. The production-base read is traceable to `809a60f9` (May21,2026). It predates this local repair stack; earlier identity/snapshot fixes did not fix this attribute.

All three ESPN context builders now call `espnQbExperience`: target stat, depth snapshot and prior-game fallback. A non-final target with a known future kickoff retains the current-player behavior. Final, elapsed-kickoff or unknown-clock targets use the existing `nflverse_rosters` data, requiring exactly one row matching the selected player's ESPN athlete ID, target season and normalized target team. No name matching, inferred GSIS mapping, season subtraction or new history table is used. Missing/ambiguous matches or missing experience return unknown. QB identity, prior production and injury guards are retained.

| Synthetic review case | Before | After |
| --- | --- | --- |
| Historical2026SEA; current player experience8; exact athlete/2026/SEA roster experience2 | Uses8 and `elite_veteran` | Uses2 and `developing` |
| Same historical case; today's player row changes8→15 | Historical context depends on the current value | Entire checked QB context stays identical and uses2 |
| No matching roster; future-season roster, wrong-team roster, same-name/different-athlete roster or multiple exact-ID rows | Uses current player experience8 | Unknown; no unsupported replacement or elite label |
| Historical prior-game fallback with35prior attempts and exact roster experience2 | Uses current experience8 | Uses2; selected local player and35attempts retained |
| Valid8years of experience | Bucket calls the QB `elite_veteran` regardless of ability | New bucket is `long_tenured`; numerical score remains0.75 |

The last row addresses the user's Seattle example without claiming a verified Darnold/Lock starter timeline. League tenure, current production, starter certainty and switching between starters are different facts. Eight years alone does not establish elite play. This change does not rate either named player or confirm who starts; actual stored game/availability evidence must support those conclusions.

`qbExperienceBucket` emits `long_tenured` from8years onward. `qbExperienceScore` and reason selection retain legacy `elite_veteran` compatibility; existing snapshots are unchanged. The existing reason-code key `elite_qb_vs_weak_secondary` remains for signal/config compatibility, with its existing honest catalog label “Veteran QB Passing Profile; Opponent Secondary Not Measured.” It is not evidence that a QB is elite or that this path measured the secondary. No signal rule, coefficient or threshold is retuned. In particular, the existing tenure premium is preserved, not validated by the wording repair; whether it is justified is a separate model question for review.

Seven initial cases failed before repair (six historical scope cases and tenure wording). Focused availability, research-pipeline, full owning calculation module, canonical capture and stored-reader checks: **153passed/626assertions in8.19seconds**; Pint and whitespace passed. A historical rookie-trend fixture now supplies explicit2025athlete/team roster evidence instead of relying on a current mutable player attribute. The linked worktree test supplied its actual base revision through `SOURCE_VERSION` for the existing model-run provenance assertion; that environment value is not a clean-candidate release claim. One new prior-game fixture was corrected to include its required away team before final validation.

Remaining limits: season rosters remain mutable and are not full timestamped pregame observation history; production roster coverage/affected counts and forecast deltas have not been measured. Historical missing experience can change existing numerical adjustments or eligibility reasons to the unknown path; no claim of unchanged historical predictions is made. Current/future player experience semantics and the tenure premium still require evaluation if the user chooses a model change. No production access, push, deployment, schema addition or database cleanup occurred.


## Starter/finisher and injury consistency follow-up

See the [owning QB flow contract](nfl-quarterback-identity-flow.md) for the local repair: both target passing-line branches respect injury exclusions, stored GSIS forecasts can enforce exact mapped local injuries without guessed names, and qualified postgame roles use the existing evidence JSON. Schedule labels, first/last participation and pregame projection are no longer treated as the same fact. Existing daily PBP processing previews roles after successful source/import/coverage checks; persistence requires explicit reviewed single-game application. API model and summary delivery agree. Production has only been read or previewed without persistence; dated evidence remains private.


## Reviewed starter-source follow-up

Two of the three opening-handoff conflicts can be resolved by explicit retained official lineup/preparation statements plus matching play identities. The [reviewed-document contract](nfl-quarterback-identity-flow.md#reviewed-official-document-starter-evidence) adds a scoped assertion input to the existing service; it does not add a provider, table, job or automatic prose classifier. One case remains corroborated but not explicitly established as the opening starter. Publication time is kept separate from first ingestion time, and postgame repair does not rewrite pregame evidence. See the working plan for validation and the private dated review for exact cases.

## Week5 evidence qualification

The remaining Week5 case has official opening-possession corroboration plus one observed QB on the stored opening drive. Its local resolution is explicitly `reviewed_corroborated_starter`; it is not relabeled as direct lineup or first-snap confirmation. The existing [reviewed-source contract](nfl-quarterback-identity-flow.md#opening-drive-corroboration-is-a-separate-conclusion-level) preserves that distinction. Old and latest retained schedule sources both list a different QB, so a refresh alone does not reconcile it. CSV-only metadata now describes a schedule listing rather than independent confirmation.

## All-team QB audit follow-up

The December11read-only audit covers32teams and194current-season regular finals. All388team sides have play actions and a mapped QB observation;13listed/first-observed disagreements and57first/last changes remain evidence categories rather than automatic errors. Primary injury snapshots cover32teams; the secondary nflverse injury table is empty. The local [cutoff and identity corrections](nfl-quarterback-identity-flow.md#league-wide-historical-cutoff-and-identity-qualification) fix a historical UTC/app-time binding error and reuse exact identity mapping across all nflverse selection paths. Current published next-game checks found no selected unavailable exact-ID match among28coveredteams; four unpublished contexts are tracked separately. No source refresh, production rewrite or release occurred.


## Starter labels versus early QB participation

The December11 thirteen-case source review supports twelve proposed corrections and one existing label. In the Giants example, a second QB takes an early short-yardage run before the documented starter's first pass. The existing postgame reconciliation now supports an explicit reviewed lineup with matching same-opening-drive roster identity, without replacing `first_observed` or weakening the single-QB requirement for corroboration-only assertions. See the [QB flow case matrix](nfl-quarterback-identity-flow.md#thirteen-starter-label-disagreements--local-december-11-review). Prepared source assertions and exact record evidence remain private; nothing was applied to production or to original forecast inputs.


## Thirteen-case source preview qualification

The bounded retained-source replay now qualifies all thirteen starter conclusions and all eight prepared assertions locally; actual command/service results agree across twelve games. Required source fields were copied read-only and the candidate ran in query-only SQLite memory, with unchanged source-table hashes. Three terminal-action finishing identities remain unavailable: Giants Week7, Dallas Week7 and Chargers Week10. These are explicit role-evidence gaps, not unresolved starter identities or failed source admissions. See the [owning preview contract](nfl-quarterback-identity-flow.md#retained-source-reconciliation-preview--december-11) for projection/driver limits and the still-required explicit assertion admission before a future authorized production application.


## Finishing-personnel evidence limits

The three finishing-role follow-ups are reviewed, with identities still unavailable: Giants Week7, Dallas Week7 and Chargers Week10. Both play feeds identify terminal non-QB carries; retained official accounts do not identify the QB on those snaps. Last-observed QB remains separately supported. Current participation package/count/coverage imports are not per-snap QB athlete personnel, and the scoped retained participation archive is from the prior season. Related-story links and generic win/clock summaries were excluded as terminal identity proof. See the [completed source review](nfl-quarterback-identity-flow.md#finishing-role-source-review--december-11); no new identity logic, source refresh or production change was introduced.


## Combined release interaction

The final local review changed the new daily postgame role hand-off to preview-only. Whole-season automatic application could precede the eight reviewed assertions and clear supported labels. Provider import/coverage remains ordinary; explicit single-game reviewed application remains the writer. Eight pinned assertion files and the thirteen-case retained-source replay still pass. Future automatic role persistence requires a separately reviewed workflow; no new flag or schema was introduced. See the [combined release review](nfl-quarterback-identity-flow.md#combined-release-review--december-11).
