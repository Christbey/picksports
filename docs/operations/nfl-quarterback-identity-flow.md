# NFL quarterback identity and availability flow

This is the local candidate contract. It does not certify a production repair. See the [work plan](local-data-confidence-plan.md) and [source inventory](nfl-feed-feature-inventory.md).

## Keep the roles distinct

| Role | Existing owner/data | Meaning |
| --- | --- | --- |
| Projected pregame QB | `GeneratePredictionFromHistoricalElo::qbContextForGame` | Selected using the admissible target/depth/prior-game path and availability known by the cutoff; not automatically a confirmed starter. |
| Injury designation | `QuarterbackAvailability` | Timestamped injury snapshots, constrained secondary injury rows and verified availability. A roster's generic status is not a substitute. |
| Listed final starter | `nfl_games.home_qb_id/name`, `away_qb_id/name` | Schedule-sourced labels until reconciled; their original identity/source is preserved before a play-based correction. |
| Observed starting/finishing role | Existing `quarterback_identity_evidence.play_observations` JSON | A qualified boundary action or a corroborated listed starter; unknown roles stay null. Never an input proving pregame knowledge. |
| First/last observed QB | Same JSON, separate fields | Participation in the retained sequence, not an automatic claim about the opening/final snap. |

Local database player IDs and GSIS strings remain distinct. New calculator contexts label the namespace; frozen captures retain supplied names and source metadata. A stored GSIS forecast can match a local injury through an exact season/team roster GSIS→ESPN athlete→local player mapping. It does not acquire a guessed name, change its ID, or use another season/team's mapping.

## Pregame injury gates

`QuarterbackAvailability::designationsForGame` applies the kickoff/observation cutoff, injury and return dates, short-term freshness rules and persistent reserve statuses. Latest effective designations, including explicit clearances, win. Later IR evidence is not applied to earlier games. Current raw roster status and injury status remain separate provider observations; the NFL player page already renders active injuries separately.

Depth/prior-game selectors already excluded unavailable players. The local repair also gates both target-game passing-line branches (ESPN and nflverse) before those candidates can win. Previously, an incidental target passing row could bypass IR and outrank the available backup. The fix falls through to the existing guarded depth/prior-game selection. Injury exclusions, tied-depth ambiguity and missing identity/sample holds remain intact. No new weighting, provider call or roster fallback is introduced.

## Postgame reconciliation using stored plays

The existing `NflGameQuarterbackIdentitySync` owns both modes:

```bash
# No HTTP request, no database write; inspect one final game's proposed roles.
php artisan nfl:sync-game-quarterbacks --season=2026 --stored-plays --game=<game-id>
# An explicit write mode, for a reviewed target environment only.
php artisan nfl:sync-game-quarterbacks --season=2026 --stored-plays --game=<game-id> --apply
```

`--stored-plays` rejects `--file` and never fetches a provider. `--game` is allowed only in that mode. The original CSV mode retains its source/date/score/starter guards and cannot overwrite a stored-play reconciliation. Ordinary schedule enrichment also preserves reconciled QB fields, including a deliberately unresolved null.

The stored-play mode:

1. Locks a final regular/postseason game for apply. No predictions, immutable forecasts or source play rows are modified.
2. Requires one bounded nflverse source game, matching season/type/week/participants/provider ID and possession mapping; unique numeric play ordering; opening/final periods; a zero-clock observation; and an ESPN terminal play matching known final scores. Each team's scrimmage sample must cover the first and final periods and at least30plays. Refuse missing/mismatched source evidence without changing the game.
3. Resolves passer/rusher GSIS IDs against unique same-season/team **QB** roster rows. A receiver throwing a trick pass or a running back/direct-snap recipient is not promoted to QB. Passes, runs, spikes, kneels and overtime are considered; passing volume is not the selector.
4. Records `first_observed`, `last_observed` and `participants`. An opening scrimmage action identifying a QB supports `starting_status=observed_opening_qb_action`. An existing listed starter matching early participation can be retained with the weaker `listed_corroborated_by_participation` status.
5. When the listed starter conflicts and the opening action cannot identify a QB, stores an unresolved starter and clears the unproved game label. It does not promote the first passer. When the opening action identifies a different QB, corrects the label. The original label and source evidence remain in `prior_listed_starter`, and current side evidence is updated consistently with the fields.
6. Records `finishing` only if the terminal retained scrimmage action identifies a roster QB; otherwise leaves it null and retains `last_observed` separately. A game ending in handoffs, direct snaps or kicks is not a reason to guess the finisher.
7. Writes each game's roles and any label changes atomically. Repeating the same source is idempotent. Source fingerprints and play row/provider IDs support review; old final labels are retained rather than erased from the evidence history.

