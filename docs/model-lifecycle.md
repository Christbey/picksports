# Trusted Model Lifecycle

This workflow keeps model research, promotion, betting decisions, and public
recommendations separate. A trained artifact cannot affect a public prediction
unless it has passed chronological evaluation and has been explicitly promoted.

## Provenance Contract

Every training row must have:

- a final game and stable target hash
- a prediction feature snapshot
- a model run with configuration and code hashes
- `features_available_at <= game_start_at`
- either observed pregame timing or verified historical reconstruction
- a binary result for win-probability calibration

Every registered model has:

- a training run UUID
- configuration, code, and dataset hashes
- an immutable artifact path and SHA-256 hash
- an evaluation report path and SHA-256 hash
- an explicit challenger, eligible, promoted, retired, or invalidated status

Use `sports:report-model-lineage {artifact}` to print the full chain.
Admins can review the same lineage and live feedback at
`/admin/nfl-model-monitoring` and `/admin/mlb-model-monitoring`.

## Immutable Data And Deployment Manifests

Raw provider inputs and derived datasets live in private object storage. A
provider source-file record identifies the provider and dataset, content hash,
byte size, content type, compression, and immutable object key. Its import
manifest records timing, options, status, imported/skipped/error row counts,
and the source-file hash. Importing the same content again reuses the archived
source object instead of silently replacing it.

Large historical play partitions can be archived without loading the full
result into memory:

```bash
php artisan ml:export-historical-plays mlb 2025
php artisan ml:export-historical-plays nfl 2025 --format=jsonl --disk=ml-s3
php artisan ml:export-historical-plays nba 2025 --format=parquet
```

JSONL is the portable default. Parquet is produced only by a configured Python
runtime with PyArrow; requesting it without that dependency fails rather than
writing JSON data with a `.parquet` suffix. Each export manifest captures the
sport/season partition, actual encoding, row count, schema and schema hash,
data and manifest SHA-256 hashes, source table and maximum included source ID,
and private object URI. Object keys are content addressed. Repeated exports are
idempotent, and a hash mismatch is treated as immutable-object corruption.
Export never deletes or mutates source MySQL rows.

### Historical play coverage versus current integrity — November 28 private source clarification

The finalized-data completeness check may count an MLB game's archived plays from the immutable SQL export record's writer-attested `verified_game_play_counts`, aggregate agreement with its recorded row count, and current object/sidecar existence plus matching object byte size. Those counts describe the rows observed by the export writer. The writer verifies data and manifest hashes when storing or reusing its content-addressed objects; the routine completeness reader does not stream/hash the current Parquet body or read/hash the sidecar on every health check.

This is historical export coverage with a current existence/size check, not a fresh current-byte integrity, restore, or replay-readiness certificate. Same-size object corruption or sidecar changes can remain invisible to this narrow reader. Separate authorized readback/checksum and restore acceptance remains an open operational gate; the routine report must not be cited as having performed it. No automatic source-row deletion, integrity scan, re-export, provider call or model operation was added by this clarification.


Derived feature datasets should add a feature manifest containing feature
names, types, nullability, timing semantics, availability cutoff, and the code
and configuration hashes. Every snapshot and trained artifact must reference
that exact feature-manifest hash. Artifact inventories similarly record the
model run, dataset and feature hashes plus every file's path, content type,
size, and SHA-256 hash.

Evaluation manifests use chronological windows and preserve train/test start
and end timestamps, row and game counts, metrics, and baseline deltas. A
deployment record separately identifies the artifact, environment and cohort,
activation and retirement timestamps, actor and reason, rollout or shadow
configuration, and rollback target. Model promotion is an eligibility decision;
it is not public recommendation publication.

## NBA Workflow

```bash
php artisan sports:backfill-snapshot-provenance --sport=nba
php artisan nba:report-training-readiness --minimum-rows=100
php artisan nba:export-training-data --path=storage/app/ml/nba_trusted_training_data.csv
php artisan nba:split-snapshot-dataset \
  --input=storage/app/ml/nba_trusted_training_data.csv \
  --output-dir=storage/app/ml/nba-trusted-splits
php artisan nba:train-win-probability-calibration-model \
  --input-dir=storage/app/ml/nba-trusted-splits
php artisan nba:evaluate-win-probability-calibration-rolling \
  --input=storage/app/ml/nba_trusted_training_data.csv \
  --artifact-id=<artifact-uuid> \
  --min-train-size=90 \
  --test-window-size=30 \
  --step-size=30
php artisan sports:evaluate-model-promotion <artifact-uuid>
```

The final promotion command is an evaluation only. Add `--promote` only after
reviewing the report. A promoted calibration artifact changes live output only
when `NBA_WIN_PROBABILITY_CALIBRATION_ENABLED` and
`NBA_WIN_PROBABILITY_CALIBRATION_APPLY_TO_LIVE_OUTPUT` are both enabled.

Without promotion, the artifact remains a shadow challenger. Baseline and
challenger probabilities are stored side by side.

## NFL Workflow

Historical profiles are resumable and distinguished in snapshot lineage:

The NFL and WNBA historical prediction commands reject `--regrade` before generation or database work. Clearing grades would discard correction provenance. Use `sports:repair-legacy-prediction-grades <sport> --game=<reviewed-id>` for a local dry-run selection, then the same explicit scope with `--apply` for audited repair (maximum 100 game IDs). This repair does not regenerate forecasts or call providers. Review reconstruction scope separately from grade repair; the examples below generate historical predictions and snapshots.

```bash
php artisan nfl:backfill-historical-predictions \
  --from-season=2009 \
  --to-season=2025 \
  --season-type=2 \
  --profile=elo-only \
  --only-missing-profile

php artisan nfl:backfill-historical-predictions \
  --from-season=2009 \
  --to-season=2025 \
  --season-type=2 \
  --profile=full-historical \
  --only-missing-profile

php artisan nfl:export-training-data \
  --profile=elo-only \
  --path=storage/app/ml/nfl_elo_only_training_data.csv

php artisan nfl:export-training-data \
  --profile=full-historical \
  --from-season=2017 \
  --to-season=2025 \
  --feature-version=nfl-pregame-ml-v3 \
  --path=storage/app/ml/nfl_full_historical_training_data_v3.csv

php artisan nfl:compare-historical-profiles

php artisan nfl:register-historical-profile-artifact

php artisan sports:evaluate-model-promotion <profile-artifact-uuid> \
  --report=storage/app/ml/reports/nfl_historical_profile_comparison.json \
  --promote

php artisan nfl:split-snapshot-dataset \
  --input=storage/app/ml/nfl_full_historical_training_data.csv \
  --output-dir=storage/app/ml/nfl-full-historical-splits

php artisan nfl:train-win-probability-calibration-model \
  --input-dir=storage/app/ml/nfl-full-historical-splits

php artisan nfl:evaluate-win-probability-calibration-rolling \
  --input=storage/app/ml/nfl_full_historical_training_data.csv \
  --artifact-id=<artifact-uuid> \
  --min-train-size=1000

php artisan sports:evaluate-model-promotion <artifact-uuid>
```

