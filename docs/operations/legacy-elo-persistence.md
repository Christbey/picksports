# Legacy Elo persistence and operating limits

This describes the prepared integrity successor, not a production activation. Concrete managed adapters exist for NFL, NBA, CBB, WCBB, MLB and WNBA; default activation remains unchanged. Registered capability is a code eligibility statement, not an authoritative baseline, fleet acceptance or release approval. CFB retains its separate versioned protocol. Rating formulas and tuning defaults are unchanged.

## Scoped activation preparation

`EloActivation` resolves the existing `SPORT_ELO_INTEGRITY_ENABLED` global switch or an explicit sport switch such as `SPORT_ELO_NBA_INTEGRITY_ENABLED`. All switches default to false. Global activation retains its existing behavior for all six supported sports; setting another sport's scoped switch to false does not opt it out of a true global switch. A reviewed NBA-only pilot must therefore leave the global switch false. Unsupported sports are not enabled by either path. Scoped environment switches must resolve to explicit booleans such as `true` or `false`; unrecognized strings are not coerced into activation. Malformed nonboolean configuration is refused.

Active publication additionally requires the exact physical target fingerprint. `SPORT_ELO_NBA_WRITE_TARGET_FINGERPRINT` supplies `elo_integrity.write_target_fingerprints.nba`; the same named pattern exists for NFL, MLB, CBB, WCBB and WNBA. An absent or empty value remains unconfigured and denies active publication. A supplied pin must be a lowercase 64-character SHA-256 fingerprint; malformed values refuse rather than selecting a target. Obtain the pin from the reviewed authoritative target observation, never from a connection alias or by automatically accepting the current target during publication.

The main MySQL connection accepts optional `DB_SESSION_TIMEZONE="+00:00"`. Its unset/null default preserves the framework connector's existing SQL statements and session behavior. Only null or exactly `+00:00` is accepted before a new PDO opens; malformed values, including connection-URL timezone overrides, are refused. This setting affects the main MySQL connection; secondary connections need their own separately reviewed explicit configuration. It does not alter an existing PDO, reconnect an admitted owner, or repair a session after capture.

Opting in is a separate reviewed fleet configuration change. Before enabling it, independently observe the source `@@system_time_zone`, session timezone and timestamp semantics, qualify TIMESTAMP compatibility on the restored clone, and verify every worker and capture process opens literal UTC sessions after the normal configuration-cache rollout. `SYSTEM` being effectively UTC does not satisfy managed admission's explicit `+00:00` requirement. Connector tests establish new-session behavior only; they do not prove source-time compatibility, fleet drain or cutover approval.

Gate drain evidence uses an explicit UTC cast so an observed UTC `TIMESTAMP(6)` value is compared with the actual instant, independently of the application's display timezone. Its wire value requires the managed path's existing literal `+00:00` SQL owner; this is not a general cast for arbitrary SQL session zones. Offset inputs normalize to UTC with microseconds retained. Actual future evidence still refuses admission and active writer checks. The cast does not rewrite stored evidence, change application timezone, repair sessions, or certify a drain.

Configuration remains subject to the normal cached-configuration deployment lifecycle. Verify effective flags and pins on every participating process after a qualified deployment; a process-local `config()` override is not fleet activation evidence.

These switches do not create admissions, change gates, drain writers, register approval, or authorize a rollout. Disabling either activation path after a durable admission does not restore legacy writes: the existing durable-state discovery still refuses fallback. A paused or incoherent gate also remains a refusal. The scoped configuration permits preparing a bounded pilot without forcing unrelated sports into managed mode; their source, legacy and durable-admission guards remain in effect.

Before activation, qualify a populated isolated clone and verify its restore path, SQL UTC sessions, exact target, source chronology, and the entire cross-team cutoff cohort. Individually admissible baseline rows do not prove a coherent rollout: a final game before one participant's reviewed cutoff but after the other's is refused. Such a conflict requires separately reviewed coherent reconstruction, never altered cutoff timestamps or fabricated per-game receipts. Drain every participating writer and input-capture path before a refreshed reviewed admission and controlled forward canary. Gate-transition tooling and production admission are separate operational work; this configuration change performs neither.

## What the persistence checks establish

Supported writers use the current stored game and team state on the admitted database target, serialize their writes, check save results, and verify the stored rating/history fields before commit. A rejected model save, wrong target, incomplete pair, or mismatching receipt refuses the transaction instead of reporting successful partial publication. Review the sport-specific caller and its supported return shape; a returned model instance or an existing pair alone is not a new source-validity certificate.