These are observations from an admitted retained sequence, not a claim that every snap carries full personnel information. Boundary/score checks cannot detect every possible missing interior play. Unsupported roles remain unresolved; a full personnel ledger is not manufactured.

## Existing pipeline and delivery

After the existing `nfl:sync-nflverse-pbp` source validation, archival, import and completed-game coverage checks succeed, it previews postgame roles using the same service without applying them. No new job, queue, schedule, configuration flag or table is added. The command separately reports source-held games, unresolved starting/finishing roles and conflicting starter sources; successful play coverage is not proof that every role is resolved. An upstream import/coverage failure does not run role reconciliation.

`Game::quarterbackRoles()` exposes those stored observations. NFL legacy game resources and both API v2 model/summary paths return an additive `quarterback_roles` object with home/away entries. Before reconciliation they are null. Other sports omit the field. OpenAPI describes it as optional and NFL-only. Existing frontend callers tolerate this additive field; no new role panel is claimed here. Current QB-name readers use the reconciled game columns; an unresolved conflict does not remain an apparently authoritative name.

Release implications are explicit: the daily command imports its ordinary provider data but its postgame-QB step is preview-only. It cannot change QB labels or role evidence. An explicitly reviewed `nfl:sync-game-quarterbacks --stored-plays --game=... --apply` remains the writer; it may correct or clear labels and must receive any required reviewed assertion file. Production has not received these local changes. A read-only analysis does not authorize `--apply`. Frozen original forecast selections and historical evidence remain unchanged.

## Review examples

- Opening QB takes the first offensive snap; Closing QB kneels on the last: starting and finishing are stored separately.
- The opener is an RB handoff; first identified QB differs from the listed starter: starting remains unresolved, with both source observations retained.
- A WR throws one trick pass, or an RB takes the last direct snap: neither becomes the QB automatically.
- A target passing row names a QB on IR: availability excludes that candidate, and the existing depth path can select the available backup.
- An older GSIS forecast lacks a name: a unique exact athlete mapping can still enforce IR; absent/wrong-season mapping does not establish availability or invent a name.

Dated Seattle examples and command receipts remain in the private operational review, separate from this reusable contract. No production correction or full-league qualification is implied by local tests or Seattle-only read-only previews.


## Local qualification

166focused tests/1458assertions passed in8.80seconds; formatting, generated OpenAPI and whitespace checks passed. Scope includes the owning calculator, availability, play roles, both existing imports, daily PBP hand-off, source identity, API/summary parity, OpenAPI and historical QB trend consumers. No full-suite run or deployment is implied. The Seattle-only native read-only preview admitted12final games; it does not qualify every NFL game or prove source completeness beyond the stated checks.

## Reviewed official-document starter evidence

An opening handoff can leave the QB's identity absent from the play row. The existing reconciliation can now accept a **reviewed assertion** from a retained official team document, constrained to one explicit game:

```bash
php artisan nfl:sync-game-quarterbacks --season=2026 --stored-plays \
  --game=<game-id> --starter-evidence=<reviewed-json-file>
```

This remains a dry-run unless `--apply` is explicitly supplied in a reviewed target environment. The JSON is an object keyed by `home` and/or `away`. Each assertion requires `game_id`, `espn_event_id`, `season`, GSIS `qb_id`, `document_id`, `content_hash`, an exact `excerpt`, and a nonempty `review_reference`. The file must not exceed8KiB. This option requires `--stored-plays` and one `--game`; it cannot supply assertions to an entire season.

