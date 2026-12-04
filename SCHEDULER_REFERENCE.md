# Scheduler Reference

This document replaces the old sport-specific automation docs.

The source of truth for scheduled jobs is:
- `routes/console.php`

If this document and `routes/console.php` ever disagree, trust `routes/console.php`.

## Overview

The app uses Laravel's scheduler for:
- sport data sync pipelines
- prediction generation pipelines
- odds, injuries, futures, and player prop refreshes
- maintenance jobs
- alert digest delivery

Most sport jobs are season-gated in `routes/console.php` so they only run during relevant months.

## Event-driven finalization

Scoreboard and game-detail ingestion dispatch `GameFinalized` after final scores are present. `TriggerGameFinalizationGrading` runs on the queue, uses a per-sport/game uniqueness lock and overlap middleware, and reloads the game before canonical evaluation. Queue workers are required.

When `prediction_lifecycle.canonical_pipeline.{sport}` is enabled, finalization also evaluates canonical pregame forecasts for all seven supported sports, independently of `canonical_reads`. Already-final games are rediscovered when canonical results/evaluations are missing, scores change, or the scoring version needs updating. Existing final-clock and minimum-final-age guards apply; a subsequent sync can rediscover work once those guards pass. Identical observations are idempotent, while corrections and reversions append result/evaluation history.

Legacy prediction grading and the existing supported prop graders continue alongside canonical evaluation. Daily season-gated canonical evaluation commands remain recovery backstops at their existing times. Scheduled live update entry points and cadence remain unchanged. Live writers now append independent snapshots through `LivePredictionStore` (CFB retains its specialized snapshot stream), and freshness checks read that same source. Deploy `2026_10_28_193708_create_live_prediction_snapshots_table` before the new code. Historical grading remains active. When both canonical pipeline and canonical read switches are enabled for a sport, morning legacy generation schedules are skipped and registry predict/full steps use native generation. Existing `generate-predictions` entry points route to native generation after cutover; direct active legacy writer calls are rejected. A pipeline-only deployment retains compatibility generation for its legacy readers. Switch values are unchanged by this code.

MLB probable-pitcher refreshes use the same retirement gate. Post-odds `generate-predictions` at `:30` routes to native generation and retains its original heartbeat. Native MLB generation materializes F3/F5 features from canonical inputs; subsequent tabular/period shadow inference writes explicit native lineage. Deploy `2026_10_28_195953_add_canonical_prediction_to_shadow_model_outputs` first. Native shadow observations remain tracking-only and hold `canonical_shadow_inputs_unvalidated`; existing artifact promotion does not approve the new input contract. Coverage, order, freshness, and monitoring checks use canonical evidence after cutover. Native publication invalidates forecast caches and queues the existing supported narratives after commit; coverage repair keeps narrative work suppressed. Queued legacy NFL shadow jobs do not revive retired writers. Historical corpora and backfill commands are retained.

## Core Scheduling Helpers

The scheduler is organized around shared helpers in `routes/console.php`:
- `scheduleSportPipeline()`
- `scheduleDailySeasonJob()`
- `scheduleWeeklySeasonJob()`
- `scheduleHalfHourlyWindowJob()`
- `scheduleOddsSyncWindow()`
- `schedulePlayerPropsWindow()`
- `scheduleEpaLifecycle()`

## Current Sport Pipelines

### NBA

- Basketball season arguments use the ending year: October 2026 through June 2027 is season `2027`.
- Check pregame prediction coverage every five minutes, filling only missing forecasts for the next eight days. Started games missing forecasts are reported as failures; no retrospective pregame predictions are created. Checks use existing stored inputs and do not fetch odds or props.
- Daily scoreboard commands use synchronous import mode inside their worker job. Scheduler dispatch order alone does not establish completed imports before generation.

- Daily scoreboard sync at `01:00`
- Live scoreboard sync every 5 minutes between `18:00` and `03:00`
- Game details sync every 30 minutes between `18:00` and `03:00`
- Grade predictions at `03:30`
- Evaluate immutable canonical predictions at `03:35` when `PREDICTION_LIFECYCLE_NBA_CANONICAL_PIPELINE=true`
- Calculate Elo at `04:00`
- Calculate team metrics at `04:30`
- Generate predictions at `05:00`
- Generate canonical predictions at `05:05` when `PREDICTION_LIFECYCLE_NBA_CANONICAL_PIPELINE=true`
- Generate playoff forecast at `07:35`
- Sync odds every 4 hours between `08:00` and `23:00`
- Sync player props twice daily at `10:00` and `14:00`
- Sync injuries every 30 minutes between `08:00` and `23:00`
- Sync futures odds every 4 hours between `08:00` and `23:00`
- Run NBA EPA lifecycle jobs via `scheduleEpaLifecycle()`