The managed writer verifies the final whole persistence cohort, including application/effect evidence and entity heads, on its original PDO and owned transaction depth. A later callback rewrite, canceled save or leaked savepoint cannot acknowledge a partial result. Large postimages are bounded in SQL before transfer into PHP.

The persistence batch admits at most 60,000 writes and 32 MiB of normalized ledger content, with a 2 MiB per JSON-field limit and 4,096 bytes per scalar. SQL byte-length probes precede postimage materialization. These are admission bounds, not measured PHP heap, concurrency, latency or production capacity. The policy contributes to the configuration hash: an existing managed cohort cannot be reused automatically after the policy changes. WNBA preserves its existing league anchor before the managed sport gate, Games, sorted Teams and history across its forward writer, baseline admission, input capture and rollover. Admitted-mode historical replay is refused even after the local flag is disabled. Replay reconstructs only its declared season range and history; it does not manufacture whole-career baselines or update current Team ratings. Known observed clocks and strict participant chronology remain required. Foreign transaction entry is refused rather than assuming a caller already holds a safe lock order.

CFB validates every active ancestor pair, its current result/clock/configuration fingerprint, historical FBS eligibility, and the new UTC history/initialization receipts under its bounded source fence. It refuses an unapplied earlier participant result before a later direct write or owned forecast. Initialization, final history/rating changes and candidate retirement share checked final-cohort acknowledgement. See the CFB guide for its separate unreleased model, candidate and UTC policy.

## Limits that remain in enabled legacy mode

Unreceipted history is not silently promoted into managed authority. Existing-pair reuse and extension through unreceipted participant history refuse with an actionable cutover requirement. Turning a feature flag off does not bypass an existing durable admission/gate: current locking discovery remains enforced. Explicit read-only previews may remain available, but their values are not source-history certification.

The prepared first-admission successor refuses a later eligible participant final even when that predecessor has no history. It preserves a genuinely earliest first write and the established nonfinal, missing-score and missing-Team no-write paths. An earlier calendar day refuses without inventing a time; same-day ordering requires known, strictly ordered clocks. A genuinely nullable NFL target remains supported when it is alone or every relevant final is on a known later day. A same-day unknown clock cannot establish ordering. Existing-pair reuse, corrected ancestry and unreceipted extension still require reviewed cutover; this is not an automatic replay or baseline.

Admission owns the original PDO transaction and refuses external Game-first transactions before source work. WNBA keeps its league anchor before the durable sport gate. On an installed managed schema, a missing gate row refuses; a durable managed admission remains enforced with the process flag off. A genuinely untouched schema retains the legacy anchor path rather than requiring an unavailable new table. For supported initial legacy writes, current locking reads fence the bounded participant Game inventory before sorted entity/history locks. The final held-source checkpoint rechecks the admitted facts without acquiring a late Game lock. No-write models cannot be promoted to writes by a retrieved callback. This defined source/depth boundary does not claim universal protection against arbitrary SQL-query or committing hooks.

MLB also fences the material selected-starter dependencies across otherwise disjoint Game/Team pairs. It retains the existing maximum-innings selector and historical PlayerStat/Game Team context; current roster membership is not substituted for that history. An incomplete selected-pitcher pair preserves the established Team-only path. Discovery and current reads refuse a newly expanded dependency instead of acquiring an unplanned late Game lock.

The shared inventory admits at most 10,000 Games and bounds each projected scalar to 256 bytes in SQL before PDO transfer. MLB separately bounds its Game/stat inventories to 10,000 rows and applies a 32 MiB cumulative normalized admission-read budget, including preflight, current and final rereads of the same physical facts. That counter is not a unique-row inventory size, PHP heap limit, or aggregate PDO-wire ceiling; its check follows individually SQL-bounded reads, and an over-budget final checkpoint rolls back temporary writes. These finite policies are availability limits, not measured fleet capacity. MySQL requires REPEATABLE READ; SQLite requires read-uncommitted to be disabled.

The original NBA/WNBA, Team-sharing MLB and pitcher-only MLB fault controls are retained separately from their scoped passing successor controls. SQLite availability/chronology controls also pass, including an actual nonvacuous PDO scalar probe and the isolated cumulative-budget refusal. Native predicate, stale-snapshot and unsupported-isolation bodies and whole-candidate acceptance remain required before a production-ready claim. No gate activation, source-clock manufacture, historical receipt backfill or release approval follows from these tests.