The source must exist in `nfl_research_documents`, match the retained hash and excerpt, belong to the game's team and its configured official domain, and have a publication date within the bounded game window (seven days before through two days after). The named QB must also have uniquely roster-resolved participation: normally the first observed QB, or, for an explicit lineup assertion, a QB observed on the same opening drive. An incompatible identified opening QB action refuses the assertion. Source identity/linkage checks do **not** establish arbitrary prose semantics: the reviewer must confirm that the excerpt actually identifies the starter for this matchup, rather than mentioning availability, a backup, a photo caption or another game.

Accepted evidence yields `starting_status=reviewed_official_starter`, distinct from an observed opening action. Both the reviewed assertion and prior listed identity/source are retained in the existing game evidence JSON; the current label and side-level provenance agree. Subsequent daily reconciliation revalidates the stored source assertion without scanning articles or fetching a provider. Hash, quote, team, domain, date, event or player mismatches hold the game without mutation. Source-backed reconciliation is idempotent and survives ordinary schedule/CSV refreshes.

This is **postgame reconciliation**. A document published before kickoff but first observed afterward is not evidence that the original forecast had it. Original frozen forecasts remain unchanged. Reviewed assertions are not generated automatically from first-passer identity or from general natural-language matching.

## Opening-drive corroboration is a separate conclusion level

A reviewed official game account can identify the QB on the opening possession without supplying personnel for an opening handoff. A reviewed assertion may explicitly select `conclusion_level=corroborated_opening_drive`; the default remains `explicit_lineup` for existing reviewed files.

This level requires a retained `fixed_drive` identity on the first scrimmage action and exactly one uniquely roster-resolved QB observed on that opening drive. The selected QB must match that identity and the reviewed official source assertion. Missing drive IDs, multiple QBs or a QB first observed only on a later drive remain held. The source quote/hash, team/domain/date/event and player checks still apply; the excerpt's meaning is reviewed, not inferred by an automatic article parser.

An accepted role is labeled `reviewed_corroborated_starter`, distinct from `reviewed_official_starter` and `observed_opening_qb_action`. This records a supported conclusion without claiming direct first-snap personnel proof. Original schedule labels and their source remain preserved, normal refreshes cannot undo the reconciliation, and postgame evidence does not rewrite a pregame forecast.

New CSV-only fills now use `schedule_listed_final_starter`, replacing the overstated `confirmed_final_game_starter` label. Matching provider identity/date/score validates the source linkage; it cannot independently confirm a QB label when retained sources disagree. No existing production records are relabeled by this local change, and no prediction/approval status or numerical setting changes.

## League-wide historical cutoff and identity qualification

The December11 local review covered all32teams and194completed2026regular-season games (388team/game sides). Each side had stored offensive play actions and a roster-mapped QB observation. Thirteen listed-starter/first-observed disagreements and57first/last QB changes were recorded separately: a participation change is not automatically an error, and first-observed identity is not first-snap proof. Exact cases and the32team matrix remain in the private operational report.

A historical injury cutoff defect was reproduced and fixed locally. Game clocks are UTC, while legacy injury observation columns use the app timezone. `QuarterbackAvailability::designationsForGame` now converts the **same cutoff instant** to that storage timezone before binding SQL comparisons, matching the existing calculator's clock boundary. It does not move kickoff, relax a cutoff or rewrite timestamps.

Example: kickoff20:00UTC=15:00Central; an Out report at14:00is admissible and an Available snapshot at16:00is not. Previously, SQL could bind20:00against local timestamps, select16:00, then discard its post-kickoff entries without recovering the14:00report. The corrected SQL selects14:00and retains the exclusion. Focused cases cover summer/winter offsets, a UTC date rollover, and actual historical QB selection through the existing depth-snapshot path.