NBA daytime injury dispatch remains **:02/:32**, last **22:32**, next **08:02**. The candidate adds a separately disabled source-only supplement: `NBA_OVERNIGHT_SOURCE_BRIDGE_ENABLED=false` gates **:12/:42, 23:00–07:59 Central**, via a unique Redis **`nba-sources`** job. It acquires admitted team observations and assesses at most one approved game within eight hours, without invoking paid analysis. It needs a dedicated worker and an explicit unexpired team scope. Both shared analysis automation flags remain false. The prior live audit found the 9.5-hour gap; a real overnight cycle is still unverified. See [the bridge release candidate and activation gates](docs/operations/nba-overnight-source-bridge-rc-2026-11-21.md). NFL and existing daytime schedules are unchanged.

### CBB

- Active October–April, including schedule preparation before opening day. Uses the ending-year season and the five-minute pregame coverage check described above.
- Daily current-week scoreboard import is dispatched to the worker; command completion and current-input admission must precede dependent generation.

- Sync tournament structure daily at `01:00`; completeness audits begin March 1 of the ending season year. Manual tournament audits remain strict year-round.
- Sync teams weekly on Sunday at `01:15`
- Sync all team schedules weekly on Sunday at `01:30`
- Sync players weekly on Sunday at `02:15`
- Backfill stale games synchronously daily at `03:00` with `--sync --limit=100`
- Daily current-week sync at `02:00`
- Live scoreboard sync every 5 minutes between `12:00` and `01:00`
- Game details sync every 30 minutes between `14:00` and `02:00`
- Grade predictions at `05:00`
- Evaluate immutable canonical predictions at `05:05` when `PREDICTION_LIFECYCLE_CBB_CANONICAL_PIPELINE=true`
- Calculate Elo at `05:30`
- Calculate team metrics at `06:00`
- Generate predictions at `06:30`
- Generate canonical predictions at `06:35` when `PREDICTION_LIFECYCLE_CBB_CANONICAL_PIPELINE=true`
- Generate tournament forecast at `10:15`
- Recalculate tournament outlook at `10:25`
- Sync odds every 4 hours between `08:00` and `23:00`
- Sync player props twice daily at `12:00` and `17:00`
- Sync injuries every 30 minutes between `08:00` and `23:00`
- CBB injury refreshes fan out to unique per-team jobs on the existing default queue. Each team has a 110-second timeout and up to three attempts with backoff; hard worker timeouts fail immediately. Unavailable, malformed, unresolved, or explicitly paginated/truncated source data preserves current injuries and records a failure; incomplete collections are never treated as complete reports. Logs identify the team, duration, attempt, and outcome; dispatch completion does not mean all team refreshes finished.
- Sync futures odds every 4 hours between `08:00` and `23:00`
- Run CBB EPA lifecycle jobs via `scheduleEpaLifecycle()`

### WCBB

- Active October–April, with ending-year seasons, worker-dispatched daily scoreboard imports, and the same five-minute pregame coverage check.

- Sync all team schedules weekly on Sunday at `01:45`
- Sync teams daily at `02:45`
- Sync game details daily at `03:15`
- Daily current-week sync at `03:00`
- Live scoreboard sync every 5 minutes between `12:00` and `01:00`
- Game details sync every 30 minutes between `14:00` and `02:00`
- Grade predictions at `03:30`
- Evaluate immutable canonical predictions at `03:35` when `PREDICTION_LIFECYCLE_WCBB_CANONICAL_PIPELINE=true`
- Calculate Elo at `04:00`
- Calculate team metrics at `04:30`
- Generate predictions at `05:00`
- Generate canonical predictions at `05:05` when `PREDICTION_LIFECYCLE_WCBB_CANONICAL_PIPELINE=true`
- Generate tournament forecast at `05:15`
- Sync odds every 4 hours between `08:00` and `23:00`
- Sync injuries every 30 minutes between `08:00` and `23:00`
- Sync futures odds every 4 hours between `08:00` and `23:00`
- Run WCBB EPA lifecycle jobs via `scheduleEpaLifecycle()`