The managed path requires an explicit reviewed sport-specific baseline/target before normal forward application. Source corrections and unsupported transitive reconstruction are explicit refusals, not an automatic replay implementation. The public `sports:admit-elo-baseline` command is a bounded dry run by default. Its explicit `--apply` path requires an exact current batch `--fingerprint`, a bounded `--review-reference`, a complete adapter and a coherent drained `admitting` gate. The batch fingerprint includes the physical target and source evidence. An `apply_available` report is admission eligibility, not active-writer, fleet, restore or rollout certification. Reviewed admission, writer/fleet drain, compatible targets and actual native/whole-candidate acceptance remain release gates. Do not force a backfill, fabricate a kickoff or source fingerprint, delete evidence, or call ratings calibrated betting probabilities.

Baseline application rechecks the final current Team/Player, selected legacy-history pair and already-planned Game sources against the reviewed inputs after new receipt/head callbacks. The final clock-only model construction is event-free, so that reread does not dispatch new `retrieved` callbacks after the new rows were checked. Source drift refuses and rolls back the admission. This is a defined publication-source checkpoint; it does not promise protection against arbitrary SQL query or committing hooks.

## Current-season CBB preparation

CBB's automatic legacy initializer is separate from explicit managed rollover. It admits at most 1,000 Teams, reads only their IDs and rating projections, and uses each Team's latest row from exactly the previous season (date, then ID); a missing prior row uses the declared mean. It retains the existing regression arithmetic and completed initialization marker. The owned transaction checks rating saves, the final Team/ModelRun cohort and the exact prior-source selection, including an absent source that appears during callbacks. A refusal rolls back the operation rather than acknowledging partial preparation. The finite bound is an admission policy, not measured production capacity.

The command and legacy forecast caller bypass this legacy initializer when managed mode is selected, then use their existing managed protocol/input admission. A process flag alone does not supply a baseline, coherent active gate, physical target or approval. Direct legacy initialization still refuses managed/durably admitted state. The command refuses caller-owned transactions before mode/source SQL and does not consume that transaction. Existing current-season history or a completed initialization marker preserves the established no-op; that marker does not certify historical source validity or create managed authority.

## Explicit legacy season rollover receipt

The `sport_elo_legacy_rollovers` table records the explicit NFL/CBB/WCBB legacy season operation and its stored projection/configuration/source-history receipt. Repeating that same operation reuses its receipt rather than compounding regression. An inconsistent receipt or contradictory/partial existing history requires review. Complete pre-existing unreceipted history can be preserved without fabricating receipts or approval.

The legacy rollover admits at most 10,000 teams and regression factors representable exactly at seven fractional decimal places after insignificant zeros are normalized. Unsupported precision is refused rather than rounded.

The separate manual MLB regression command admits at most 1,000 teams and 20,000 players with existing Elo ratings. It locks the sorted team roster and processes players in ascending 128-ID batches within one SQL transaction. This remains an explicit rating mutation; do not treat repeated manual invocation as a read-only probe or as a universally idempotent season operation. These are code admission bounds, not measured capacity, latency, headroom, or SLO certification.

The earlier prepared migration inventory was 387: the legacy rollover ledger is migration 385, the disabled WNBA gate is 386, and nullable CFB UTC receipt additions are 387. The latter have no default/backfill and forward-only rollback. This is an inventory statement, not evidence that a production schema has been upgraded.

This ledger does not create managed heads, approve historical source timing, or activate a model. The migration’s rollback refuses to delete retained receipts; use reviewed forward recovery. Deploying the new schema and its caller requires an authorized source-bound upgrade plan. The earlier isolated 356→384 migration/restore evidence stays historical; it does not certify the new migration or a current populated-production upgrade, writer drain, PITR, or object/key recovery.

No migration, reset, replay, flag activation, provider refresh, or production mutation is authorized by this guide. See [CFB Elo](../cfb-elo.md) for its reviewed rebuild procedure and [model lifecycle](../model-lifecycle.md) for approval boundaries.

Explicitly malformed score edits on a persisted MLB game return a no-write skip before reload; an untouched cached incomplete game instead reloads the locked current stored result, while unpersisted-game behavior remains unchanged.

## Explicit CBB team-scoped managed rollover

`sports:rollover-elo cbb --season=2027 --team-factor=... --team-ids=...` can inspect one explicit cohort of1–100 unique existing Team IDs. Omitting `--team-ids` retains the original whole-roster behavior for every sport. The selected path is CBB-only; it does not create a league eligibility whitelist, exclude current participants, infer membership, or initialize missing heads. An unknown or subsequently participating Team still needs its own reviewed admission.