The real tabular training and DigitalOcean runtime are documented in
`docs/nfl-ml-digitalocean.md`. A completed Python run is registered as one
immutable bundle:

```bash
php artisan nfl:register-tabular-model-run /artifacts/<model-run-id> \
  --dataset=storage/app/ml/nfl_full_historical_training_data.csv
```

NFL rolling evaluation uses complete held-out seasons by default. The optional
`--row-windows` flag restores fixed-size expanding windows for research.

NFL tabular report window wins require both positive Brier and log-loss improvements, matching the PHP promotion evaluator. Brier-only wins remain separately labeled diagnostics and do not count toward the joint-metric win-rate gate. Existing stored reports retain their original contents.

The registered full-history profile always runs as a shadow challenger for
future games. Promotion makes its outputs eligible for tracking decisions but
does not replace the public NFL prediction. Each pregame snapshot stores both
sets of spread, total, and win-probability outputs with `active_source` fixed to
`baseline`.

```bash
php artisan nfl:generate-predictions \
  --season=2026 \
  --from-date=2026-08-06 \
  --to-date=2026-08-06
php artisan sports:record-shadow-bet-decisions \
  --sport=nfl \
  --artifact=<profile-artifact-uuid>
php artisan sports:settle-bet-decisions --sport=nfl
php artisan sports:report-model-feedback <profile-artifact-uuid>
```

## MLB Workflow

MLB uses game-week chronological windows so the current season can supply
training and live-shadow evidence without waiting for several complete seasons.

```bash
php artisan sports:backfill-market-quotes --sport=mlb --season=2026 --dry-run
php artisan sports:backfill-market-quotes --sport=mlb --season=2026
php artisan mlb:backfill-historical-predictions \
  --season=2025 \
  --profile=trusted-core-v1 \
  --only-missing-profile
php artisan mlb:export-training-data \
  --season=2025 \
  --season=2026 \
  --path=storage/app/ml/mlb_trusted_training_data.csv

cd ml/mlb
python3.11 -m venv .venv
source .venv/bin/activate
pip install --requirement requirements.lock.txt
pip install --no-deps --editable .
picksports-mlb-ml validate \
  --input ../../storage/app/ml/mlb_trusted_training_data.csv
picksports-mlb-ml evaluate-rolling \
  --input ../../storage/app/ml/mlb_trusted_training_data.csv \
  --output ../../storage/app/ml/mlb_rolling_evaluation.json
picksports-mlb-ml train \
  --input ../../storage/app/ml/mlb_trusted_training_data.csv \
  --output-dir /artifacts
```

Register the completed immutable run, then leave it in private shadow mode:

```bash
php artisan mlb:register-tabular-model-run /artifacts/<model-run-id> \
  --dataset=storage/app/ml/mlb_trusted_training_data.csv
php artisan mlb:run-tabular-shadow --artifact=<artifact-uuid>
php artisan sports:evaluate-model-promotion <artifact-uuid>
```

`MLB_ML_SHADOW_ENABLED=true` enables scheduled inference. Leave
`MLB_ML_SHADOW_ARTIFACT_ID` empty when `MLB_ML_SHADOW_AUTO_SELECT=true` so the
database-backed shadow cohort can advance automatically. The initial pass runs
after the morning baseline.
Additional passes run after each in-season odds cycle so the model probability,
exact market line, quote, and decision share a reproducible pregame horizon.
All resulting decisions remain private and tracking-only.

### MLB F3/F5 workflow

F3 and F5 use official inning line scores and separate three-class models for
away win, tie, and home win. The period artifact is deliberately independent
from the full-game artifact:

```bash
php artisan mlb:backfill-period-history --from-season=2021 --to-season=2025
# New period registration training is unavailable; no weekly training job is scheduled.
php artisan mlb:run-period-shadow
php artisan mlb:report-period-model-performance
```

The manual `mlb:train-period-models` default reports the unsupported registration
capability before scanning sources or launching Python. `--no-register` retains
its existing research-only source checks; current reconstructed historical rows
still fail those checks. Neither retrospective export nor a worker declaration
supplies the missing period training-source proof. Retained artifact reads and
period inference remain available subject to their existing admission checks.

The decision layer compares conditional home/away probabilities with the
captured two-way quote, but calculates expected value from absolute win and
loss probabilities so the modeled tie remains a push. Period artifacts have
no promoted markets at registration. Promotion requires stable chronological
windows plus enough settled live quote decisions with positive ROI and CLV.

## Weekly MLB And NFL Automation

The in-season scheduler runs the complete challenger lifecycle:

- MLB: Monday at `06:40` Central Time
- NFL: Tuesday at `12:40` Central Time, after Monday games and readiness jobs

The scheduled command uses the sport's configured ML Python binary. The
actual hosting/runtime identity must be verified for the selected deployment. Training is isolated in a child process
with a bounded timeout and thread count; it never receives database
credentials because the Python package reads only the immutable export.

The coordinator delegates Python execution and initial manifest lineage checks to
`App\Services\ML\LocalTrainingExecutor`. The executor receives the existing
training options and dataset identity, preserves the subprocess timeout and CPU
limits, and returns the verified run directory. Dataset preparation, cycle status,
registration, promotion evaluation, and cleanup remain owned by the coordinator.
Local execution remains the default. Optional remote transfer is disabled by
default; see [remote model training](operations/remote-model-training.md) for
worker credentials, private inputs/uploads, client operation and deployment gates.

Prepared cycles now retain their dataset path/hash, training fingerprint, and
resolved training specification. `model_training_attempts` records each attempt's
owner token, separate Python run UUID, attempt number, fixed lease, terminal
status, and completion receipt. The default limit is three attempts per cycle
(`ML_TRAINING_MAXIMUM_ATTEMPTS`). The lease is the configured Python timeout plus
600 seconds for registration; no automatic retry loop or lease renewal is added.

Recovery is explicit:

```bash
php artisan sports:train-weekly-model-challenger nfl --resume=<cycle-uuid>
```

Resume reuses the prepared dataset and settings, verifies the dataset and
code/schema fingerprint, and skips prior-challenger promotion and reconstruction.
It refuses active owners, changed inputs, exhausted cycles, and legacy cycles
without a frozen preparation. A crashed owner becomes abandoned after its lease
expires; each new attempt trains into a separate run directory. A successful
cycle returns its stored receipt on resume, even after local cleanup.