The production fact audit found328different snapshot selections when comparing UTC-formatted versus correctly app-formatted bindings;221involved a pre-kickoff snapshot containing QB entries. These are **not** counts of wrong predictions: entries still have date/freshness eligibility rules, many concern backups, and original forecast behavior was not reconstructed or rewritten.

The earlier GSIS guard protected frozen forecast designation checks but left name-only calls in several nflverse selection branches. Those target-line, depth/tie and prior-game checks now reuse the same exact season/team GSIS→ESPN athlete→local player mapping via `QuarterbackAvailability::excludes`. No suffix-stripping/fuzzy athlete merge is added. Secondary injury facts retain their GSIS identity, and status precedence groups exact identities first; a name-only verified fact can join a unique identity already present in that game's evidence. Freshness, source cutoff and explicit-clearance policy remain unchanged. This avoids both suffix-related missed exclusions and an older injury surviving a newer valid same-athlete clearance under a different spelling.

Stored roster variants exist for Minshew/MinshewII, Richardson/RichardsonSr. and Bennett/BennettIV. The targeted current depth/weekly-name queries found no corresponding differing rows, so the selection bypasses are local regression demonstrations using the observed variant shape—not a claim of current erroneous forecasts. The secondary `nflverse_injuries` table is currently empty; primary ESPN injury snapshots exist for all32teams. Secondary clearance/identity behavior was qualified locally without populating or activating that feed.

At the audit snapshot,14published next-game forecasts covered28teams; none selected a QB identified as unavailable by the inspected exact-ID evidence. Four next-game contexts lacked a published forecast and were not counted as healthy selections. That check does not certify all injuries, future availability, research readiness or betting eligibility.

Final focused checks:191tests/751assertions in8.91seconds; Pint/diff passed. No new table, job, provider refresh, numerical setting, approval change or production write. Native source facts were read without transferring the modified implementation to production; the changed logic ran locally. Source disagreements and postgame role repairs remain subject to their documented evidence gates and a separately directed release/application.


## Thirteen starter-label disagreements — local December 11 review

Stored game-specific evidence supports twelve proposed label corrections and one valid existing label. These conclusions are prepared locally; no production labels or forecasts were changed. The private dated report retains record IDs, hashes, source clocks, exact reviewed excerpts and eight single-game assertion files. Five cases have an identified opening QB action; seven proposed corrections have reviewed official-document support. The remaining case retains the listed starter after separating early participation from the starting role.

| Team / week | Listed → supported starter | Evidence level |
| --- | --- | --- |
| Atlanta / 2 | Tagovailoa → Rush | Observed opening QB action |
| Seattle / 3 | Lock → Darnold | Explicit official lineup |
| Washington / 3 | Daniels → Mariota | Observed opening QB action |
| Chicago / 4 | Keenum → Bagent | Official recap explicitly identifies his start against the Jets |
| Seattle / 4 | Lock → Darnold | Observed opening QB action |
| Seattle / 5 | Lock → Darnold | Reviewed official opening-possession corroboration |
| Seattle / 6 | Lock → Darnold | Observed opening QB action |
| New York Giants / 7 | Keep McCarthy | Explicit official lineup and postgame account; Winston takes an earlier run |
| Philadelphia / 7 | Hurts → McKee | Observed opening QB action |
| Seattle / 10 | Darnold → Lock | Explicit official starting announcement |
| Arizona / 10 | Minshew → Beck | Official preview names his first start against the Rams; recap agrees |
| Baltimore / 10 | Huntley → Brissett | Official account identifies first Baltimore start against the Chargers |
| New England / 12 | Maye → DeVito | Official game notes identify first Patriots start |

The Giants case reproduced a concrete reconciliation gap. Its opening drive begins with two running-back carries, then a Winston third-and-short run, then a McCarthy pass. Both retained play feeds identify the early Winston action. Official inactives identify McCarthy as starter, and the postgame account confirms his first start in that Houston win. The old local implementation held an explicit reviewed McCarthy lineup because it required the selected starter to equal the first observed QB.

