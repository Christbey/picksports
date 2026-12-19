# CFB pregame pipeline

Scope: operator reference for the current checkout, verified against command signatures and configuration on November 17, 2026. Production deployment, active release, and enabled gates must be checked in the active environment; see [production access](production-access.md).

## Preconditions and side effects

The pipeline repairs stored source data, refreshes metrics/market/personnel inputs, calls providers, and publishes forecasts. It is an explicitly authorized maintenance operation, not a step for answering an analysis question. Use a verified season/week/game scope and durable configured `CFB_SOURCE_DISK` and `CFB_MODEL_DISK` disks. Inspect the selected approved release and existing artifacts; this guide does not authorize activation or promotion.

## Operating flow


The existing scheduled pregame command now checks and repairs relevant completed games, calculates EPA/drives, refreshes Elo and metrics, refreshes prices/weather, and generates each upcoming game independently. It records a forecast as complete only when a fresh published prediction exists. Results retain source, artifact and prediction identifiers.

Drive normalizer v5 and EPA reconstruction use the hash-verified accepted ESPN summary scoring ledger when available. Every scoring play must match the accepted play order, the scoring team, and both final scores. Non-scoring cumulative snapshots can contain premature points or pre-conversion rollbacks; they are not scoring events. Reconstruction operates on copies, preserving archived raw plays. Missing or inconsistent ledger evidence remains blocked, and legacy archives without a ledger retain the original score checks. Touchdown descriptions containing a conversion remain scrimmage plays. Changes to the accepted boxscore ledger or normalizer version invalidate normalized stage reuse.

A missing odds feed does not stop score forecasts. Indispensable shared membership/rating/metric failures still stop the run; unreliable team personnel or incomplete historical boxscores block affected games with a recorded reason. Release 1.7.1 separates current core forecasts from optional play reconstruction: each historical rebuild runs in a bounded worker, incomplete play history excludes local EPA metrics and the possession challenger, and the published input-quality flags prevent betting qualification. Older releases still require complete play history. These failures remain visible and are not relabeled as healthy. The ledger covers repair, normalization and forecast stages; shared refreshes retain existing cache/command controls. It is not yet a fully queued stage graph with worker heartbeats.

`cfb:audit-forecast-freshness --season=2026 --week=6` checks the entire FBS/unknown-membership weekly board, not a sample. It fails if any upcoming forecast is missing, older than six hours, unsafe, or captured before the current team metrics. Games already started retain their original pregame publications as archives; they must never be regenerated retroactively.

For urgent whole-week recovery, `cfb:run-pregame-pipeline --season=2026 --week=6 --days-forward=8 --core-only` skips optional play reconstruction while preserving required source repair, current ratings/metrics/personnel, isolated publication, and the approved release's quality exclusions. This does not certify missing play evidence as complete. The normal pipeline continues attempting normalization, and subsequent refreshed forecasts use validated play evidence when available.

The weekly orchestrator runs shared refresh commands in separate processes. Team metrics refresh only the required teams in batches of at most ten, avoiding a full-season temporary graph alongside the resident weekly job. Any failed batch stops publication; each game's forecast follows all required batches.

Scheduled pregame refreshes use `--queued` and run on the existing `sync` bulk worker rather than the web/app worker. The season-unique queued job records its actual completion or partial/failure outcome in `cfb:pregame:worker-status`, exposed by `cfb:pipeline-status`. Dispatch alone does not create a generation heartbeat. Urgent queued recovery adds `--queued` to the scoped `--core-only` command above.

When ESPN team-yard totals conflict with its passing/rushing categories, `cfb:sync-cfbd-team-boxscore --game=ID` can import a separate CFBD team-stat revision. Acceptance requires the exact final event, both mapped team identities and scores, complete required categories, valid conversion counts, and independently reconciled yards. The raw CFBD payload and imported attributes are archived with CFBD provenance. Only the core team-box requirement can use this evidence; ESPN player boxes and plays retain their original quarantine, so play-derived inputs and betting qualification remain held. `--games=ID,ID` scopes queued recovery to affected forecasts without touching other teams' metrics.