Completion locks the cycle and latest attempt, rejects expired or superseded
owners, and commits registration, offline evaluation, shadow selection, cycle
completion, and the attempt receipt in one database transaction. Identical
completion hashes return the receipt without repeating registration; conflicting
hashes are rejected. Failures from stale owners cannot overwrite a newer cycle.
The completion hash covers all returned run files. Existing bundle validation
still verifies artifact contents and lineage before registration.

Python execution occurs outside database locks. Completion includes the existing
storage writes while holding the cycle lock; storage is not transactional, so a
process crash may leave private unreferenced objects. Database registration rolls
back and a recovered attempt uses a fresh Python run UUID. Cleanup after a
committed receipt is best effort; unfinished cycle directories are excluded from
age-based pruning to retain recovery inputs. Operators must review disk usage
and terminal failures; this change adds no background recovery monitor.

The additive `2026_11_26_010000_create_model_training_attempts.php` migration must
precede new training code in any future deployment. Drain old training processes
before switching code: old binaries do not enforce attempt ownership. Rollback
retains the attempt table and audit history. Local SQLite tests exercise recovery
and receipt semantics; they do not establish MySQL multi-process concurrency or
Mac performance. No production migration or activation is implied.

Each `sports:train-weekly-model-challenger` cycle:

1. settles the prior active challenger's promotion evaluation;
2. reconstructs missing trusted current-season NFL rows when applicable;
3. exports to a new atomic dataset and fails when no rows qualify;
4. hashes the dataset, schema, package source, and training configuration;
5. skips an exact duplicate fingerprint;
6. trains with bounded CPU threads and a four-hour timeout;
7. verifies the returned run ID, artifact type, and dataset hash;
8. registers the immutable artifact, dataset, and evaluation report;
9. evaluates the new artifact without bypassing any promotion gate; and
10. assigns an offline-eligible challenger to the private shadow cohort.

The Python training stage keeps chronological evaluation untouched, then
performs a separate deployment refit through the latest settled training row.
This allows the deployed challenger to learn from the current season without
leaking those rows into its reported held-out metrics.

Every automation cycle is recorded as a `weekly_training_cycle` model run with
its current stage, dataset hash, fingerprint, artifact ID, timestamps, and
terminal status. Failed cycles retain a private `failure.json` in
`storage/app/ml/automated-training/<sport>/<cycle-id>`.

`MLB_ML_AUTO_PROMOTE_ENABLED` and `NFL_ML_AUTO_PROMOTE_ENABLED` control whether
the previously selected challenger may be promoted after every offline and live
gate passes. Promotion still cannot publish a pick directly: model outputs flow
through private `bet_decisions`, price, edge, uncertainty, risk, and bankroll
rules. Set either flag to `false` to keep automated training and shadowing while
requiring manual promotion.

Use these commands for an immediate run or a safe test:

```bash
php artisan sports:train-weekly-model-challenger mlb
php artisan sports:train-weekly-model-challenger nfl
php artisan sports:train-weekly-model-challenger nfl --no-promote --retain-workdir
```

## Promotion Policy

The default policy requires:

- at least three chronological windows
- the challenger to beat baseline in at least 60% of windows
- a positive average primary-metric improvement
- a positive average log-loss improvement for win probability
- no held-out window to exceed the configured regression ceiling
- market-specific eligibility for win probability, spread, and total
- at least 25 live pregame-safe observations and 10 settled shadow decisions
  before actual promotion

Live requirements count distinct games per artifact and market. Repeated
pregame snapshots for one matchup cannot inflate promotion evidence.

All normalized reports use `baseline - challenger`, so a positive delta means
the challenger is better. Legacy Laravel reports are converted at the boundary.

`sports:evaluate-model-promotion` marks a passing artifact
`promotion_eligible`; only an explicit `--promote` evaluation makes it eligible
for decision-time use. The weekly coordinator may issue that explicit
evaluation for the selected challenger when the sport's auto-promotion flag is
enabled. Whether a promoted artifact can change a live public output remains
controlled separately, and MLB/NFL automated outputs stay private.

## Decisions And Settlement

Shadow outputs flow into immutable, tracking-only decisions:

```bash
php artisan sports:record-shadow-bet-decisions --sport=nba
php artisan sports:settle-bet-decisions --sport=nba
php artisan sports:record-shadow-bet-decisions --sport=nfl
php artisan sports:settle-bet-decisions --sport=nfl
php artisan sports:record-shadow-bet-decisions --sport=mlb
php artisan sports:settle-bet-decisions --sport=mlb
php artisan sports:report-model-feedback <artifact-uuid>
php artisan nfl:materialize-signal-observations --season=2026
php artisan nfl:grade-signal-observations --season=2026
php artisan nfl:report-signal-grades --from-season=2021 --to-season=2026
```

NFL signal grading is incremental and bounded. The scheduled command selects
only finalized observations with missing outcome grades, an NFL result change,
or a new/changed settlement. Updating live odds on `nfl_games` does not make a
historical grade stale. Defaults are 250 rows per database batch and 1,000
observations per run; the hard ceiling is 5,000. Use `--refresh` only for an
intentional, bounded rebuild, for example:

```bash
php artisan nfl:grade-signal-observations --season=2026 --limit=1000 --batch-size=250
php artisan nfl:grade-signal-observations --season=2026 --refresh --limit=1000
```

If the command reports pending work remains, let the next scheduled run drain
it or repeat the same bounded command. Do not use an unbounded full-season
refresh in Laravel Cloud.

A tracking bet requires that promotion was already active at decision time, the
feature snapshot was pregame safe, the quote existed at decision time, and edge
met the configured threshold. Historical promotion cannot create a
retrospective bet.

Decisions are never public. Settlements retain actual profit, counterfactual
shadow profit, closing-line value, calibration error, and no-bet reasons. NBA
and NFL decision and settlement jobs run after their scheduled prediction and
grading stages.

### NFL canonical operations

Use [NFL canonical operations](operations/nfl-canonical-operations.md) for
current readiness and recovery procedures. The former Week 1/Week 2 Cloud
incident report and its release-specific activation commands have been retired.
Confirm the active release, configuration, and model comparison before changing
reader or writer gates; readiness is not model validation or permission to
promote. Never backdate a release or create a pregame forecast after kickoff.

Canonical NFL input snapshots freeze the selected pregame quotes and canonical
evaluation grades ATS/total comparisons from those immutable inputs. Mutable
`nfl_games.odds_data` is only the current market container and must not be used
to reconstruct a historical line. A canonical NFL market input is available
only when the provider `last_update` timestamp is within
`NFL_PREGAME_MARKET_MAXIMUM_QUOTE_AGE_MINUTES` and the same captured market has
complete, priced home/away spread and over/under total pairs. That provider
timestamp is persisted in each quote's metadata and is preferred for freshness;
when the feed omits it, the persisted ingestion `captured_at` is the
authoritative conservative observation proxy. The readiness report applies the
same freshness and pair-coverage contract to every upcoming
regular-season or postseason slate game as of that immutable canonical snapshot's capture
time; a valid frozen input does not become invalid merely because wall-clock
time later exceeds the quote-age window. Separately, readiness rejects canonical forecasts older than the configured six-hour forecast limit.
Successful fresh fetches of unchanged NFL markets periodically create a new
immutable observation without replacing the older entry record.