### MLB

- Daily schedule sync at `01:30`
- Live scoreboard sync every 5 minutes between `13:00` and `04:00`
- Game details sync every 30 minutes between `16:00` and `04:00`
- Reconcile the previous day's scoreboard at `04:05`
- Repair missing inning line scores at `04:10`
- Reconcile missing final scores from team-stat runs at `04:20`; the command is
  idempotent, runs on one server, and never overwrites score conflicts
- Grade predictions at `04:30`
- Evaluate immutable canonical predictions at `04:55` when `PREDICTION_LIFECYCLE_MLB_CANONICAL_PIPELINE=true`
- Reconcile and grade immutable rotation-starter forecasts at `04:35`; only
  forecasts captured before scheduled first pitch count toward accuracy,
  confidence calibration, Brier score, log loss, and pitcher-rating error
- Calculate Elo at `05:00`
- Recalculate team metrics at `05:30`, after final-score reconciliation
- Generate predictions at `06:00`
- Generate canonical predictions at `06:05` when `PREDICTION_LIFECYCLE_MLB_CANONICAL_PIPELINE=true`
- Run the initial private tabular shadow pass at `06:10`
- Run the initial private F3/F5 shadow pass at `06:12`
- Record initial private shadow decisions at `06:15`
- Train and register a weekly challenger Monday at `06:40` Central Time
- Train and register the weekly F3/F5 challenger Monday at `07:20` Central Time
- Grade pick candidates at `04:40` and settle model decisions at `04:50`
- Generate playoff forecast at `08:35`
- Sync odds every 4 hours between `08:00` and `23:00`
- After the `08:00`, `12:00`, `16:00`, and `20:00` odds cycles, refresh
  baseline predictions at `:30`, daily picks at `:35`, tabular shadow outputs at
  `:50`, F3/F5 shadow outputs at `:55`, and immutable decisions at `:58`
- Generate daily picks hourly at `:20` between `08:00` and `23:30`
- Sync player props twice daily at `11:00` and `16:00`
- Sync injuries every 30 minutes between `08:00` and `23:00`
- Sync futures odds every 4 hours between `08:00` and `23:00`
- Refresh probable pitchers (next 48h scoreboard) every 30 minutes between `06:00` and `23:00`; preserves previously supplied ESPN probables, projects missing starters from the latest rotation and intervening schedule, and regenerates predictions whenever the resolved starter or source confidence changes

### WNBA

- Daily current-week sync at `01:00`
- Live scoreboard sync every 5 minutes between `19:00` and `23:00`
- Grade predictions at `00:00`
- Evaluate immutable canonical predictions at `00:05` when `PREDICTION_LIFECYCLE_WNBA_CANONICAL_PIPELINE=true`
- Calculate Elo at `00:30`
- Calculate team metrics at `01:30`
- Generate predictions at `02:00`
- Generate canonical predictions at `02:05` when `PREDICTION_LIFECYCLE_WNBA_CANONICAL_PIPELINE=true`
- Sync odds every 4 hours between `08:00` and `23:00`
- Sync injuries every 30 minutes between `08:00` and `23:00`

### NFL

- Optional frozen prop experiment (`NFL_PROP_SHADOW_ENABLED=true`): snapshot stored quotes at `:15` and `:45` between `08:00` and `23:00` Central, grade at `08:45` daily, and report at `08:55` Monday. Requires `NFL_PROP_SHADOW_BUNDLE_PATH` and its pinned `NFL_PROP_SHADOW_BUNDLE_SHA256`. Captures the first eligible observation within 24 hours of kickoff per player/game/market/bundle; stale, future and in-play observations are excluded. Uses existing snapshot/evaluation tables, never refreshes providers, never retrains or promotes models, and never changes production picks. Missing actuals remain pending; grading preserves the frozen quote and first recorded result.

- Explicit legacy/historical NFL forecasts and their feature snapshots publish in one transaction. Optional `EvaluateShadowPrediction` jobs dispatch after commit on the application queue, with one attempt and a 120-second timeout. A shadow failure cannot roll back the baseline; late shadow jobs cannot overwrite newer forecasts or refresh the baseline timestamp. Shadow observations retain their own records without modifying frozen snapshot inputs or outputs.
- New NFL prop shadow captures freeze numeric values to eight decimal places with versioned, typed fingerprints. Grading reports invalid snapshot IDs and continues with valid records, but invalid records keep the command failing. Existing snapshots and their hashes are never rewritten.