The existing service now allows an **explicit reviewed lineup** to select a roster-resolved QB observed on that opening drive. This is not automatic first-passer selection or a general multi-QB guess. Missing drive identity, later-drive-only participation and an identified incompatible opening QB action still hold. The weaker opening-drive corroboration level still requires exactly one observed QB on that drive. All document hash, quote, team/domain/date and game/event checks remain. Injury/pregame selection logic is untouched.

First-observed remains Winston, both QBs remain participants, and starting is McCarthy with `reviewed_official_starter`. The conflict flag compares the supported starter against the preserved listed starter; an earlier participation difference alone does not force a label correction. The first matching McCarthy action identifies the supporting observation, not proof of personnel on the opening handoff. Repeating the reviewed reconciliation preserves the result and original evidence.

Focused local checks:61tests/257assertions in4.20seconds. The new positive regression failed before the fix; four controls cover missing drive, later-drive-only participation, a conflicting opening QB action and multiple-QB corroboration. This qualifies the changed behavior locally. It does not claim a native production replay of every reconciliation gate or an applied repair. Stored documents observed after kickoff do not establish original pregame knowledge. Existing forecasts remain unchanged; a future application/release needs separate direction.


The daily play reconciliation does not discover or interpret these documents automatically. The eight prepared assertions must be supplied through the existing single-game reviewed-evidence workflow in an explicitly authorized target before relying on the daily run to preserve their conclusions. Without that retained assertion, an opening-handoff conflict remains unresolved under the ordinary play-only path. The local case review therefore does not certify that deployment alone repairs all thirteen production labels.


## Retained-source reconciliation preview — December 11

The current local candidate was replayed against a bounded, explicitly approved production source projection for all thirteen target sides in twelve games. All thirteen prepared starter conclusions matched: twelve proposed corrections and the retained McCarthy label. All eight official-document assertions passed native exact-excerpt containment/current-hash checks and the existing local service's source, game/event, roster and opening-play gates. All twelve single-game dry-run command results matched the direct service and exited successfully. No assertion or additional application-code fix was needed.

The projection included every stored play row for those games, both teams' relevant QB roster rows and the terminal primary-feed score rows. Complete document bodies were kept in production; only the verified excerpts and required metadata were copied. Candidate application code ran only locally in SQLite memory. After loading, query-only mode prohibited writes and all seven copied source-table hashes stayed unchanged. Exact record IDs, clocks, manifest hash and reproducible scripts remain in the private dated review.

There are no remaining starting-role or source-admission holds in this preview. Three **finishing** roles remain unknown across the twenty-four evaluated team sides: Giants Week7, Dallas Week7 and Chargers Week10. Their terminal offensive actions identify non-QB runners, so the existing service correctly preserves last-observed QB separately and leaves finishing null. Only the Giants hold belongs to the thirteen target sides; the other two are their opponents. Command success does not mean every personnel role is known.

The play-only comparison leaves eight starting roles unresolved; the prepared reviewed assertions resolve all eight. Twelve preserved listed/source discrepancies are resolved conclusions, not twelve remaining starter holds. Both Seattle–Washington sides share one game. All twelve games report proposed role/evidence changes, but no changes were applied.

This is local retained-source qualification, not native MySQL execution of the candidate or production repair. Driver-level numeric representations and fingerprints can differ; an authorized production application must re-read sources, revalidate assertions and compute native fingerprints. The eight assertions still require explicit admission through the existing reviewed single-game workflow. Publication/first-observed distinctions, the weaker Week5 corroboration label, original forecast immutability and all injury/different-starter guards remain intact. No push, deployment, provider refresh, schema change or cleanup occurred.


## Finishing-role source review — December 11

A bounded follow-up inspected both feeds' terminal sequences, retained official game accounts and the source archive inventory for the three unknown finishing roles. All three terminal action identities matched the preceding retained-source preview. No source supplied a supported terminal-snap QB identity, so finishing remains null. The investigation is complete within the inspected sources; this is not an open code defect or evidence that a backup did enter.