NFL release `1.2.0` (`nfl-pregame-v3`) freezes the existing deterministic
recommendation calculation into `recommendation_context` on the canonical
input snapshot. The calculation runs without publishing a mutable legacy row
or feature snapshot. It retains existing historical calibration evidence and
current-pregame rules. True EPA remains recommendation evidence; it is not
newly applied to the separate canonical primary forecast or labeled calibrated.

Readiness reads true-EPA and recommendation dispositions from that immutable
context and native decisions tied to the exact prediction, calculation run and
input snapshot. Every slate game must have either `true_epa.applied` or an
explicit `analysis_layer.eligibility.status=hold` with `missing_true_epa`.
An explicit hold is auditable but blocks cutover; quarantine, missing context,
missing dispositions, stale forecasts and unreleased candidates also remain
blocking. Legacy records and colliding IDs cannot supply missing native evidence.

The ordered production chain runs canonical generation/readiness followed by
bounded research assessment/readiness using stored markets. The true-EPA
preflight runs before native input capture. Registry predict/full generation
uses the same command; neither active path invokes legacy generation. Unchanged
fresh inputs can reuse immutable revisions. Research baselines use frozen native
recommendation evidence when the canonical pipeline is enabled and retain the
original missing-baseline hold when that evidence is unavailable.

The pipeline runs at 10:20, 12:20, 16:20 and 20:20, plus hourly at :20 from
06:00–23:00 when kickoff is within 24 hours. Odds refresh is separate at :10
of 06:00, 10:00, 14:00, 18:00 and 22:00. Weather refreshes remain separate.
Stages stay in the scheduler process; a generation/readiness hold does not
suppress the bounded later steps, but the overall pipeline still fails. The
independent 10:50 sentinel remains enabled even when canonical writes are
disabled and shares the pipeline overlap mutex. Existing signal-grading cadence
and provider refresh ownership remain unchanged.

Native generation records a disposition for each market: `model_no_bet` when
analysis and a real paired quote are available but no official candidate exists,
otherwise `model_hold` with evidence gaps. Both have `is_bet=false`. Complete
no-bet observations retain counterfactual W-L semantics; held observations stay
excluded from settlement. Native decisions store run/input-snapshot lineage
without populating the legacy feature-snapshot foreign key. Explicit historical
and legacy commands retain their original identities and recorders.

Immediately after generation, an eligible
`official_candidate` with an exact, already-observed pregame quote creates at
most one private tracking decision per prediction and market. AI availability
is not a prerequisite. The quote must still be within the configured maximum
age and have a same-book, two-sided counterpart for the selected market. These
decisions set `is_bet=true` for W-L and
model-profit tracking but retain `is_tracking_only=true`, `is_public=false`,
and `explanation.execution_status=not_recorded`; they are not evidence that a
sportsbook wager was executed. Settlement metadata reports those concepts
separately as `tracked_bet` and `actual_bet_placed`. NFL signal reports show
tracked model selections as W-L-P plus model ROI, even when no wager was
executed; `actual_settlement_sample` and `actual_roi` remain separate JSON
fields and only include non-tracking wagers.

After scores are final, let the scheduler settle and grade incrementally or run
the bounded sequence manually:

```bash
php artisan sports:settle-bet-decisions --sport=nfl
php artisan nfl:materialize-signal-observations --season=2026
php artisan nfl:grade-signal-observations --season=2026 --limit=1000 --batch-size=250
php artisan nfl:report-signal-grades --season=2026 --json
```

## Research and promotion state

Inspect the selected artifact and its retained evaluation/observation records on the approved target. Historical research packets and artifact identities are retained privately. No stored result in documentation establishes current promotion, prospective evidence or betting approval.

## Native output admission and publication ordering

Native prediction market outputs reject non-finite numeric values at construction. Nullable values retain their unavailable meaning; probability and confidence range checks still apply.

A draft cannot be published after a higher revision of the same event and phase has already been published, including when that higher revision was subsequently withdrawn. Generate a new revision to replace a withdrawn forecast; publishing an older draft must not roll the selected forecast backward. Calling publication for the already-published revision remains idempotent. These source-level safeguards do not replace MySQL concurrency verification.

Canonical team-game evaluation accepts the shared ESPN final-status contract (`STATUS_FINAL` and `STATUS_FULL_TIME`). Complete scores, a final clock and the existing minimum elapsed-time gate remain required. Finalization rediscovery and canonical evaluation use the same status list.

## Native calculation attempt recovery

The run's idempotency key and one-prediction-per-run constraint remain stable. `calculation_run_attempts` records each owned execution separately, including failures and abandoned leases. The recovery policy in `config/prediction_lifecycle.php` defaults to three attempts, a 300-second lease and a 60-second failed-attempt cooldown. A later invocation may retry after cooldown or reclaim an expired lease; active owners and attempts beyond the cap are refused. There is no internal retry loop or lease renewal.

Claims, output persistence and failure recording lock event → run → attempt. Results require the exact latest owner token and an unexpired lease; a late worker cannot overwrite a recovered attempt. Terminal attempt receipts are retained. Existing successful runs remain reusable after kickoff, but new pregame work and results require a current future event start. `effectiveAt` selects the release window and does not grant a historical execution bypass. Frozen snapshot evidence cutoffs retain their distinct input-timing meaning.

Publication now locks the same canonical event before candidate/current prediction rows, keeping generation and publication serialization consistent. It retains monotonic publication admission and rejects an older draft after a newer revision has been published.

Before deploying recovery, apply the additive attempt migration and drain/recycle old application/queue/scheduler processes: old binaries do not enforce attempt fencing. Keep the table/audit during rollback and quiesce active work before changing binaries. Unaudited legacy running recovery is disabled by default with `PREDICTION_LIFECYCLE_ALLOW_LEGACY_RUNNING_RECOVERY=false`; enable it only after the old worker drain is verified. Missing timestamps on legacy running rows require reviewed repair rather than automatic reclamation. See [recovery implementation and verification gates](contracts/calculation-recovery.md) for imported legacy receipts, retry bounds, actual MySQL race tests and remaining release gates.

Publication monotonic admission and revision allocation use locking/current reads. Under MySQL REPEATABLE READ, an ordinary lookup can establish a snapshot before waiting for the event lock; a later ordinary existence check could miss a publication committed while it waited. The publisher uses the locked event for kickoff checks and a current locking read for newer published revisions.