- At `07:45` Central during the depth-chart season, `espn:sync-nfl-depth-charts --season=<current> --sync` refreshes all teams daily and waits for completion before reporting success. Each fetch preserves a timestamped observation, allowing recent QB-change comparisons and fresh personnel inputs for the later prediction pipeline. Game links remain tied to the prediction revision that selected the chart.

- At `08:00` Central in season, `nfl:sync-matchup-rosters --season=<current>` validates and archives the free roster release, then refreshes ESPN-to-GSIS mappings. It requires all 32 teams and rejects conflicting quarterback identities before importing.
- At `08:05` Central in season, `nfl:sync-nflverse-pbp --season=<current>` refreshes the free public play-by-play release, archives the source, and fails its heartbeat if completed games lack play coverage. This supplies the independent matchup analysis before daytime forecasts.
- At `08:13` Central in season, `nfl:sync-matchup-tracking --season=<current>` imports weekly QB release times from the aggregate NGS passing feed and PFR player missed/combined tackles plus rushing yards before/after contact and carries via nflverse. It excludes season-total rows, validates game/team/player keys, and publishes all three datasets atomically; unresolved source game rows are reported as failures.
- At `08:14` Central in season, `nfl:sync-matchup-win-rates --season=<current>` retrieves the configured ESPN team win-rate article. It validates all 32 teams, percentages, published ranks and the dated covered week, archives the source, and retains immutable snapshots. Matchups require the selected baseline week, publication and first observation before cutoff, a publication age of at most 14 days and at least two prior games per team. Configure each new season’s official article in `nfl.matchup_win_rate_sources`; an unknown season fails instead of reusing last season. No AI requests are used.
- At `08:11` Central in season, `nfl:sync-matchup-pressure --season=<current>` imports free PFR weekly pressure counts via nflverse after roster and play-by-play refreshes. Game/opponent/player identities must match; matchup evaluation normalizes pressure counts to play-by-play dropbacks and requires matching sacks. Missing player rows remain ineligible, never zero pressure.
- `nfl:sync-matchup-participation --season=<completed>` is a historical import, not a current-season scheduled substitute. It joins FTN postseason coverage, pressure flags, exact rusher counts and eleven-player personnel lists to verified game/play/team identities. Incomplete personnel stays unknown, and the command rejects the current year.
- At `08:10` Central in season, `nfl:sync-matchup-charting --season=<current>` joins the public FTN release to existing play identities after the play-by-play refresh. It archives the source, preserves unknown charting as missing, and fails on unmatched plays or insufficient scrimmage coverage.
- At `08:12` Central in season, `nfl:sync-matchup-schedule --season=<current>` verifies completed regular-season games from the current and prior three seasons against public schedule identities and scores. It appends separate retrospective rest, division, overtime, official international-schedule, validated roof/venue and closing-line evidence for matchup records; it never rewrites games, odds snapshots or predictions.
- At `08:15` Central in season, `nfl:sync-game-quarterbacks --season=<current> --apply` fills missing final-game starter identities from the public nflverse schedule. It validates event/team/date/score identity, preserves existing conflicting values and all forecasts, records source provenance, and fails its heartbeat when source coverage is incomplete. Without `--apply`, the command is read-only; `--file` accepts a reviewed source archive.