| Case | Supported observation | Missing evidence |
| --- | --- | --- |
| Giants / Week7 | McCarthy passes in overtime, then two running-back carries end the game. The official account describes the winning runs. | QB identity on the terminal winning handoff. |
| Dallas / Week7 | Williams receives six consecutive carries on the final offensive drive. Prescott is the last observed QB. | Who hands off on the terminal carry. Passing totals and postgame quotes do not establish that snap. |
| Chargers / Week10 | Herbert completes a pass, Hampton runs three times, then the Chargers punt before the Ravens' final plays. | QB identity on the terminal offensive carry. Generic victory prose does not establish it. |

Two misleading narrative examples were explicitly excluded. A Dallas recap's related link about Milton winning another game is not a QB substitution in the Eagles game. The Chargers recap's broad statement that they ran out the clock is not an exact account of the punt and following Ravens possession shown in both play feeds. Neither text supports a finishing assertion. No automatic prose rule was added to convert these mentions into identities.

No raw JSON personnel fields were present in the sixty inspected secondary rows. The retained participation archive returned by the scoped inventory is for the preceding season; it was not borrowed for these games. The existing participation importer stores package/count/coverage observations, which do not identify the quarterback athlete on a handoff. This does not certify that every possible archive location was searched.

No code or assertion correction was warranted. Last-observed and starting roles remain distinct and unchanged, with all thirteen starter conclusions preserved. Reopen a finishing case only for new retained game-specific personnel, gamebook or explicit terminal-action QB evidence. Absence of an injury, a current depth rank or the lack of another passing line is insufficient. Source IDs, hashes, clocks, terminal descriptions and bounded-query receipts remain in the private dated report. No provider refresh, production write, push, deployment, schema addition or cleanup occurred.


## Combined release review — December 11

The combined candidate exposed a deployment interaction: the newly added daily PBP hand-off applied a whole season of postgame roles before the eight reviewed document assertions had been admitted. The play-only retained-source comparison has eight unresolved starting roles, including the valid Giants label. A scheduled run could therefore clear a supported label before its reviewed evidence was supplied.

The hand-off is now preview-only using the existing default service mode. It reports `Postgame QB role preview` and `would update`, while preserving the feed import and coverage checks. Explicit single-game application remains available with all prior source and role guards. Two focused cases failed before correction: an ordinary matched starter's evidence was written, and an unproved conflicting label was cleared. Both now preserve all four QB identity fields and the original evidence JSON through a successful daily import. No new toggle, table, job or assertion loader was added. Postgame role persistence is deliberately manual in this candidate; automatic personnel reconciliation is not a release claim.

The full scoped check set covers389distinct cases:388passed in the combined run, with one missing-test-key environment failure; both shared read-model tests passed on the targeted rerun with a nonproduction test key. No application key was copied or committed. All changed PHP files pass Pint; regenerated OpenAPI matches the tracked artifact. The existing13case retained-source replay still matches every starter decision, all eight unchanged assertion files pass, and all twelve dry-run command/service outputs agree with unchanged source-table hashes. Three finishing identities remain unavailable as already documented. This review used local files and previously approved retained evidence only; no new production access or deployment occurred.


## Native JSON repeatability follow-up

The first authorized production application confirmed all thirteen starter outcomes and preserved forecast-output fingerprints. Native MySQL verification then exposed an object-key-order difference hidden by SQLite storage: persisted JSON and recomputed roles had identical typed values, but object keys were ordered differently. Eloquent treated reassignment as a new value, so repeated previews reported `would_update` even though the football evidence was unchanged.

The existing reconciliation now compares evidence with object keys ordered recursively before assigning the JSON attribute. Scalar types and list order remain significant; it does not sort participant lists or use loose equality. Identical evidence is not reassigned, avoiding unnecessary writes and timestamp changes. Real evidence, type and sequence differences still propose updates. A regression failed before correction; focused coverage includes nested reviewed assertions, object order, scalar types and participant ordering. No starter selection, injury gate, source validation or user approval was bypassed. Explicit reviewed application remains the user-confirmed path; the automatic daily step stays preview-only.