The existing hourly refresh cadence remains. The proposed ten-minute freshness objective has not been measured or claimed. Live scoring remains on its existing schedule. Offline training is deliberately not placed on the 512 MB application worker.

## Inspect and recover

Check command options before execution:

```bash
php artisan cfb:run-pregame-pipeline --help
php artisan cfb:pipeline-status --limit=50
php artisan cfb:audit-forecast-freshness --help
```

For an authorized recovery, replace the example season/week with the target scope. Review the dry run before queueing work:

```bash
php artisan cfb:run-pregame-pipeline --season=2026 --week=6 --days-forward=8 --dry-run
php artisan cfb:run-pregame-pipeline --season=2026 --week=6 --days-forward=8 --resume --queued
php artisan cfb:audit-forecast-freshness --season=2026 --week=6
```

Use `--game=ID` or `--games=ID,ID` to restrict recovery. `--core-only` skips optional play reconstruction while retaining the selected release's required quality checks; it does not establish full play coverage or betting eligibility. Stop on source identity/score mismatch, incomplete required history, failed metric batches, or unsafe publication. Inspect the recorded stage and worker outcome rather than assuming successful dispatch means successful generation.

## Immutable forecast record

Canonical event → immutable input snapshot → approved calculation release → successful calculation run → published prediction revision → final result revision → evaluation revision. Confirm the active read source before reporting performance. Legacy compatibility imports are not native verified calculation runs. A changed pregame input produces a new revision; never regenerate an original pregame forecast after kickoff to repair a historical score.

For canonical activation, use the existing cutover readiness command with the target season/week and review its full result before changing read/write flags. Generation, evaluation, and release registration mutate records and require their own authorized scope. Forecast promotion is separate from priced-market betting approval.

## Source repair and rollback

Keep original source archives and hashes. Official corrections must match exact event/team/score identity and reconcile reported categories. An accepted correction does not erase quarantined provider evidence; changed source evidence invalidates dependent normalization and forecasts. Missing values remain unavailable.

On failure, stop the affected publication/recovery scope, retain the last valid immutable revision, and inspect recorded errors. Roll back the code/configuration through the hosting workflow if required; do not delete published predictions, snapshots, decisions, or settlements. Recheck freshness, quality flags, and public API source metadata after recovery.

## Synchronous signal training memory

`cfb:train-football-signals` temporarily raises a smaller finite CLI memory limit to 512 MB for synchronous historical reconstruction. It preserves a larger or unlimited caller setting and restores the original limit when training succeeds or throws. This does not apply to the queued/cached-artifact fast paths. Use an explicit PHP CLI limit for larger offline work; do not rely on this command to configure persistent worker memory.

## Current source assessments and bounded scoring exports

Current readiness requires an observed assessment receipt for the current game identity/status/scores and a matching complete, applied projection. A non-null historical `accepted_at` alone is insufficient. Raw source bytes retain their hash identity; changed validation or context appends a new assessment, including A/B/A observations in the same second. Old accepted rows without observed context remain unknown and require explicitly scoped reassessment; do not manufacture an earlier availability time or run an automatic historical backfill. Official gamebook repairs additionally retain exact primary-source/configured-reference/stat fingerprints. CFBD team-only acceptance does not certify ESPN players or plays.

A standalone boxscore validation result of `complete` does not authorize replacing every retained player observation. A later payload can reconcile team passing/rushing totals while omitting an athlete or one of that athlete's categories. The player replacement guard still refuses to discard those stored fields, and the enclosing detail import rolls back both stat cohorts. Refused detail imports retain the `Complete CFB replacement was not admitted.` exception prefix with bounded JSON context: a fixed reason code, game ID and validated source hash. `observed_player_fields_missing` identifies this preservation refusal; other reason codes distinguish incomplete validation, conflicting athlete-team bindings and absent supported observations. This context contains no player names or observed field values and is diagnostic only. It neither grants acceptance nor relabels held evidence as ready. Check the hash-verified raw source and current assessment/acceptance receipts before planning a scoped recovery; do not stitch old and new feeds or rewrite hashes to pass a guard.