- Daily current-calendar-window dispatch at `08:00`: the retained `espn:sync-nfl-current --skip-teams` name now requests the existing unique scoreboard job for each application-calendar date from 7 days back through 7 days forward (15 dates), rather than guessing a season/week from September 1. Explicit `--days-back`/`--days-forward` must be nonnegative integers with at most 31 inclusive dates; invalid windows dispatch nothing. Without `--skip-teams`, one team refresh is queued. The command heartbeat records dispatch completion, not completed ingestion; queue workers must finish these jobs before downstream inputs can be considered current. Existing season guard, schedule identity, overlap and provider/worker policies are unchanged.
- Live scoreboard sync every 5 minutes between `06:00` and `02:00`
- Game details sync every 30 minutes between `06:00` and `02:00`, checking a 14-day lookback for missing details or plays that have not reached the final score.
- The ordered NFL pregame pipeline and registry predict/full generation stage now use canonical generation/readiness followed by bounded research; neither invokes legacy generation. Native snapshot capture runs the stored-data true-EPA preflight and non-persisting deterministic recommendation calculation. Release `1.2.0` (`nfl-pregame-v3`) must be registered before generation. Readiness verifies fresh canonical input/recommendation evidence and exact-revision tracking decisions, including all existing EPA, quarantine, market, and candidate holds. Unchanged fresh inputs may reuse immutable revisions. Legacy snapshot creation is no longer a completeness requirement. The research market expiry remains 36 hours by default; provider refresh timing is unchanged.
- Grade predictions at `08:30`
- Evaluate immutable canonical predictions at `08:35` when `PREDICTION_LIFECYCLE_NFL_CANONICAL_PIPELINE=true`
- Audit frozen NFL spread history at `08:50` with `nfl:validate-spread-models`; record per-version sample shortages and observed performance in `nfl-spread-validation.log`. Successful execution means the audit ran, not that the model is approved. No odds fetch or automatic promotion occurs.
- Calculate Elo at `09:00`
- Calculate team metrics at `09:30`
- The ordered `nfl:run-pregame-pipeline` is considered at `:20` from `06:00` through `23:00` in the configured season. It is admitted at hours `10`, `12`, `16`, and `20`, and at other considered hours when a stored eligible scheduled/delayed game has a linked kickoff within the next day. Its own readiness/source gates and worker completion remain necessary; the `08:00` dispatch heartbeat alone does not prove those inputs ready.
- Settle model decisions at `08:45`
- Record private shadow decisions at `10:15`
- Train and register a weekly challenger Tuesday at `12:40` Central Time,
  after the `11:35` readiness pass
- Sync game odds only at `06:10`, `10:10`, `14:10`, `18:10`, and `22:10` Central. NFL responses are reused for four hours, with a per-request lock to coalesce concurrent callers. Confirmed provider credit exhaustion pauses uncached requests across the account for 24 hours; cached data remains usable.
- Sync player props daily at `10:10` Central.
- Sync injuries every 30 minutes between `08:00` and `23:00`
- Sync futures odds every 4 hours between `08:00` and `23:00`
- Run NFL EPA lifecycle jobs via `scheduleEpaLifecycle()`

### CFB

- Incremental play EPA batches wait for `STATUS_FINAL`, because the verified scoring ledger requires a matching final event. Explicit single-game requests still validate and reject unsafe inputs.
- Odds sync checks matching against provider-offered events inside the requested horizon; it reports the local-game count separately. Empty provider coverage with actionable local games still fails, and readiness validation continues to report missing or stale local markets.
- Football signal audits stream prediction relations in batches of 100. Shadow decision recording skips outputs that already have immutable decisions and streams pending outputs in batches of 100; `--limit` applies to pending outputs.

- Daily at `03:40`, after canonical evaluation: `cfb:review-model-candidates` writes the read-only, release-separated paired candidate report to `storage/logs/cfb-model-candidates.log`. It compares only timestamp-safe quotes/history; reports missing paired coverage; preserves source prediction and grading revisions; and never promotes candidates. Release `1.8.0` freezes opponent-adjusted scoring, result-rating, and fixed 50/50 market-blend comparisons alongside the unchanged independent markets for prospective tracking.