The selected IDs and selection-policy version are included in the target-bound plan fingerprint. Apply requires that exact fingerprint; its per-entity receipts retain the selected scope and reviewed plan identity. The same source locks, immediately preceding admitted season, complete pending-history/dependency closure, unreceipted target-history refusal, factor arithmetic, transaction and persistence verification remain mandatory. Existing target-season `baseline_admission` rows outside the explicit scope are preserved; selecting one still refuses the incompatible transition. This does not reinterpret old-season history as a current-season baseline.

An operational cutover must derive the complete needed cohort from actual season participants, qualify each prior-season baseline and the whole cross-team cutoff cohort, and keep participating writers/input capture drained through gate transition, selected rollover and forward validation. Baseline application uses the existing admitting gate; managed rollover still requires the existing coherent active gate, enabled sport and exact physical target. Do not release ordinary workers in the intermediate state. The normal CBB pipeline does not pass `--regress`; its managed command and forecast paths bypass the legacy global initializer. Global `--regress` remains a whole-roster request and can correctly refuse a mixed-season roster.

The factor is an explicit reviewed scientific choice. Zero carries admitted ratings unchanged; another factor applies the existing regression formula once. A scoped dry run is not activation, source repair, native qualification or production write approval. No schema change, history deletion, fabricated time, inferred period, source acceptance or automatic replay follows from this capability.

## Reviewed WCBB season rebuild

The existing `wcbb:calculate-elo` command has an explicit rebuild mode for a
season whose legacy team cutoffs cannot form a coherent forward cohort. It
reuses `WCBB\CalculateElo::previewChanges()`; it does not change the Elo formula
or create a new table. Ordinary command execution retains its guarded path.

```sh
php artisan wcbb:calculate-elo --season=2027 --rebuild
php artisan wcbb:calculate-elo --season=2027 \
  --apply-rebuild=<reviewed-fingerprint> \
  --review-reference=<approved-recovery-and-model-review>
```

The approved policy starts a team with its stored prior-season closing rating
regressed 30% toward 1500, or 1500 when the prior rating is missing. For example,
1600 becomes1570 and1400 becomes1430. A missing prior rating's1500 is an
explicit model assumption, not a recovered historical observation. Stored
eligible final results are replayed in observed kickoff order using the
existing neutral-site, home advantage, K-factor and margin calculations.
Conflicting participant clocks, incomplete current results, invalid prior
pairs and uncovered later prior-season results refuse the candidate.

Preview returns a physical-target/source/configuration fingerprint and makes
no rating/history changes. Apply requires that exact current fingerprint and
a bounded review reference, starts its own transaction, and requires WCBB's
durable state to remain pristine: disabled generation0 and no managed ledger
rows. A staged scoped flag alone does not authorize normal forward writes.
Any durable admission or active managed state prohibits this legacy rebuild.
Partial date/week filters, `--reset` and a second `--regress` cannot be combined
with rebuild mode.

Before applying, preserve the complete old WCBB history and rating evidence in
an approved private recovery copy and verify an append-only restore/rehearsal
in the existing disposable database. Do not reset that database or overwrite
other sports. Apply replaces only the requested season's WCBB history and
selected team rating projections; prior-season history, source games,
unowned team fields, other sports and immutable forecasts must be preserved.
An uncertain acknowledgement requires independent readback, not a blind retry.

Rebuild alone does not enable the production pipeline. Keep participating
writers/capture paths drained, verify the rebuilt cross-team cutoff cohort,
then use existing reviewed baseline admission and the scoped managed gate.
Restore the original queue/scheduler controls and require a real successful
normal WCBB worker pipeline, fresh canonical forecasts and healthy model
heartbeats before claiming production acceptance. Database cleanup is separate.

CBB and WCBB reuse the covered-game batch audit in
`Sports\AbstractCalculateEloCommand::pendingCoordinatedGames()`. It verifies
locked eligibility, heads, historical source/effect receipts and chronological
gaps once, then sends genuinely pending games through the normal writer.
Other sports retain their existing per-game command behavior.

Focused qualification for this implementation: WCBB16 tests/99 assertions and
CBB16 tests/56 assertions passed using explicit SQLite-memory configuration.
The restored production-sized native MySQL rehearsal rebuilt2,038 games for
684teams (363prior closers,321defaults) in2.346seconds, replacing3,038 current
season rows with4,076 replay rows. Independent hashes preserved other sports,
WCBB source games, prior history and unowned team fields. This is local
qualification; production admission and actual worker acceptance remain
separate operational checks. Push-triggered test suites remain disabled.