Drive projections now retain play and boxscore assessment receipt IDs. Receipt/context drift is checked under the game lock before replacing drives or writing EPA. Existing normalized records without those receipts must be rebuilt through an authorized bounded operation before scoring export; merely retaining the same raw source hash is insufficient.

`cfb:export-scoring-training` scans at most 100 games by default, accepts `--max-games=1..1000`, and processes metadata in chunks of at most 50 games. Zero/unbounded scope is rejected. Use `--after-game-id` and the output manifest's last scanned ID for explicit resumable shards. The manifest reports `complete`, `limit_hit`, `has_more`, `max_games`, and `chunk_size`; truncated or resumed shards return exit 2 and are not complete training datasets. Both Laravel and direct Python training refuse an explicitly incomplete scan manifest. Combining shards requires a separately reviewed complete manifest, identity/duplicate/availability verification, and aggregate resource scope; no implicit assembler was added.

New export rows retain exact source assessment receipts/context hashes. Training carries this evidence unchanged into evaluation and refit artifacts. Live challenger admission rejects missing provenance or changed source/context/receipt evidence before simulation. This does not promote a model or alter calibration/approval policy: an unavailable/stale optional challenger preserves the released baseline. Old artifacts lacking receipt provenance cannot be certified by an accepted timestamp alone. Full archive authenticity, model validation and prospective performance remain separate gates.

Challenger training proofs also retain a separate game-feature hash for date/time, season/type/week, neutral/venue facts and linked canonical kickoff. These fields affect cutoff/features but are broader than source-assessment identity/status/score context. A changed hash or an old artifact without it prevents live challenger admission; this narrow guard is not full equivalence across all model inputs.

## Export publication and immutable retry

A nonempty scoring export is registered only after artifact writes succeed or existing exact bytes are verified. Data keys use the data hash; new manifest keys additionally include their own SHA-256, so different manifest bytes do not overwrite a shared manifest. Exact matching legacy manifest keys remain readable/retry-compatible. The persisted registry winner must match the current publication before success is reported; a competing different winner fails without deleting either export's objects.

Empty scans retain their local manifest and exit 2 without remote dataset/registry publication. On partial publication failure, local immutable output and already written shared objects remain available for inspection; do not blindly delete content-addressed objects. Retry only with a compatible existing registry/manifest identity. Existing-object hash reads consume at most the expected local byte length plus one, require exact size/hash and close resources. Adapter transport buffering/timeouts and atomic physical visibility remain separate contracts; these checks do not claim universal object-store atomicity. See [the scoped publication evidence](../contracts/cfb-export-publication.md).


## Scoring artifact resource admission

The reviewed candidate scoring-artifact reader uses a bounded application stream read and refuses JSON above 16 MiB, one million lexical tokens or the decoder's depth-64 setting. Integrity is verified on the same admitted bytes before structural inspection/decode. Source availability must remain a real explicit-offset instant for both recorded-time and research loads; research permission does not manufacture a source clock. These are admission ceilings, not model parameters or permission to promote a challenger. Oversized or malformed artifacts require producer diagnosis and reviewed regeneration or a separately validated limit change; do not truncate, relabel or bypass admission.

These limits were verified with synthetic boundary/cleanup controls in a separate candidate overlay. They do not certify existing production artifact sizes, storage-adapter buffering, total process RSS or worker capacity. Local trainer manifest/output reads remain a separate resource-review gate. The change is not deployed by this documentation, and the earlier frozen whole-suite checkpoint excludes this later overlay.


Artifact creation cutoffs use the existing application-wall timestamp carrier before SQL comparison. UTC/offset request instants must not be compared as raw UTC wall strings against legacy stored creation times. An unrepresentable legacy cutoff is refused; this does not add UTC6 precision or certify database session configuration. Synthetic exact-row controls distinguish a model created after the requested instant from one already available.


### Offline trainer admission — November 27 private candidate