- Daily at `03:25` Central: sync the current week. Live scoreboards refresh every five minutes between `10:00` and `02:00`; final-game details refresh every thirty minutes between `14:00` and `02:00`.
- Grade legacy predictions at `03:00`; canonical evaluation and decision settlement run at `03:05` and `03:10` when canonical generation is enabled.
- Import FPI at `03:45`. Standalone legacy Elo (`03:30`), metrics (`04:00`), and prediction (`04:30`) jobs are disabled when the canonical pipeline owns those stages.
- Daily at `04:35` and hourly at `:45`, `08:00`–`23:00`: run the canonical pregame pipeline across the next eight days, so the full weekly board follows shared metric refreshes. The pipeline repairs and normalizes source history, recalculates Elo and metrics, then refreshes markets and forecasts in kickoff order. `--week` scopes manual recovery to a season week. Explicit non-FBS-only games are outside its forecast scope. Required source/integrity failures remain visible; unavailable odds and weather do not prevent an unpriced forecast. Optional weather refreshes follow publication, and a single-game recovery requests weather only for that game.
- Before ratings, odds matching, and forecast generation, the pipeline verifies each upcoming FBS game’s official summary kickoff and venue, synchronizes the canonical event, then reapplies its horizon. Unverified metadata holds only the affected game. `espn:sync-cfb-pregame-metadata` provides standalone recovery without fetching box scores or plays.
- Forecast resume keys include matchup-specific accepted historical evidence, publication-gate reliability, and the selected calculation release. Worker status carries a unique run ID; late completion or failure callbacks cannot replace a newer run.
- Failed historical repair and normalization stages with unchanged input revisions wait six hours before another attempt; changed revisions are eligible immediately. A failed team-metric batch is retried per team so only affected matchups remain held. Worker hard failures enter queue failure monitoring while exit-code-2 partial outcomes retain their published forecasts and cached partial status.
- Completed history normalization is reused for unchanged accepted source revisions and the same prior-season EPA baseline revision. A newly trained EPA baseline invalidates normalization reuse before metrics and forecast generation. EPA updates write only existing accepted play rows in bounded batches. Historical game and Elo reads omit large odds payloads.
- CFBD weighted EPA is optional enrichment. An explicit paid-subscription denial records WEPA as unavailable with null values; supported metric refreshes continue. Invalid credentials and transient provider failures still preserve prior metrics and fail the refresh.
- Daily/hourly CFB pregame refreshes dispatch with `--queued` to the existing bulk `sync` worker. A unique season lock prevents duplicate queued refreshes. Dispatch does not count as completed generation; actual worker completion records the heartbeat and per-game forecast results. `cfb:pregame:worker-status` retains the latest running/completed/partial/failed outcome.
- Daily at `04:50`: the CFB operations sentinel validates health. Every hour at `:55`, `healthcheck:validate-data --sport=cfb --if-stale=120 --skip-ai-summary --skip-alerts --report-only` retries when no audit has completed in two hours. Each finding is saved as its check finishes; abandoned runs older than two hours are marked interrupted on retry.
- Sync odds every four hours and injuries every thirty minutes between `08:00` and `23:00`.
- Canonical health checks inspect published forecasts with markets, flag forecasts older than 24 hours separately from missing forecasts, and compare forecast generation time with actual team-metric revisions. Final-game health requires complete source stats rather than perpetual game-row updates. Distant scheduled games are not subject to the twelve-hour near-kickoff row freshness rule.

## Maintenance And Non-Sport Jobs

- Prune failed jobs daily at `03:20`
- Prune command heartbeats daily at `03:25` using the model's configured retention window
- Send daily digests every minute via `alerts:send-daily-digests`
- Send the admin email report daily at its configured time (`alerts.admin_report.daily_time`; code default `11:30`). It summarizes the previous completed America/Chicago calendar day's delivery activity and the latest operational health at generation time. `--date=YYYY-MM-DD` overrides the activity date without changing the health observation time.

## Operational Notes

- Every scheduled event is named and uses `onOneServer()` so Laravel Cloud's
  shared scheduler lock prevents duplicate execution across replicas
- Command events use scheduler overlap protection; the heartbeat wrapper replaces heavy execution with queued dispatch and disables detached scheduler children. Worker execution requires its own admission and serialization.
- Scheduler lock coordination requires all replicas to use the same shared cache;
  Laravel Cloud should use the shared Valkey store for cache and scheduler locks
- Heartbeat success and failure tracking is attached to scheduled jobs through `CommandHeartbeatService`
- Live scoreboard date arguments and season values are constructed at schedule registration. Verify registration lifetime and timezone at day/season boundaries.
- Queue workers are still required for queued work kicked off by scheduled commands

## How To Inspect Current Schedule

Use:

```bash
php artisan schedule:list
```

For implementation details, review:

```bash
routes/console.php
```

The CFB pregame pipeline now requires a successful daily FPI import and metric recalculation before injuries, odds, and canonical generation. Empty required imports stop generation and retry on the next run. New snapshots record individual rating provenance; missing opponent ratings remain an explicit spread hold.

### NFL prospective prop probability evaluation

`nfl:prop-probability-experiment capture --season=YEAR` runs at :25 and :55 from 08:00–23:59 in the existing scheduler timezone, after the :20 pregame pipeline when it runs. It captures only scheduled kickoffs within 24 hours using fresh stored quotes, without provider refreshes or publishing recommendations. The first forecast for each code-version/player/game/market is immutable. `NFL_PROP_PROBABILITY_EXPERIMENT_ENABLED` defaults true and controls these scheduled jobs. Capture uses a single-server overlap lock and heartbeat. Grading runs at 09:05 after ingest; missing actuals stay pending. The daily 09:15 report writes per-market, per-code-version Brier/log-loss and pending counts to `storage/logs/nfl-prop-probabilities.log`. The scheduled command runs through the existing worker dispatch wrapper; no paid AI call is needed. Deployment and future completed outcomes are required for prospective evidence.