## Durable publication effects

Publication writes unique `prediction_publication_effects` receipts inside its transaction, alongside the selected forecast. Cache invalidation is always admitted; analysis and canonical narrative admission freeze the existing sport, trigger and enabled-feature gates. Re-publishing wakes existing receipts and never creates retroactive work that was disabled at admission. Existing published history is not automatically backfilled.

The after-commit callback is only a prompt wake-up. `sports:reconcile-publication-effects --limit=100` runs every minute to recover missing callbacks, failed dispatch and expired owners. Each claim has an expiring owner token and a bounded attempt count; late workers cannot update newer receipts. Defaults are8 attempts,300-second lease and60-second initial retry with capped exponential backoff. An expired final queued/running attempt becomes terminal `exhausted`; operators must review the retained reason and receipt. Disabled, superseded or release-invalidated provider work is cancelled; analysis additionally rechecks the pregame deadline and supported game status. Release eligibility is checked under a release-first share lock at handler admission and again after running-state callbacks; cache invalidation remains eligible. Later invalidation does not interrupt an already-admitted handler. Handlers execute outside database transactions and keep existing review/research budget and admission controls.

Cache work runs immediately through the durable ownership path. Other effects use the supported default queue through a90-second wrapper with one broker attempt; database receipts own retries. Delivery is at least once: process death after a handler effect but before receipt completion may repeat that handler. A completed receipt means the handler returned, not a provider approval or exactly-once external call. Queue/scheduler liveness and exhausted-receipt monitoring remain release gates.

Apply additive migration `2026_11_25_030000_create_prediction_publication_effects.php` before new publisher/worker code, and drain old callback-only workers during coordinated rollout. Rollback retains the table and receipts; destructive down migration is refused, and repair must proceed forward. This is the fourth local pending migration against the observed356-row production ledger (360 source migrations). The earlier real Cloud clone drill applied only the preceding three to359; it does not prove this later migration or full application recovery. No live code/schema/feature activation followed from these local changes. See [implementation, regression evidence and limits](contracts/publication-effects.md).


## November 27 private candidate: current write and live-data boundaries

### MLB shadow artifact selection

`ShadowArtifactSelector` routes persisted MLB identities through the qualified tabular selection coordinator. Activation and deactivation update selection metadata. They require a standalone supported primary MySQL connection, current protected training/source evidence and a matching artifact owner. The coordinator locks source rows, the complete MLB artifact range, bounded current cohort state and predetermined target records before committing selection changes. Its metadata is detached from caller references; failed or cancelled saves roll back the transaction.

Database sport/family/status comparisons use the same SQL predicates as the readers, including the configured collation. Malformed or stale caller identity cannot select an unrelated cohort. A qualified replacement retires matching active peers; protected training-run bytes remain unchanged. Unsupported databases, period artifacts, stale source/owner/status or unqualified records refuse before selection changes. Investigate the current source and registration receipts rather than adding markers or changing scientific approval to force qualification. Period provenance, promotion, report attachment, archive and final inference-output transactions have separate acceptance gates.

The final selector scope passed eight native MySQL tests / 172 assertions and thirteen portable tests / 42 assertions on their recorded source. The native fixture used an opaque synthetic bundle for registration, without fitting or loading a model. This establishes selection consistency, not predictive quality or deployed-worker acceptance.

### MLB period captures

Owned canonical period snapshots reject ordinary, quiet, numeric and delete instance changes using current bounded source classification. Legacy descriptive rows remain mutable, while existing rows cannot acquire canonical identity through an instance update. The guard selects only ID and at most sixteen classification bytes, excluding the captured feature body. New inserts and trusted bulk SQL remain separate boundaries; a canonical marker alone does not establish protected training provenance. Reconstructed historical period training remains refused. Scoped SQLite verification passed twelve tests / 94 assertions; native MySQL verification separately passed three tests / 86 assertions.

### Nullable basketball live totals and display

The shared WNBA/WCBB live action retains a missing baseline total as null in newly computed projections and snapshots. Known totals, genuine zero, spread and win-probability calculations retain their existing mathematics. The reviewed card adapters preserve missing priors as null, show unavailable markets explicitly and label retained pregame values when a live value is unavailable. Existing card live-probability gates remain unchanged. Historical snapshots are retained.

These PHP and UI changes have separate 42-test / 168-assertion and 606-test frontend evidence, plus fresh quality/main/SSR build receipts. WCBB period-format qualification and other adapters remain separate review questions. All work in this section follows the second frozen full checkpoint and requires subsequent combined-source verification; this section records a private candidate, not a deployment.


## Calculation release transition acknowledgements

Approval, retirement and invalidation bind the actual locked release row on the supplied connection and literal table/key context. Hydration callbacks cannot replace that definition before validation. The manager freezes the complete intended release postimage, requires a successful save, prepares existing reload/relation callbacks, then checks the actual row on the captured raw PDO without further query/model events. Only the framework-owned `updated_at` field is excluded from the postimage comparison. A cancelled save, changed requested state or replaced definition refuses the transition and rolls back its owned frame. A leaked callback savepoint is unwound to the manager’s entry depth, preserving a legitimate caller transaction and its unrelated rows. Feature-schema and dataset lookups retain the supplied connection. Approval criteria, model arithmetic and historical definitions are unchanged.

Historical checkpoint: the post-ninth private repair passed 33 portable tests/187 assertions at 128 MiB and the same new feature file after-only on MySQL 8.4.6 (8 tests/17 assertions, 382 migration rows/269 tables). The alternate-connection positive uses an explicitly minimal independent SQLite store, not full alternate-schema parity. Native cleanup verified unchanged source/dependencies/assets/environment and no grant or instrumentation changes. Concurrent ML component/evidence changes, alias/PDO replacement and production rollout remain separate boundaries. The successor covers callback changes to the intended release definition itself; it is not a general certificate for arbitrary external writes.

## CBB roster observation immutability — November 27, 2026

`CBB\RosterSnapshot` and `CBB\RosterEntry` use the shared immutable-model guard for persisted instance writes, including quiet save/update/delete and numeric mutation. New observations, including quiet creation, remain allowed; original mutation error messages and `knownAt` selection are retained. Persisted no-op saves and deleting unsaved instances are refused by this existing guard. Raw query builders, administrators, cascades and privileged instance-state changes remain separate trusted boundaries.

Private repair evidence (private verification record retained separately): 74 tests/775 assertions including roster ingestion and player API compatibility; the same15 boundary cases passed MySQL with49 assertions. This is a later private source change excluded from Full9, without production activation or a general historical-safety/concurrency certificate.

## Calculation release UTC window contract