The training command admits at most 2 MiB of manifest JSON, 100,000 lexical tokens and depth 32. It stages the exact admitted manifest with a SHA-256 receipt, removes unrelated inherited credentials from the child environment, and rechecks the staged bytes after successful child exit. Artifact admission uses the reader's 16 MiB / 1,000,000-token / depth-64 ceilings and requires a matching dataset hash plus holdout and promotion-report arrays before archival. Staged manifests are removed on success and failure. Registration remains challenger-only with independent validation and prospective shadow required.

The source-bound scoped verification passed 56 tests / 189 assertions using a fake child. This does not validate a scientific fit, bound total stdout/stderr capture or operating-system memory, sandbox a same-UID child, or close archive/database atomicity and evaluation-sidecar retention. Python's existing preexisting-output refusal and exclusive evaluation-sidecar creation remain intact; retain the sidecar referenced by each real artifact. Production source-shape, dependency and fit acceptance remain release gates.


## Stage receipt generations — private candidate, November 28

A stage keeps the existing input-hash/version identity, 600-second cache lock, completed-result resume and failure cooldown. Each actual work reservation now advances the persisted unsigned-integer generation and pins the literal receipt ID. Terminal publication compares that exact ID, key, generation and running state. A superseded worker returns `busy` with `receipt_generation_superseded`; it cannot report completion or replace the newer receipt. Cache expiry alone, without a newer SQL reservation, does not refuse completion.

Inspect the newer receipt and the actual publication/source evidence before explicitly retrying. The receipt fence does not roll back a callback's provider requests, forecasts, external side effects or other outputs, and it does not authorize a repeat operation. No model settings, approval rules, stage version or provider budgets change.

Existing caller-owned transactions remain supported without committing the caller's transaction. Their nested reservation is not durable before work; this slice does not certify inherited lock ordering or cross-process publication atomicity. Simultaneous first-row reservations can fail on a uniqueness/deadlock conflict before work; this is not a deadlock-free cache-plus-SQL ownership protocol. The full existing generation domain is retained through 4,294,967,295. Exhaustion returns a noncomplete `busy` receipt result before work; do not delete history or reset counters to conceal it.

See the source-bound before proof (private verification record retained separately) and the final scoped receipt report for executed controls and their exact source epochs. Production deployment and arbitrary callback-output correctness remain separate gates.


## Private clock-recovery authorization work

The unadopted production-readiness successor adds explicit clock authorization records independently of scientific release approval. A request regenerates and checks the exact non-persisting mutation preview, then binds it to the existing current release, physical target, code and ledger under the release-first guard. Source clocks and release approval statuses remain unchanged. The new table is append-only through owned services; the read model rejects ordinary/quiet writes and deletion, while privileged bulk SQL remains an administrative boundary. Its down migration refuses evidence deletion.

This is an internal, synthetic-tested service, not a deployed operator command or public authorization endpoint. Revocation, atomic source apply and durable executed-before/after receipts are still pending. Do not manually insert records or treat the preview's hash as sufficient mutation authority. No production migration, model approval, provider refresh or deployment is authorized by these notes. Current evidence and exact limits are in the authorization foundation state (private November 30 verification record `resumed-authorization-foundation-state-2026-11-30.json`, retained separately from the source checkout).


#### Private atomic clock recovery qualification (November 30)

The isolated readiness successor now includes internal apply and revocation services, qualified with 33 SQLite and 33 MySQL contract cases. They require a separately persisted exact-preview authorization; apply owns release-first locking, bounded physical pre/postimage checks and an atomic audit receipt. They do not rebuild Elo, approve a scientific release or publish forecasts. This code has no operator command or public endpoint and has not been deployed. Actual two-session contention, populated upgrade and downstream rebuild/publication coherence remain separate gates. See the current scoped evidence (private November 30 verification record `resumed-recovery-apply-state-2026-11-30.json`, retained separately from the source checkout). Earlier paragraphs describing apply/revocation as unimplemented describe the preceding private checkpoint.


#### Private operator workflow successor (November 30)