`nfl:calibrate-player-props --season=YEAR --through=YYYY-MM-DD --validation-from=YYYY-MM-DD` is a manual read-only retrospective replay and fixed chronological logistic calibration report. It compares neutral legacy, recent-five and matchup projections, and evaluates reliability and returns at saved pregame prices. It never enables calibrated probabilities in production. Source revisions and historical injury states are not point-in-time verified.


### NFL research processing and quarterback selection

`NFL: Build Research Revisions` records a completed assessment as successful processing even when its pick eligibility is `hold` or `pass`. Holds remain stored and visible to `nfl:research-readiness`; they never approve a pick. Missing assessments, thrown exceptions, source-ingestion errors, and recorded provider refresh failures retain a failed exit. The command reports completed, held, and failed review counts separately. Schedule cadence, rotation, provider budgets, and readiness checks are unchanged.

For projected NFL quarterbacks, Questionable retains the listed starter. Doubtful and Out exclude that player from the projected lineup and select the next available depth-chart rank, using that replacement's own pregame history. An unavailable QB2 is skipped; ambiguous ranks or no available quarterback remain explicit missing-identity cases. Doubtful remains a projection policy, not a claim of confirmed game absence. Insufficient quarterback history continues to hold pick eligibility while a saved assessment still counts as processed.


### Healthcheck execution, findings, and recovery

- `healthcheck:run`, `healthcheck:validate-data`, and `infrastructure:health` keep strict exit codes by default: unhealthy findings fail the command. `--report-only` returns success for a completed diagnostic with unhealthy findings, while collection, execution, storage, and post-processing failures still fail. Reporting mode never changes finding severity, pick eligibility, or readiness policy.
- The hourly infrastructure monitor at `:47` remains strict so its existing failure heartbeat still signals critical infrastructure health. Its own historical failures are excluded from actionable counts to prevent feedback. CFB audit recovery at `:55` uses reporting mode because findings are persisted and the independent operations sentinel remains strict. Readiness gates remain strict. Monitor health and command execution are distinct: infrastructure JSON includes `execution_status`; validation history records it in each run summary and displays it in the admin page.
- Infrastructure failure metrics retain total and excluded-monitor counts. Only the infrastructure monitor's recognized scheduled-job JSON envelope is excluded from its actionable failed-job count. Unknown and malformed job payloads remain actionable. No queued commands are deserialized, and historical failure records remain untouched. Scheduler metrics likewise exclude the monitor command, including its options. Both metrics use bounded observation windows that exclude future records.
- `config/healthchecks.php` supplies the shared season months for the scheduler and heartbeat checks, plus heartbeat game-hour windows. Check thresholds and sport-specific validation formulas remain in their existing configurations.
- Data validation streams findings for every sport and saves the admin healthcheck row and corresponding audit finding in one transaction. Each sport/scope execution has an overlap lock. Exceptions preserve prior findings and finalize the run with failed execution; checks that throw are recorded distinctly and do not stop subsequent checks. Abandoned runs older than two hours are marked interrupted when retried.
- Freshness reuse and regression comparisons match both sport coverage and validation scope (`full` or `data`). An interrupted or execution-failed audit cannot suppress a retry. Regression baselines require completed checks; optional summary or alert failures do not invalidate successfully collected findings or suppress regression notifications. Legacy completed audits without scope metadata are treated as full audits. Freshness reuse inspects the newest matching attempt, so an older passing audit cannot hide a newer failed execution. A strict caller reusing a failing completed audit still receives a failed exit. Skipped or failed regression notifications do not consume the notification baseline.
- Prediction completeness and upcoming-game readiness use the same configured lifecycle coverage reader. Enabled canonical pipeline/reads require safely published canonical forecasts; legacy mode checks legacy rows. The newest published revision wins; future-dated generation/publication records do not count as current coverage. CFB keeps its explicit non-FBS membership rules. Upcoming readiness batches prediction and team-metric reads rather than querying each game separately.


### Durable publication reconciliation

