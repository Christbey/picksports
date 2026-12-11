# NFL feed, identity and feature inventory

Reviewed locally December 10, 2026. This traces existing code, not current production completeness or freshness. See the [local work plan](local-data-confidence-plan.md). No provider refresh, production write, model setting change or schema addition is part of this review.

## Identity namespaces

| Identity | Storage and meaning | Matching boundary |
| --- | --- | --- |
| Team | `nfl_teams.id` is the local key; `espn_id` is ESPN's team key | ESPN ingestion resolves exact provider IDs. nflverse resolves normalized abbreviations to local teams, not display-name similarity. |
| Player | `nfl_players.id` is a local integer; `espn_id` is the athlete key; `team_id` is current roster affiliation | Current roster membership does not prove historical affiliation or a pregame starter. |
| nflverse QB | GSIS string such as `00-0000001` | Game QB labels and nflverse forecast contexts can carry this string. It is not a local player ID. Never cast it to an integer to join players. |
| Game | `nfl_games.id` is local; `espn_event_id` and `nflverse_game_id` are provider identities | `sport_event_id` links the canonical event and its provider mappings. A synthetic `nflverse:` ESPN-field value is not a real ESPN mapping. |
| Forecast QB context | `qb_id` depends on the selected source | ESPN contexts use local player IDs; nflverse contexts use GSIS strings. Preserve source/type when interpreting this field. |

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
| [Frozen input capture](../../app/Services/NFL/Predictions/NflRecommendationInputBuilder.php) | Canonical recommendation inputs → stored research reader | Future captures retain supplied QB names. Older missing names remain unknown. |

Research uses the existing pregame preview source selection locally, including the verified availability overlay. The AI explains/cites supplied evidence; it does not own numerical adjustments. Reference linkage does not establish that every conclusion follows from a cited scalar. Official-document evidence has existing bounded selection/text and freshness guards; this inventory does not broaden them.

[Scheduled NFL work](../../routes/console/nfl.php) includes ESPN game/detail work, rosters/depth, nflverse layers, pregame metadata, odds and model windows. [Research scheduling](../../routes/console/nfl-research.php) is separate. Configured schedules are not proof of successful worker execution or fresh observations; manual repair/import commands are not automatically recurring feeds.

## Repairs and next review

Two local regressions failed before their fixes: equivalent ARZ/ARI and JAC/JAX identities were rejected by the final-QB verifier; changing an ESPN event ID between discovery and the locking read still allowed starter writes. The verifier now accepts those aliases and rechecks the exact ESPN source key before mutation. Unknown/swapped teams, mismatched scores/dates and conflicting starters remain rejected. Focused identity/import/availability checks: **70 passed, 228 assertions, 4.06 seconds**; formatting passed.

Remaining review points are explicit, not claims of production corruption:

1. Schedule import collision/atomicity review is complete locally; see the command contract below. Native concurrent-writer behavior has not been qualified by the SQLite checks.
2. The importer now refuses duplicate normalized team abbreviations instead of silently overwriting its lookup. A read-only production identity/coverage audit is still needed to determine whether duplicates actually exist.
3. Forecast `qb_id` has mixed namespaces. Frozen capture retains ID/name/status but not all source metadata. Review downstream interpretation before introducing any merge or identifier conversion.
4. nflverse roster lookup can fall back to a latest other-season record for name/experience. Review time scoping separately; that fallback is not current-team proof.
5. Production freshness, unmatched feed rows and per-game feature activation still need measured receipts. This code inventory does not certify the full slate or resolve all partial research reports.

Next: review mixed QB namespace/source visibility and roster time scoping locally. Review the evidence and intended changes with the user before any release. Database cleanup remains deferred.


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