The later isolated successor now includes explicit preview/authorize/apply/revoke operations in `cfb:final-start-recovery`, qualified with47 SQLite and47 MySQL contract cases. See the [private-candidate operator guide](cfb-final-start-recovery.md) for exact file/hash/expectation requirements and retained expiry. The earlier three actor races were extended to nine overlapping native cases covering raw Event/Game/Team source SQL writers in both orders. This does not establish end-to-end apply/rebuild/metrics/publication coherence, populated upgrades or deployment. Earlier statements that no operator command exists describe the preceding checkpoint.

## Existing 1.11.0 release compatibility

The approved 1.11.0 rules release predates `inputs.elo_integrity`. Schedule and
scoreboard producers retain the legacy write fence for that exact release shape:
its frozen configuration hash must match, it must have no Elo-integrity policy or
prospective execution binding, and no prospective cutover may have started.
This compatibility does not assign a newer Elo profile, approve a release, or
relax snapshot input-policy checks. Unknown versions and conflicting policies
remain blocked.

During recovery, inspect both scheduler dispatch heartbeats and actual queued-job
outcomes. A successful `espn:sync-cfb-games-scoreboard` dispatch does not establish
that its `FetchGamesFromScoreboard` job imported games. Confirm the target date
range exists in `cfb_games` before diagnosing prediction coverage. Recover only
the affected future slate and retain failures and immutable forecast history.

### Bowl and College Football Playoff schedule discovery

Daily current-week sync discovers every remaining date through January 31 during
November–January, bounded to 92 date jobs. January belongs to the preceding
football season. Outside that period it retains an eight-day rolling discovery
window. Forecast refreshes remain on their existing eight-day horizon. Discovery
does not need existing local postseason weeks. Future-date discovery jobs skip
unrelated live recovery and treat provider failure separately from an empty
scoreboard; today's live recovery is unchanged. Unresolved or unmapped playoff
slots are deferred and logged, so they cannot fail a date's scan or create
invented opponents; the next daily scan revisits them. For an explicitly authorized initial postseason
recovery, run `espn:sync-cfb-games-scoreboard --from-date=YYYY-MM-DD --to-date=YYYY-MM-DD`
with the reviewed bounded dates, then verify actual worker imports and stored
`season_type`/`postseason_round` values. Announced games with unresolved teams
cannot have matchup predictions yet; repeat discovery admits them once mapped.

### Core result forecasts for the existing pre-integrity release

The exact approved 1.11.0 configuration already enables the independent
completed-results model. With no Elo-integrity policy or promoted scoring
artifact, it can publish that baseline through a separate result-only capture.
This capture retains current release ownership, the complete Game/Team source
fence, verified future kickoff, event identity, source-availability cutoff and
usable connected result evidence. It never reads or repairs old Elo history,
uses team-metric ratings, or changes a release approval. Missing result evidence
still blocks publication. Newer releases keep their existing Elo capture checks.

These snapshots explicitly exclude personnel and play-derived adjustments and
always carry `core_forecast_only`; betting qualification remains held and the
result-model probabilities remain uncalibrated. The pipeline refreshes verified
pregame metadata then generates this existing result baseline without requiring
FPI, Elo rebuilding, or unrelated metric refreshes. Resume inputs include the
completed-result source fingerprint. Full Elo-model recovery remains separate.

A selected unpromoted scoring challenger does not block this baseline. Its
registry state is checked and locked during result capture; shadow weights are
not loaded or applied. An actually promoted, forecast-authorized challenger
continues to block result-only recovery rather than being silently replaced.


### Missing and stale forecast alerts

`cfb:check-forecast-coverage --season=2026 --days-forward=8 --max-age-hours=6`
checks stored upcoming matchups without provider acquisition or forecast writes;
it records a health finding. Add `--notify` to queue mail to existing admin users.
The season-gated scheduler runs this at `:20` hourly with notification enabled.
The normal canonical reader must expose a forecast with spread/total markets,
recent generation/capture, verified pregame safety and an exact current kickoff
cutoff. Known past kickoffs are excluded rather than backfilled. Unknown kickoff
facts are actionable. Betting holds on core forecasts do not create false outage
alerts, and no approval or calibration status changes.