`routes/console.php` schedules `sports:reconcile-publication-effects --limit=100` every minute, with single-server execution, five-minute overlap protection, background execution and the existing heartbeat hook. It runs independently of `GAME_ANALYSIS_SCHEDULE_ENABLED`: it recovers only transactionally admitted publication receipts and does not enable research/reviews or manufacture previously disabled work. `--limit` is capped at500; `--dry-run` lists a bounded due batch without claiming it.

`prediction_publication_effects` stores immutable admission and expiring ownership for cache, analysis and canonical narrative delivery. The after-commit callback is best effort. Reconciliation retries failed handoffs and abandoned leases, including conversion of a final expired attempt to terminal `exhausted`. Defaults are8 attempts,300-second lease and60-second initial retry with capped exponential backoff. The command reports selected-batch failures; operators need exhausted-receipt monitoring and verified scheduler/default-worker liveness. Dispatch and completed handler receipts are distinct from analysis approval.

Cache invalidation executes inline; analysis/narrative wrappers use the existing default queue with a90-second job timeout. Handler work occurs outside database transactions and remains at least once after crash; existing handler deduplication/budget controls remain necessary. Current feature/selection admission is rechecked before execution. No new outbound feature flag is enabled by this schedule.

Deploy the fourth additive candidate migration `2026_11_25_030000_create_prediction_publication_effects.php` before activating its publisher/worker code, drain old workers, and retain receipts during forward-only repair/rollback. The earlier real Cloud restore drill verified three preceding migrations to359; the later360th source migration requires its own verification. See [publication effect recovery](docs/production-readiness/publication-effects-2026-11-25.md).

### Opt-in shared game analysis

`routes/console.php` registers `sports:reconcile-game-analysis` every 15 minutes, `sports:reconcile-prediction-reviews` at minutes 2/17/32/47, and `sports:run-prediction-reviews` every minute with the existing command heartbeat hook, single-server execution and overlap protection. All three require `GAME_ANALYSIS_SCHEDULE_ENABLED=true` (default false); per-sport research/review capability flags independently gate work. Shared reconciliation uses future game windows, rather than the legacy sport month guard. It dispatches bounded default-queue work; dispatch does not mean completion. Research assessment consumes admitted documents and does not automatically acquire fresh source material.

The NBA pilot starts with manual source admission and assessments before paid review or automation. Preserve all existing NFL schedules and flags. See [NBA rollout](docs/operations/nba-research-rollout.md) for capacity requirements, source freshness, staged activation and rollback.

### Finite API credential cleanup

`auth:prune-policy-tokens --hours=24 --limit=1000 --apply` runs hourly only after `API_TOKEN_FINITE_ISSUANCE_ENABLED=true`, with single-server execution, ten-minute overlap protection, background execution and the existing command heartbeat. Each run removes at most 1,000 eligible epoch-marked expired tokens and excludes actual native-session-linked rows. Issuance is disabled by default. This cleanup does not enforce authentication expiry; the policy guard always checks marked tokens, including while issuance is off. Manual dry-run/cursor cleanup and fleet/rollback/legacy-client gates are described in [API token policy](docs/operations/api-token-policy.md). No live schedule execution or production token deletion was used as verification.


### November 27 private worker execution contract

The NFL pregame pipeline and canonical-readiness commands now share a worker execution lock. Exact identical MLB generation command lines share a lock across different schedule names; different command bytes remain separate. Pending-job uniqueness is preserved. Lock contention releases the queued job for 30 seconds without calling the command or recording success. New grouped jobs carry a fixed dispatch-time deadline using the existing 86,400-second uniqueness window; the first ordinary command exception remains terminal through `maxExceptions=1`. Old serialized payloads retain their original one-attempt retry policy.

Locks use owner-aware release in `finally`. The lease is the job timeout plus 60 seconds and must be shorter than the Redis queue reservation (currently configured fallback 2,100 seconds); the intended sync lease is 1,760 seconds. All workers must use the same shared lock-capable cache and enforce the job hard timeout. A process that outlives its lease is outside this guarantee. Scheduler mutexes protect dispatch and cannot alone establish completed-worker ordering.

Actual pinned-framework local controls passed 19 tests / 517 assertions, including contention attempt 2, retry completion, terminal exception, deadline expiry and successor-owner protection. They use a deterministic local transport/cache, not real Redis/fleet concurrency. See [the adoption receipt](docs/production-readiness/scheduled-worker-private-adoption-2026-11-27.json). This code remains privately staged and is excluded from the fourth complete PHP checkpoint.