New approvals store effective and approval instants in nullable effective_at_utc and approved_at_utc DATETIME(6) columns. Retirement and invalidation add retired_at_utc and invalidated_at_utc. UTC casts retain six fractional digits independently of the SQL session timezone. Effective and retirement instants are requested logical boundaries; approval and invalidation clocks are observations made by the manager. They do not prove production host synchronization or when an external provider observed data.

Selection uses an inclusive start and exclusive retirement end. Known UTC facts take precedence over legacy fields; UTC comparisons bind formatted six-digit strings so framework date bindings cannot discard precision. Invalidated releases remain ineligible. The old application-wall TIMESTAMP columns are retained for compatibility. The expansion creates no defaults and backfills no historical UTC facts. Existing ambiguous wall values cannot identify which repeated-hour instant occurred.

Legacy windows retain their existing behavior when both possible repeated-hour interpretations give the same answer. If a historical boundary could be on either side of the requested instant, selection refuses with a lifecycle error. Archive-start calculation also refuses an ambiguous or nonexistent legacy instant. Display-only historical archive services return unavailable history in that case; database/access failures still propagate. Cutover readiness refuses a repeated-hour boundary because its existing SportEvent wall columns cannot establish exact event ordering. It keeps fractional precision when forming other wall-column comparison bounds. This release does not reinterpret or backfill SportEvent clocks.

NFL --replace-active uses the same UTC-first window rules and an existing approved target's recorded UTC activation. Repeating registration does not change that activation. An ambiguous legacy target refuses before replacing any releases. WNBA registration output prefers the new UTC fact. Existing API calculation-release DTOs carry configuration and identity, not these clock fields; no public endpoint or model arithmetic is changed.

Apply 2026_11_29_030000_add_calculation_release_utc_instants.php before running these binaries. Pause release approval/retirement/invalidation operations and drain old workers during the source-bound rollout: old binaries do not produce the new facts. Keep both old and UTC columns during rollback; destructive down migration is refused. A partial expansion or conflicting UTC index requires inspected forward repair. Do not mark such a migration complete or manufacture a UTC backfill. Fresh-install and synthetic populated-upgrade CI are distinct from applying DDL, measuring its lock/capacity effects, or verifying actual worker clocks on the production target.

The UTC window helpers do not establish arbitrary PDO/connection replacement safety, concurrent ML evidence ownership, future CFB profile authority, or rollout approval. Those boundaries remain governed by their owning protocols and release gates.

## WCBB missing-team admission and the 1.2.0 candidate

WCBB now holds newly generated forecasts when either team lacks a usable observed metric sample, even before either team has an eligible completed game in the system. This applies to new legacy writes and canonical captures through existing releases. It prevents an unobserved opponent from acquiring artificial strength through default efficiencies or ratings. Stored forecasts and historical pure calculator replay remain unchanged; no current-data lookup is added to replay.

Canonical WCBB preview preserves an actual nonempty `metricInputHolds` result as the existing typed unusable-metrics hold, including incomplete source observations behind otherwise numeric metric rows. The scoped behavior restores ordinary preview semantics in `finally`. Final, identity and missing-team checks retain their existing behavior; unrelated exceptions and null previews without an actual metric hold remain fatal in canonical coverage. A refused build creates no input snapshot, calculation run or publication. Coverage may report the typed hold without claiming a forecast is available. This changes no approval, calibration, fallback policy or registration default.

WCBB detail summaries retain the fresh locked final score pair when either incoming score is absent or NULL; an unknown stored value remains NULL, and a partial correction does not mix observations from different source pairs. Complete observed pairs, including zero and corrections, still replace the result. The existing schedule pair guard now covers both supported final statuses. Unidentified non-tournament schedule rows keep their existing skip behavior; live and new unknown results remain unavailable. This prevents future erasure and does not reconstruct historical missing scores or grant Elo admission.

The explicit prospective `1.2.0` full-model definition freezes `wcbb-season-metrics-v1` and matching fallback/recovery settings. It preserves the established-model transport and linked-event identity checks. Its snapshot, arithmetic and readiness use the same bounded season choice and source-evidence filters: usable current-season metrics with complete source coverage, or explicitly permitted immediately prior-season recovery with retained season provenance. No global configuration key is added to historical definitions. Literal `1.0.0`, `1.1.0` and `1.1.1` definition files, hashes under the same configuration, and registration defaults remain unchanged. Unsupported registration versions refuse.

To prepare the new release without approval:

```sh
php artisan wcbb:register-calculation-release --release-version=1.2.0 --draft
```

Review the frozen configuration, code revision, source coverage, held teams and any prior-season selections before an ordinary approval/cutover. This command example is documentation, not evidence that a release was registered or approved. This change does not retire an old release, regenerate predictions, activate a model, migrate production, or deploy anything. Configuration-only legacy readiness projections remain supported; opting into the new policy requires a complete stored release identity and consistent frozen binding.

Regression coverage includes home/away missing and zero samples, invalid/future metrics, explicitly bounded recovery, unchanged stored forecasts, pure old replay without SQL, historical-definition preservation, nested policy restoration, fresh evidence after failure, same-world snapshot/arithmetic and frozen-filter drift. Local SQLite checks and CI fixtures do not certify production data coverage or an actual rollout.

### Canonical rules registration acknowledgment

The shared canonical rules registrar owns a transaction frame for lookup, creation, frozen-definition verification and optional ordinary manager approval. A failed registration rolls back its own frames and after-commit callbacks while preserving an existing caller transaction. New rows must be neutral drafts: no actor, reason or lifecycle clock can substitute for manager approval. Registration rechecks both the returned model and the locked database definition; an existing row must remain byte-for-byte unchanged through lookup callbacks before an explicit requested approval begins. Existing genuine approvals remain idempotent, and preexisting operator metadata annotations are preserved.

Registration supports the application's MySQL and SQLite stores. It locks a unique identity, checks stored configuration and metadata sizes before full hydration (1 MiB and 64 KiB), and verifies the captured connection, PDO, namespace, database and transaction depth around model callbacks. A private savepoint protects nested SQL cleanup. These checks refuse a changed owner; they do not promise to undo a callback's explicit commit, external effects or SQL issued on another connection. Such callbacks are outside the registration contract and require correcting the callback and draining its affected connection before retrying. No release is approved merely by registering with approval disabled.


### Closed release lifecycle clocks

Instance mutations preserve a recorded retirement: both retirement-clock fields become immutable after the first retirement. Invalidation clocks require an invalidation transition, a nonempty reason and a known UTC observation no later than the operation. The model's own original values and the locked database row share the same guard, so a genuinely stale approved instance cannot rewrite an already retired row. Scheduled future retirement remains supported when first recorded, and ordinary manager invalidation can close it immediately.

These rules add no historical timestamps and do not backfill missing UTC facts. Legacy stored rows retain their existing data and read compatibility. Explicit query-builder/bulk SQL remains a trusted maintenance boundary; using it requires the owning reviewed operation. Closed-origin consumers must rely on immutable definition/approval evidence and lifecycle changes that preserve closure, rather than assuming a retired row's clocks can be freely rewritten.