Identical incidents are suppressed for six hours; new issues alert immediately,
and recovery resets the incident. The JSON output distinguishes queued,
deduplicated and missing-recipient states. Verify admin recipients, mail transport
and the default worker before claiming email delivery. A successful check covers
stored matchups only; it is not proof that the provider published every future slot.

## Play observation and guarded application

CFB details ingestion retains a play observation after recording the current
boxscore source and before attempting guarded player/team replacement. One
provider capture is validated, archived and assessed through the existing source
recorder; that observation does not accept a source or replace business plays.
A player replacement refusal can therefore leave current play evidence available
for review while preserving the previous play projection and its EPA fields.
Current readiness still rejects an accepted source from a different game context.

The in-memory `CfbPlayObservation` binds the original event/team identities,
game context, configured connection, raw source/check, immutable observed receipt
and global latest observed plays head across validator families. Delayed
application locks the game and refuses changed context, bindings, check projection
or observed head. It never re-records an old capture as a new observation.
Application retains whole-payload parsing, team ownership, completeness,
score/ledger validation and atomic replacement/acceptance checks. A changed
assessment requires a later genuine observation; it is not silently promoted.
The standalone plays action still observes then applies once and returns zero
for incomplete payloads.

A play acquisition failure is deferred until boxscore processing has had its
normal opportunity to run. If player/team admission also fails, its original
refusal remains the primary failure. Otherwise acquisition failure produces a
fixed failure after boxscore processing, rather than claiming complete details.
There is no automatic retry, source timing renewal, identity adjudication or
provider-budget increase in this separation. Retained provider play clocks and
credit attributions remain source observations even when an official gamebook
disagrees; observation is not authority to repair them.

Provider acquisition and new archive creation occur before the capture-binding
transaction. The existing guarded validator can still read a bounded,
hash-verified accepted boxscore scoring ledger while applying under the game
lock; this refactor does not redesign that inherited validation boundary. If a
play capture needs a boxscore that this same details attempt only later accepts,
that capture remains partial and unaccepted. A later genuine observation may
qualify against the accepted ledger; the earlier capture is never promoted or
re-recorded merely to complete the attempt.

## Detail sweep selection

The CFB-only details sweep checks current authoritative boxscore and play
readiness when all stored cohorts already exist. An accepted live-context check
or an older accepted source cannot hide a final game whose current observed head
is incomplete. The existing recent-final correction and missing-cohort paths
remain eligible. Selection uses the readiness reader's existing receipt,
context, official-proof and ledger-dependency rules; it grants no admission and
does not repair, accept or publish a source.

Candidate games retain the command's existing date bounds and non-null event
requirement. They are read in pages of100 with stable game-date/ID order;
`--latest` reverses that order. A positive `--limit` is applied after pending
qualification, and scanning stops when that same dispatch budget is filled.
`--limit=0` retains explicitly unlimited selection, including its selected-list
memory cost. There is no new scan ceiling, broader date range, automatic resync,
provider request or change to explicit event/`--refresh-existing` behavior.
Existing proof/validation internals, including inherited guarded hash-verified
archive reads during ingestion, remain unchanged. A selected game is still
subject to the action's full guards when its job runs.

### Postseason core forecasts

For season type 3, the compatible core capture prefers the approved
`fpi_points` baseline when both teams have fresh calendar-week FPI rows
at capture and meet the release sample minimum. ESPN postseason week 1 is
a round number. Use the season calendar (capped at 15) for FPI imports and
lookups. Scoring averages and records come from the frozen completed results
for the current season. The capture stores the results hash and both FPI
observations. Missing, stale, future or one-sided ratings retain the independent
baseline. The same kickoff, release, challenger and betting holds apply.
This path does not admit stored Elo, power ratings or personnel adjustments.
Verify the published snapshot and spread baseline after a scoped rerun.
