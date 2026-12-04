# Elo integrity first slice: proposed schema and admission

Proposed implementation boundary before runtime edits. Scope: NFL, NBA, MLB, CBB and WCBB only. CFB retains its separate audited implementation. WNBA retains its existing cooperative gate/replay until all its writers can switch together in a separately reviewed adapter. Reserve `2026_11_26_060000_create_sport_elo_integrity_tables.php`; no historical migration changes.

## Stable gate and inactive writer protection

Create five stable sport gate rows in the migration, each disabled. These are coordination records, not invented historical receipts. Neither a dry run nor ordinary inspection creates a row. Reject every sport outside the fixed five-key whitelist.

The first slice's production adapter-capability registry returns no coordinated sports. Baseline apply therefore refuses even if someone changes configuration or a gate row. Later adapter slices may register a sport only when every supported rating/history writer for it participates in the same protocol, including MLB pitcher and standalone offseason writers. Keep the feature disabled by default. Before enabling admission, require schema verification, a verified old-worker drain and actual-engine acceptance. Configuration alone is not proof of coordination or liveness.

Future admission requires all of: feature enabled; complete adapter capability; matching protocol, calculation version and configuration hash; gate mode `admitting`; and a nonempty recorded drain reference/time. Coordinated ordinary writers must refuse that mode. Gate mode `active` is reserved for fully admitted ordinary writers; `disabled` permits no new-ledger mutation. Mode activation is not exposed in the first command. Baseline apply never alters a team's or pitcher's rating, old history, or a provider record; it records exact current admission and creates its head. The uncoordinated legacy writer path remains an explicit release gate while disabled.

## Exact proposed columns and constraints

Use unsigned bigint IDs, `timestamp(6)` evidence times, SHA-256 `char(64)` hashes and JSON snapshots. Proposed rating/delta capacity is `decimal(12,4)`; regression factor is `decimal(8,7)`, with finite `[0,1]` admission. Fixed-scale normalization must reject lossy input rather than hash binary floating-point approximations.

### `sport_elo_writer_gates`

- `sport varchar(8)` primary key; seeded `nfl`, `nba`, `mlb`, `cbb`, `wcbb`.
- `mode varchar(16)` default `disabled`; application whitelist `disabled`, `admitting`, `active`.
- `protocol_version unsignedSmallInteger` default `1`.
- `calculation_version varchar(64)` nullable; `configuration_hash char(64)` nullable.
- `generation unsignedBigInteger` default `0`.
- `drain_reference varchar(191)` nullable; `drain_verified_at timestamp(6)` nullable.
- `created_at`, `updated_at` timestamps.

### `sport_elo_season_initializations`

- `id` primary key; `sport varchar(8)` FK to gate, restrict delete.
- `entity_type varchar(16)` (`team`, or MLB-only `pitcher`); `entity_id unsignedBigInteger`.
- `season unsignedSmallInteger`; `calculation_version varchar(64)`; `configuration_hash char(64)`.
- `kind varchar(32)` (`baseline_admission` or later `season_rollover`).
- `baseline_kind varchar(32)` (`declared_default`, `reviewed_legacy_current`, `prior_receipt`).
- `rating_before decimal(12,4)`, `rating_after decimal(12,4)`.
- `prior_rating decimal(12,4)` nullable; `regression_factor decimal(8,7)` nullable. Baseline admission has no invented regression factor.
- `prior_effect_id unsignedBigInteger` nullable, restrictive FK to application effects, added after those new tables exist.
- `source_history_table varchar(64)` nullable; `source_history_id unsignedBigInteger` nullable. These are validated polymorphic evidence references, not fake FKs to one sport's table.
- `source_fingerprint char(64)`; `receipt_hash char(64)`.
- `evidence json`; `review_reference varchar(191)` nullable.
- `observed_at timestamp(6)`; `recorded_at timestamp(6)`.
- Unique `(sport, entity_type, entity_id, season, calculation_version)` with a short explicit index name.
- Index `(sport, season, calculation_version)`.

### `sport_elo_applications`

- `id` primary key; `sport varchar(8)` restrictive FK to gate.
- `game_id unsignedBigInteger`; `season unsignedSmallInteger`.
- `calculation_version varchar(64)`; `configuration_hash char(64)`; `source_fingerprint char(64)`; `receipt_hash char(64)`.
- `played_at datetime(6)`; `source_snapshot json`; `recorded_at timestamp(6)`.
- Unique `(sport, game_id, calculation_version)`; index `(sport, played_at, game_id)`.

### `sport_elo_application_effects`