## Live baseline release eligibility

Fresh pinned live-baseline reads require an approved or retired calculation release with no invalidation timestamp and matching sport/phase. The general live store applies this check in both single and batch baseline selection. CFB applies it when reusing a canonical baseline, selecting a new canonical baseline and presenting an existing canonical live projection. A closing-market prior remains a separately labelled CFB baseline under its existing quote-admission contract; invalidation does not turn it into a model forecast or revive linked-event legacy output.

Release invalidation removes eligibility without editing canonical predictions or existing live snapshot history. A later live calculation can append an unavailable/missing-pregame observation. Batch preload records a bounded request cohort; the eligibility cache is scoped to those loaded snapshots. It is not a subscription that detects a later concurrent release transition; reload the cohort for a fresh observation. This read contract does not claim serialization against changes committed after the read or alter the publication/effect admission lock protocol.

The live-retirement contract file is explicitly included in MySQL contracts to exercise release relations and CFB JSON snapshot paths on both supported engines. Retired-release history is retained; invalidation is a separate lifecycle transition.

## Managed established basketball snapshot clocks

New managed full-model captures for NBA, CBB and WCBB retain an explicit `established-basketball-snapshot-clock-v1` envelope in their hashed inputs. It records the original capture, cutoff, latest-source and Elo-admission UTC6 facts before the ORM writes application-wall second carriers. Full-model capture can legitimately follow Elo admission; the envelope preserves both instants and requires admission before or at capture, and capture before kickoff. The transient admitted SQL clock token is retained and remains subject to the existing owner checks.

Before claiming a run or invoking a calculator, the writer rereads the persisted JSON and verifies the original envelope, exact SQL wall carriers, chronology, admitted ratings and managed content hash. A mismatch refuses inside the existing snapshot transaction. Native JSON values are not normalized or silently rehashed. Restoring a stored envelope is a pure read and does not create a token, fresh admission or current-head authority.

This contract does not retrofit historical snapshots or infer discarded fractional seconds. A historical row without its original envelope cannot be restored through this contract; its existing inputs, hash, runs and predictions remain unchanged. Unmanaged and legacy basketball paths, and NFL, MLB and WNBA transport behavior, retain their existing contracts. No release approval, formula or activation policy changes accompany the clock representation.

## NFL verified training lineage registration

`nfl:register-canonical-training-lineage {artifact}` inspects an existing registered NFL numeric bundle and completed training run. Inspection verifies the exact compiled feature schema, ordered feature list, source package and immutable CSV content. It materializes verified local cache files but does not upload archives, write registry rows, train, approve, promote, or activate a model.

After reviewing the returned plan, append lineage with the same artifact and exact inspected hash:

```sh
php artisan nfl:register-canonical-training-lineage ARTIFACT_UUID
php artisan nfl:register-canonical-training-lineage ARTIFACT_UUID --apply --expected-plan-sha256=INSPECTED_SHA256
```

Apply requires migration `2026_12_03_000500_expand_dataset_manifest_training_lineage.php`. The expansion preserves unsigned integer capacities and existing rows/indexes, permits an honestly unknown season or numeric source cutoff, and adds a unique explicit dataset identity plus a nullable UTC archive clock. It never backfills old export times. Retain this additive schema during a binary rollback; destructive down migration is refused.

Registration stores the actual schema definition and feature order. For a multi-season UUID-sourced CSV, `season` and `source_max_id` remain null. It archives a fresh byte-identical copy under a server-owned preparation namespace and records the new acknowledged archive instant in `exported_at_utc`; the original export instant remains unknown. This is an archive receipt, not a claim that historical features were available before kickoff. Original training objects, availability clocks, artifact cache paths, promotion decisions and customer forecasts remain unchanged.

All object IO and file/source verification occurs before SQL locks. Apply then locks the source identities and uses current registry reads plus the checked physical-commit boundary to insert schema and dataset lineage atomically. Conflicting or incomplete immutable records refuse rather than being overwritten. A concurrent loser must inspect again; successful reuse preserves the existing receipt, clocks and object keys without another upload. Objects staged before a refusal are retained as unreferenced evidence; do not delete unknown objects or automatically repeat a timed-out mutation. Inspect its actual database outcome first.

The command redacts underlying transport exception text because it may contain signed URLs. Operational investigation must use private logs and exact object hashes without exposing credentials. Registration does not establish model readiness: market-specific offline/live gates, explicit canonical calculator integration, tested activation/rollback, and operator promotion approval remain separate requirements.

### Explicit NFL tabular draft definition

The tabular draft protocol uses a typed `hybrid` definition, an explicitly chosen `1.4.x` patch version, a frozen full-model baseline, and exact artifact, training, evaluation-report, schema, dataset and producer identities. Each of the three forecast markets has one primary component: selected winner/spread markets reference the artifact; unselected markets and the total retain the baseline. The generic rules registrar refuses a typed ML/hybrid definition, and the NFL rules entry point refuses the reserved tabular version family.

`NflTabularReleaseRegistrar` exposes inspection and exact-plan registration APIs only. It requires an explicit qualified application source revision and already registered verified lineage. It performs artifact materialization and source/file checks before SQL, locks and rechecks its source records, and persists a neutral draft plus all three components using checked commit predicates. The physical boundary refuses an unfinished cohort or a callback-modified component set using a bounded direct PDO read of at most four rows and 64 KiB per configuration. Reuse preserves the immutable definition, component records, clocks and operator annotations. A different market binding requires a separately identified patch release; registration does not rewrite an existing release.

These APIs do not approve a release or promote an artifact. The complete integration still requires owned inference preparation, exact per-market offline/live approval policy, serialized activation/publication/recovery authority, decision/presentation/grading alignment, and end-to-end rollback qualification before customer activation approval. A stored draft or a successful pure calculator test does not establish those guarantees.

`NflTabularReleaseReadiness::assess` performs a standalone read-only assessment of a registered draft. It verifies the exact archived report bytes, dataset and ordered feature lineage, at least three chronological evaluation windows, and the existing offline and genuine live-evidence requirements for every selected market. Stored criteria may tighten configured requirements; neither can weaken the established minimums. A global artifact status cannot substitute for promotion of each selected market. Report materialization may populate a verified local cache, but assessment does not update registry records or supply approval authority.

Ordinary release approval refuses the reserved NFL tabular and recovery definitions, including a tabular draft relabelled as rules. The explicit coordinator owns their bound transitions. A passing assessment is preparation for review, never permission to bypass that boundary.

