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

After the existing `nfl:sync-nflverse-pbp` source validation, archival, import and completed-game coverage checks succeed, it refreshes postgame roles using the same service. No new job, queue, schedule or table is added. The command separately reports source-held games, unresolved starting/finishing roles and conflicting starter sources; successful play coverage is not proof that every role is resolved. An upstream import/coverage failure does not run role reconciliation.

`Game::quarterbackRoles()` exposes those stored observations. NFL legacy game resources and both API v2 model/summary paths return an additive `quarterback_roles` object with home/away entries. Before reconciliation they are null. Other sports omit the field. OpenAPI describes it as optional and NFL-only. Existing frontend callers tolerate this additive field; no new role panel is claimed here. Current QB-name readers use the reconciled game columns; an unresolved conflict does not remain an apparently authoritative name.

Release implications are explicit: enabling this candidate's existing daily command will write postgame evidence and may correct or clear conflicting final starter labels. Production has not received these local changes. Do not run `--apply` or release this flow as part of a read-only analysis. Frozen original forecast selections and historical evidence remain unchanged.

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

The source must exist in `nfl_research_documents`, match the retained hash and excerpt, belong to the game's team and its configured official domain, and have a publication date within the bounded game window (seven days before through two days after). The named QB must also match the uniquely roster-resolved first observed QB; an incompatible opening action refuses the assertion. Source identity/linkage checks do **not** establish arbitrary prose semantics: the reviewer must confirm that the excerpt actually identifies the starter for this matchup, rather than mentioning availability, a backup, a photo caption or another game.

Accepted evidence yields `starting_status=reviewed_official_starter`, distinct from an observed opening action. Both the reviewed assertion and prior listed identity/source are retained in the existing game evidence JSON; the current label and side-level provenance agree. Subsequent daily reconciliation revalidates the stored source assertion without scanning articles or fetching a provider. Hash, quote, team, domain, date, event or player mismatches hold the game without mutation. Source-backed reconciliation is idempotent and survives ordinary schedule/CSV refreshes.

This is **postgame reconciliation**. A document published before kickoff but first observed afterward is not evidence that the original forecast had it. Original frozen forecasts remain unchanged. Reviewed assertions are not generated automatically from first-passer identity or from general natural-language matching.

## Opening-drive corroboration is a separate conclusion level

A reviewed official game account can identify the QB on the opening possession without supplying personnel for an opening handoff. A reviewed assertion may explicitly select `conclusion_level=corroborated_opening_drive`; the default remains `explicit_lineup` for existing reviewed files.

This level requires a retained `fixed_drive` identity on the first scrimmage action and exactly one uniquely roster-resolved QB observed on that opening drive. The selected QB must match that identity and the reviewed official source assertion. Missing drive IDs, multiple QBs or a QB first observed only on a later drive remain held. The source quote/hash, team/domain/date/event and player checks still apply; the excerpt's meaning is reviewed, not inferred by an automatic article parser.

An accepted role is labeled `reviewed_corroborated_starter`, distinct from `reviewed_official_starter` and `observed_opening_qb_action`. This records a supported conclusion without claiming direct first-snap personnel proof. Original schedule labels and their source remain preserved, normal refreshes cannot undo the reconciliation, and postgame evidence does not rewrite a pregame forecast.

New CSV-only fills now use `schedule_listed_final_starter`, replacing the overstated `confirmed_final_game_starter` label. Matching provider identity/date/score validates the source linkage; it cannot independently confirm a QB label when retained sources disagree. No existing production records are relabeled by this local change, and no prediction/approval status or numerical setting changes.