- `id` primary key; `application_id` restrictive FK to applications.
- `entity_type varchar(16)`; `entity_id unsignedBigInteger`; `team_id unsignedBigInteger` nullable context.
- `initialization_id` restrictive FK to season initializations.
- `previous_effect_id` nullable restrictive self-FK.
- `rating_before`, `rating_after`, `rating_delta` as `decimal(12,4)`.
- `games_started_before`, `games_started_after` nullable unsigned integers for MLB pitchers.
- `evidence json`; `recorded_at timestamp(6)`.
- Unique `(application_id, entity_type, entity_id)`; index `(entity_type, entity_id, id)`.

### `sport_elo_entity_heads`

- `id` primary key; `sport varchar(8)` restrictive FK to gate.
- `entity_type varchar(16)`; `entity_id unsignedBigInteger`.
- `initialization_id` restrictive FK to season initializations; `last_effect_id` nullable restrictive FK to effects.
- `season unsignedSmallInteger`; `calculation_version varchar(64)`; `configuration_hash char(64)`.
- `rating decimal(12,4)`; `source_fingerprint char(64)`.
- `last_played_at datetime(6)` nullable; `last_game_id unsignedBigInteger` nullable.
- `generation unsignedBigInteger` default `1`; standard timestamps.
- Unique `(sport, entity_type, entity_id)`.

Initializations, applications and effects are append-only. Method-level save/delete/numeric guards cover ordinary and quiet APIs, including stale objects after persistence. No existing receipt may be updated merely to change an active pointer. Heads/gates are the explicit mutable coordination records; they change only under their selected connection's transaction/gate protocol. Restrictive parent FKs retain receipt chains. Query-builder/raw SQL immutability is not claimed. Migration rollback refuses destructive table removal; use forward repair and coordinated compatible code.

## Baseline inspection and apply contract

Command proposal: `sports:admit-elo-baseline {sport} --season= --entity-type=team --ids=* [--apply] [--fingerprint=] [--review-reference=]`.

Require explicit sport, season and between 1 and 100 unique positive IDs; pitcher is supported only for MLB. Dry run is default and writes nothing. Read a bounded exact current projection, selected latest legacy history and its current game/participant context on the selected model connection. Return record IDs, normalized numeric strings, admission status/reason and one deterministic batch fingerprint; no secrets or provider calls.

Admit a declared default only when no prior history exists and the current projection exactly equals that version's declared default. A null/nonfinite projection is unavailable, never zero. Reviewed legacy-current admission requires a coherent latest stored history/current projection and a review reference; it records what is verified now, not an invented original configuration or historical observation. Missing, ambiguous, one-sided or mismatched latest history is `legacy_unknown` and refuses apply. A requested season must match the selected baseline's actual context; it cannot relabel a future or unrelated record.

Apply requires the exact dry-run batch fingerprint and review reference. Lock gate first, then relevant game/source identity rows, teams, pitchers, heads and existing receipts in deterministic order. Re-read all evidence with current reads and compare fixed-scale values/source identities. Reject the whole batch on drift or conflict; preserve every old row. Create admission receipts and heads atomically. Repeating an unchanged admission reuses its immutable receipt without touching timestamps. No application/effect history is invented during baseline admission.

## First-slice proposed files

- Migration `database/migrations/2026_11_26_060000_create_sport_elo_integrity_tables.php` and disabled `config/elo_integrity.php`.
- Models `SportEloWriterGate`, `SportEloSeasonInitialization`, `SportEloApplication`, `SportEloApplicationEffect`, `SportEloEntityHead`; shared immutable-receipt concern.
- Services under `app/Services/Sports/Elo/`: fixed-scale normalization, whitelisted sport/source registry, coordinated writer capability registry, and baseline admission.
- `app/Console/Commands/Sports/AdmitEloBaselineCommand.php`.
- Pest tests for exact fixed-scale values, append-only ordinary/quiet/numeric/deletion APIs, default/coordinated-mode refusal, bounded dry runs, whole-batch drift/rollback, coherent admission/idempotence and legacy-unknown refusal.
- A separate actual MySQL snapshot/upgrade test once the runtime slot is granted. Preserve earlier twelve-additive proof unchanged; do not relabel it as this migration's proof.

No existing ordinary calculator, rollover writer, CFB or WNBA runtime is modified in this first slice. Positive synthetic admission tests may inject a fully coordinated capability to exercise the guarded transaction, but must also prove the real first-slice registry refuses production apply. That test seam is not a production activation path.

Source registry detail: legacy WCBB history dates are stored in `game_date`; NFL/NBA/MLB/CBB and MLB pitcher history use `date`. The registry must declare this mapping explicitly. No runtime Schema guessing or successful SQLite query is evidence that the MySQL column exists.

Approved chronology refinement: new played-at fields use `DATETIME(6)` and an explicit UTC cast, retaining dates before 1970 without session/app timezone reinterpretation. Current-time observed/recorded/drain evidence retains its proposed timestamp columns. Date-only or invalid chronology strings are refused; no unavailable time becomes midnight.