`NflTabularInferencePreparation::prepare` prepares a fresh frozen candidate frame outside SQL transactions under the existing persistent NFL execution slot and admitted owned runtime. It verifies the stored release rather than caller configuration, the registered immutable source and current numeric producer, and recaptures the feature frame after inference. Changing features, game/market bytes, artifact identity, runtime admission or the pregame cutoff refuses preparation. The second capture never renews the original observation time. Failed execution terminates registered children before releasing the invocation's own slot; lost ownership retains the existing refusal policy.

Registered-source inspection permits the original baseline's completed retirement window while continuing to require its exact, non-invalidated frozen definition. Fresh draft registration still requires the unique current baseline. This supports future inference after a legitimate activation retires the baseline; it does not approve or select a release. Preparation returns explicit `publication_authorized=false` evidence.

The NFL snapshot builder invokes preparation for the explicit tabular source before its parent captures the canonical snapshot. The prepared capture, inference and source receipt are frozen into the input document, with separately named observation and inference timestamps. Recommendation, candidate and paired quote payloads must match; the linked game and canonical cutoff must match the candidate capture. Candidate winner/spread markets use the typed frozen outputs without baseline confidence; unselected markets retain their baseline values. Builder state clears even after preparation fails. Physical-commit source admission, serialized publication/recovery, consumer alignment and actual-candidate end-to-end qualification remain required before activation. Storing a draft does not prove these pending guarantees.

### NFL pregame release authority

The additive `nfl_pregame_release_authority` table starts with one inactive legacy row, generation zero and no selected release. It changes no historical release or observation clocks. The service never recreates a missing singleton, activates a release, or resets managed authority. An explicit source-bound activation/recovery coordinator is still required before managed mode can be enabled.

NFL publication takes authority, release, run, event and prediction locks in that order. Ordinary NFL release transitions take authority before release. Classification comes from the persisted sport and phase; caller labels cannot bypass the NFL fence. In managed mode, new publications require the selected release, an approved status, known UTC approval/effective clocks and an open retirement window. Tabular publication refuses inactive legacy mode. Recovery must retain managed authority and advance its generation so a queued forecast from the previous release cannot overwrite the recovery release.

The owning checked transaction refuses an early physical commit before its operation completes. Publication rechecks authority, release eligibility, event identity/start and kickoff at the physical outer commit, including when an enclosing transaction outlives the publisher call. Ordinary legacy lifecycle transitions also retain their exact admitted row through physical commit. Existing published forecasts preserve their idempotent receipt wake-up path after retirement. Ordinary managed approval, retirement and invalidation refuse until the explicit coordinator owns those changes.

These controls alone do not supply actual-candidate artifact/input admission at publication, consumer alignment, or full activation/rollback qualification. Managed state in protocol tests is a trusted synthetic fixture, not evidence of promotion approval or production activation. The native contention test is mandatory in MySQL lane13 and verifies exclusion using two independent database connections.

### Bound NFL baseline recovery preparation

Recovery uses a separate `1.5.x` release with the original admitted full-model configuration. The generic NFL version registrar refuses this reserved family so it cannot accidentally select the simpler rules fallback. `NflBaselineRecoveryRegistrar` inspects the registered candidate and baseline, then requires the exact inspected plan hash to register a neutral recovery draft. It pins both source identities, the baseline configuration hash, runtime configuration hash and numeric producer hash. Registration preserves existing annotations and original code revision when reusing an unchanged draft; it never approves a release, promotes an artifact or selects a model.

The checked registration transaction locks authority before source rows, preserves their exact admitted values, rejects incomplete physical commits, and refuses unexpected recovery components both during inspection and at final commit. Recovery capture requires the original full-model configuration and qualified runtime/producer pins; it recomputes that baseline without invoking the challenger. Changed runtime settings refuse capture. Ordinary approval and legacy-mode publication refuse recovery releases until the explicit activation/recovery coordinator owns those transitions.

`NflTabularActivationPlan::inspect` combines exact per-market readiness with the independently registered recovery target and names the proposed activation and rollback actions. It rejects source/policy changes between its stages. Its stable plan hash excludes the observation clock, while the returned assessment retains that clock. The registered candidate retains its original source revision across deployments; readiness separately pins the current qualification revision and still requires the original baseline to be the unique current release. Missing live evidence remains a hold.

This is read-only transition review, with `approval_granted=false` and `public_activation_performed=false`. The returned apply-service reference identifies the separate coordinator; inspection never dispatches it. Scientific promotion-review eligibility is separate from actual per-market artifact promotion. Passing scientific checks does not mark the artifact promoted, and activation still requires that approved status. Synthetic positive fixtures do not supply real promotion evidence.

### Atomic NFL activation and recovery

`NflTabularReleaseTransitions` provides `inspectActivation`/`activate` and `inspectRecovery`/`recover`. Mutations require the exact freshly reviewed plan hash, bounded actor/reason, and an explicit user-approval reference. The reference records the operator's approval attestation; callers must obtain the actual required user approval. There is no automatic invocation from training, shadow collection or inspection, and this service never promotes an artifact or sends customer messages.

Activation is disabled by default. `NFL_ML_CANONICAL_ACTIVATION_ENABLED=true` and `NFL_ML_CANONICAL_QUALIFIED_CODE_REVISION` matching the exact running source revision only enable the explicit mutation path. These settings do not select a model or bypass offline, per-market promotion, source or live-evidence gates. Do not enable production activation before publication source admission, consumer alignment and actual-candidate end-to-end qualification are complete. Disabling the activation path does not roll back an active model. Reviewed recovery remains available without activation enablement and without the candidate's model/report files or its live evaluator.

The coordinator prepares verified report/source evidence outside SQL, then locks shared authority before protected sources. It retains at least25 distinct source-matched observations and10 settled decisions per selected market using bounded witness sets. Flat locking joins recheck output, snapshot, decision and settlement identities, availability and selected results before mutation and again at physical commit. A positive evaluator flag alone cannot supply these witnesses. Existing thresholds remain unchanged; unsupported witness budgets refuse rather than lowering a requirement.

Approval of the selected release, retirement of its predecessor, the managed authority generation change and an append-only `nfl_release_transition_receipts` record share one checked transaction. Physical commit requires complete lifecycle writes, unchanged protected source/component cohorts, exactly the intended current release, retained live witnesses and the matching receipt. Early commits, late evidence/receipt changes and an extra current release roll back the whole cohort. Actual database identity and SQL clock/isolation context are retained alongside the owner PDO.

Receipts have unique generation and plan hashes with restrictive release references. Evidence uses an exact canonical JSON document inside a hashed JSON envelope; its document hash must equal the reviewed plan hash. This preserves scientific number text across native JSON codecs without changing immutable model reports. Recovery approves the separately bound full-model release, retires the candidate when appropriate, advances managed generation and preserves the original retired baseline row and existing published history. An already invalidated candidate does not require reopening its lifecycle history to recover.
