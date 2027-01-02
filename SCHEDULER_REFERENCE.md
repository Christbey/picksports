# Scheduler Reference

This document replaces the old sport-specific automation docs.

The source of truth for scheduled jobs is:
- `routes/console.php` (ordered entry point)
- `routes/console/*.php` (shared context, helpers, and registrations)

If this document disagrees with the ordered entry point or its included registrations, trust the source.

## Memory and execution boundary

The web scheduler dispatches work through `ops:dispatch-scheduled`; it does not
execute heavy sport commands. `RunScheduledCommand` coalesces duplicate queued
or running commands and uses the existing single `sync` consumer to serialize
bulk calculations. Live scoreboard/detail dispatch and CFB live betting retain
the separate `default` queue. CFB `--queued` commands also dispatch off web compute and keep their own
bounded batch jobs and completion heartbeats. Cadences, season guards and command arguments are retained.
Worker completion, not dispatch, records execution heartbeats. See
`docs/operations/laravel-cloud-queue-workers.md` for timeouts and rollout checks.

## Homepage statistics

Every five minutes one scheduler launches `home:refresh-performance` as a background Artisan process on scheduler compute. It bypasses both sports queues and needs shared cache locks and a scheduler host that permits background processes. Check the homepage as-of time after two intervals and inspect scheduler errors if it stops advancing. A failed calculation leaves the previous snapshot visible.

The scheduler overlap lease is five minutes. The snapshot service also guards manual invocations and previously queued jobs with a shared five-minute lease, a four-minute freshness check and an ownership check before publishing. Keep the old job class available while old payloads drain. Lease expiry cannot terminate a hung process. Check process duration and scheduler memory before rollout. See [local performance verification](docs/operations/homepage-refresh-local.md).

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

Legacy prediction grading and the existing supported prop graders continue alongside canonical evaluation. Daily season-gated canonical evaluation commands remain recovery backstops at their existing times. Scheduled live update entry points and cadence remain unchanged. Live writers now append independent snapshots through `LivePredictionStore` (CFB retains its specialized snapshot stream), and freshness checks read that same source. Deploy `2026_10_28_193708_create_live_prediction_snapshots_table` before the new code. Historical grading remains active. When both canonical pipeline and canonical read switches are enabled for a sport, morning legacy generation schedules are skipped and registry predict/full steps use native generation. Existing `generate-predictions` entry points route to native generation after cutover; direct active legacy writer calls are rejected. After both CFB switches are enabled, registry predict/full plans also omit `cfb:update-adaptive-calibration`: its mutable historical profile is not consumed by canonical generation. Pipeline-only or reads-only deployments retain that step with compatibility generation. Explicit historical calibration, legacy grading, and the independent frozen canonical calibration schedules remain available. A pipeline-only deployment retains compatibility generation for its legacy readers. Switch values are unchanged by this code.

Shared registry predict/full plans now run `evaluate-canonical-predictions` before Elo, metrics and generation when canonical pipeline ownership is enabled. Pipeline-only cutovers also retain `grade-predictions` before compatibility consumers (including CFB adaptive calibration). With both switches enabled, registry plans omit the redundant legacy grading step. A read-only cutover does not change grading ownership. Explicit historical grading commands, event-driven historical/prop grading and daily recovery schedules retain their existing behavior and cadence; no switch or approval changes are made.

MLB probable-pitcher refreshes use the same retirement gate. Post-odds `generate-predictions` at `:30` routes to native generation and retains its original heartbeat. Native MLB generation materializes F3/F5 features from canonical inputs; deploy `2026_10_30_175657_add_forecast_lineage_to_mlb_period_feature_snapshots` before the source-separated feature store. Existing rows stay historical, and native features are pinned to the selected safe revision or explicitly unknown pitcher context. Source changes during materialization are held, and period inference rejects features from another native revision. Cadence and model approval holds are unchanged; subsequent tabular/period shadow inference writes explicit native lineage. Deploy `2026_10_28_195953_add_canonical_prediction_to_shadow_model_outputs` first. Native shadow observations remain tracking-only and hold `canonical_shadow_inputs_unvalidated`; existing artifact promotion does not approve the new input contract. The shared shadow-decision recorder processes ascending-ID batches of 100 with a fixed per-run upper ID, respects its optional limit, and resolves each observation through its recorded native or historical source. Its scheduled times, source order, exact quote gates, and immutable decision identity remain unchanged. Coverage, order, freshness, and monitoring checks use canonical evidence after cutover. Native publication invalidates forecast caches and queues the existing supported narratives after commit; coverage repair keeps narrative work suppressed. Queued legacy NFL shadow jobs do not revive retired writers. Historical corpora and backfill commands are retained.

The scheduled `sports:ai-daily-predictions` publisher follows each sport’s canonical read switch. Native analysis uses verified frozen inputs and a separate `canonical_prediction_id`; legacy analyses retain their original IDs. AI can explain or downgrade stored exact-revision public decisions, and cannot approve a tracking candidate. Changed or withdrawn forecasts and approvals are rechecked before persistence. Deploy `2026_10_29_121751_add_canonical_prediction_to_sports_ai_prediction_analyses` before this code; rollback refuses to discard populated native lineage. Existing schedules, limits, retries, and provider settings are unchanged.

The MLB `08:40` `mlb:snapshot-bet-filter` job now follows the canonical read switch through `BettingForecastSource`. Native observations retain verified run/input lineage under a separate prediction foreign key and the existing `canonical_approval_required` tracking hold. Grading uses the observation’s stored native line; historical legacy grading remains available, and reports separate the two sources. Deploy `2026_10_29_153220_add_canonical_prediction_to_mlb_bet_filter_results` before this code. The season gate, cadence, market enablement, and feature switches are unchanged.

The weekly `sports:report-epa-blend-calibration` reports for NFL/NBA/CBB/WCBB follow either sport's canonical switch. Native NFL reports grade frozen recommendation forecasts with matching recommendation EPA metadata; native basketball reports grade canonical forecasts and their recorded EPA metadata. Missing native EPA application evidence stays in an unknown cohort. Input hydration is batched and summaries stream; explicit `--forecast-source=legacy` retains historical inspection. NFL `--model-version` selects the frozen recommendation version (current by default). Cadence, season guards, heartbeat names, observational interpretation, approval rules and betting holds are unchanged.

NFL overall accuracy reporting (`nfl:analyze-predictions`) now selects frozen canonical recommendation probabilities, home-margin projections and metadata after either NFL switch is enabled. Historical readiness explicitly passes `--forecast-source=legacy`; weekly cadence, approval rules and generation are unchanged. Native missing forecasts remain excluded, and missing trust/edge evidence remains unknown.

NFL moneyline backtests also use canonical frozen recommendation probability/trust and paired moneyline quotes after either NFL switch is enabled. The historical readiness replay pins `nfl:backtest-moneylines --forecast-source=legacy`; its cadence and approval rules remain unchanged. Native missing evidence is excluded and report qualification grants no betting approval.

NFL spread and totals backtests select frozen recommendation forecasts and same-input market lines after either NFL canonical switch is enabled. The historical `nfl:readiness-pass` explicitly retains `--forecast-source=legacy` for these backtests, alongside its historical point/reason audits. Direct native inspection accepts `--model-version` (current by default); missing native inputs remain excluded and uncaptured closing lines leave CLV unavailable. Native reads are batched, and grading math, total-rule play/watchlist gates, historical market-quality warnings, schedules and approval rules are unchanged.

## Core Scheduling Helpers

The scheduler is organized around shared helpers in `routes/console/helpers.php`:
- `scheduleSportPipeline()`
- `scheduleDailySeasonJob()`
- `scheduleWeeklySeasonJob()`
- `scheduleHalfHourlyWindowJob()`
- `scheduleOddsSyncWindow()`
- `schedulePlayerPropsWindow()`
- `scheduleEpaLifecycle()`

## Registration ownership

`routes/console.php` requires registration files explicitly in their original order. Includes share the season context and helper closures; they are not standalone commands. Do not use glob discovery or move late registrations into earlier sport blocks without checking ordering.

| File under `routes/console/` | Ownership |
| --- | --- |
| `helpers.php` | Season/date context, provider offsets, heartbeat callbacks, registration helpers |
| `basketball-coverage.php` | Shared NBA/CBB/WCBB pregame coverage |
| `nba.php`, `cbb.php`, `wcbb.php`, `wnba.php` | Main basketball registrations |
| `mlb.php`, `mlb-inputs.php` | Main MLB pipeline and later input/analysis registrations |
| `nfl.php`, `nfl-research.php` | Main NFL pipeline and later official research registrations |
| `cfb.php`, `cfb-props.php`, `cfb-opponents.php` | Main CFB pipeline and later props/opponent history registrations |
| `operations-sentinels.php` | Cross-sport observational sentinels and CFB health recovery |
| `maintenance.php` | Infrastructure, pruning, reconciliation, digests, admin reporting |
| `publication-and-research.php` | Durable publication effects, opt-in shared review, NBA source acquisition |
| `billing-and-auth.php` | Disabled-by-default billing recovery and finite-token cleanup |

The split changes registration location only. Season guards, upstream/downstream timing, queue requirements, feature gates, heartbeat names, command arguments, lock names and foreground/background execution retain their existing behavior. Queue dispatch still requires the appropriate workers; registration order alone does not establish completion order.

### Extraction verification — December 5, 2026

The local extraction preserved all 220 registered events. Before/after registration snapshots matched exactly for ordered public event properties (including cron expressions, commands, timezones, lock settings, output paths and callback lists), mutex names and reflected callback bodies at frozen Central dates January 15, March 1, July 1, October 20 and December 5, 2026. This comparison bootstrapped the scheduler without executing events. The existing scheduling suite passed 63 tests / 505 assertions with an explicitly selected in-memory SQLite test database and array cache/mail; formatting checks passed for the entry point and included files. This is local registration/test evidence, not verification of production scheduler or worker liveness, provider availability, or completed upstream ingestion.

## Current Sport Pipelines

Pipeline heartbeat health follows the active scheduled owner. Each in-season Elo and metric dependency must succeed; NBA requires a complete hourly recovery receipt within 75 minutes, and CFB canonical mode requires a completed worker pipeline rather than the retired standalone model job. A later failure remains unhealthy until a successful recovery. Season-gated inactive work is explicitly not required, without certifying retained data freshness. See [dashboard and pipeline health](docs/operations/dashboard-health-status.md).


### NBA

- Basketball season arguments use the ending year: October 2026 through June 2027 is season `2027`.
- Check NBA, CBB, and WCBB missing pregame prediction coverage every five minutes for today plus eight days, covering the rolling canonical-readiness horizon. At minute 17 of every hour, run inline (away from the five-minute coverage tick and without a detached child) to update ending-year Elo ratings without reapplying already processed games, rebuild regular-season and postseason team metrics, then refresh eligible upcoming forecasts using stored inputs. A failed metric rebuild prevents forecast refresh and fails the recovery heartbeat. Pipeline checks recognize successful recovery and allow 75 minutes for the next hourly refresh; overdue dependencies still fail. Futures validation uses the basketball ending-year season. NBA canonical generation defaults to a bounded eight-day rolling horizon (`--days-forward`); explicit `--game` and `--date` requests retain their targeted scope. CBB coverage remains missing-only with its widened eight-day horizon and reports known placeholder teams as holds without failing the command; WCBB coverage also spans eight days, matching its canonical generator horizon while retaining explicit metric holds; its two-day manual command default is unchanged. The wider repair window does not make held metric inputs usable or permit publication. NBA hourly refresh retains its existing seven-day scope. CBB and WCBB log each missed tipoff once during the coverage window. Their scheduled checks continue retrying upcoming games with recoverable input gaps, including WCBB metric holds. Batch deferrals are reported separately. Unexpected generation errors still fail coverage, and NBA retains its existing failure behavior for started games without forecasts. No retrospective pregame predictions are created. Checks use existing stored inputs and do not fetch odds or props.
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

NBA daytime injury dispatch remains **:02/:32**, last **22:32**, next **08:02**. A separately disabled source-only supplement is available: `NBA_OVERNIGHT_SOURCE_BRIDGE_ENABLED=false` gates **:12/:42, 23:00–07:59 Central**, via a unique Redis **`nba-sources`** job. It acquires admitted team observations and assesses at most one approved game within eight hours, without invoking paid analysis. It needs a dedicated worker and an explicit unexpired team scope. The bridge does not enable analysis automation. Verify effective automation settings separately. See [the overnight source bridge operating contract](docs/operations/nba-research-rollout.md#overnight-source-bridge). NFL and existing daytime schedules are unchanged.

### CBB

An explicitly empty core play feed (zero count, pages, page index, and items) is unavailable evidence rather than malformed pagination. Ingestion preserves stored plays and can continue box-score recovery. Contradictory pagination still refuses; readiness continues to report absent final plays.

- Active October–April, including schedule preparation before opening day. Uses the ending-year season and the five-minute pregame coverage check described above.
- Daily current-week scoreboard import is dispatched to the worker; command completion and current-input admission must precede dependent generation.

- Sync tournament structure daily at `01:00`; completeness audits begin March 1 of the ending season year. Manual audits remain strict year-round.
- Sync teams weekly on Sunday at `01:15`
- Sync all team schedules weekly on Sunday at `01:30`
- Sync season-specific CBB rosters daily at `02:15`, with the explicit ending-year season and `--include-prior` to seed a missing previous-season observation once. The scheduled refresh runs inline (`--sync`) ahead of the `06:30` pregame pipeline; manually dispatched jobs still use the `sync` queue. Immutable observations exclude athletes absent from the latest verified roster without deleting player identities or historical stats. Failed/empty/partial provider responses retain the previous observation; model evidence marks stale or missing rosters. Expected provider rejections and missing historical rosters are counted as coverage warnings, separately from verified current refreshes. Unexpected write failures, or an inline batch with no verified current roster, still fail the job.
- Backfill stale games synchronously daily at `03:00` with `--sync --limit=100`
- Daily current-week sync at `02:00`
- Live scoreboard sync every 5 minutes between `12:00` and `01:00`
- Game details sync every 30 minutes between `14:00` and `02:00`; only real active/final games in the requested date window qualify. Unattempted games precede retries, with a 30-minute retry cooldown and persisted attempt/completion status.
- Run the locked CBB pregame pipeline at `06:30`: inline scoreboard ingest, up to 25 eligible detail imports, grading, Elo, validated team metrics, then the configured legacy or canonical generator. A detail failure is reported while forecasts can continue using validated priors; other failed dependencies stop the pipeline.
- Report read-only season readiness at `07:00`, including missing forecasts, final box-score reconciliation, provisional inputs, and reconstruction counts.
- Evaluate immutable canonical predictions at `05:05` when `PREDICTION_LIFECYCLE_CBB_CANONICAL_PIPELINE=true`
- Generate tournament forecast at `10:15`
- Recalculate tournament outlook at `10:25`
- Sync odds every 4 hours between `08:00` and `23:00`
- Sync player props twice daily at `12:00` and `17:00`
- Sync injuries every 30 minutes between `08:00` and `23:00`
- CBB injury refreshes fan out to unique per-team jobs on the existing default queue. Each team has a 110-second timeout and up to three attempts with backoff; hard worker timeouts fail immediately. Unavailable, malformed, unresolved, or explicitly paginated/truncated source data preserves current injuries and records a failure; incomplete collections are never treated as complete reports. Logs identify the team, duration, attempt, and outcome; dispatch completion does not mean all team refreshes finished.
- Sync futures odds every 4 hours between `08:00` and `23:00`
- Run CBB EPA lifecycle jobs via `scheduleEpaLifecycle()`

### WCBB

Detail sweeps recover missing player or team box scores and missing final scores. Sweep eligibility is limited to observed active/final statuses before the dispatch limit; scheduled, postponed and canceled fixtures do not consume the newest-first budget. An explicit event-ID import retains its existing independent operator path. WCBB play ingestion is disabled, so an absent play feed does not make a complete box score pending again. The existing seven-day sweep horizon and batch limits remain in effect; older source gaps require a bounded, explicit recovery before metrics are recalculated. A partial schedule score cannot clear or mix a previously observed final score pair; a complete observed pair can still correct it.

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

- Scheduler and heartbeat health share the MLB season guard. November requires a current-season postseason game between two days ago and three days ahead with scheduled, live, delayed, or final status; otherwise MLB uses off-season health thresholds. Other active months remain configurable.

The shared MLB scheduler guard runs March through October. In November it requires a stored postseason game within the next three days or the previous two days, including today, so postseason sync and final grading can finish. Manual commands remain available throughout the year.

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
- No weekly F3/F5 training job is registered. New period registration remains unavailable; retained period inference/reporting follows its separate admission contract.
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

- Optional frozen prop experiment (`NFL_PROP_SHADOW_ENABLED=true`): snapshot stored quotes at `:15` and `:45` between `08:00` and `23:00` Central, grade at `08:45` daily, and report at `08:55` Monday. Ships with the frozen, hash-pinned seven-market bundle from October 23; `NFL_PROP_SHADOW_BUNDLE_PATH` and `NFL_PROP_SHADOW_BUNDLE_SHA256` can override it together. Captures the first eligible observation within 24 hours of kickoff per player/game/market/bundle; stale, future and in-play observations are excluded. Uses existing snapshot/evaluation tables, never refreshes providers, never retrains or promotes models, and never changes production picks. Missing actuals remain pending; grading preserves the frozen quote and first recorded result.

- Baseline NFL forecasts and their feature snapshots publish in one transaction. Optional `EvaluateShadowPrediction` jobs dispatch after commit on the application queue, with one attempt and a 120-second timeout. A shadow failure cannot roll back the baseline; late shadow jobs cannot overwrite newer forecasts or refresh the baseline timestamp. Shadow observations retain their own records without modifying frozen snapshot inputs or outputs.
- New NFL prop shadow captures freeze numeric values to eight decimal places with versioned, typed fingerprints. Grading reports invalid snapshot IDs and continues with valid records, but invalid records keep the command failing. Existing snapshots and their hashes are never rewritten.

- At `07:45` Central during the depth-chart season, `espn:sync-nfl-depth-charts --season=<current> --sync` refreshes all teams daily and waits for completion before reporting success. Each fetch preserves a timestamped observation, allowing recent QB-change comparisons and fresh personnel inputs for the later prediction pipeline. Game links remain tied to the prediction revision that selected the chart.

- At `08:00` Central in season, `nfl:sync-matchup-rosters --season=<current>` validates and archives the free roster release, then refreshes ESPN-to-GSIS mappings. It requires all 32 teams and rejects conflicting quarterback identities before importing.
- At `08:05` Central in season, `nfl:sync-nflverse-pbp --season=<current>` refreshes the free public play-by-play release, archives the source, and fails its heartbeat if completed games lack play coverage. This supplies the independent matchup analysis before daytime forecasts. In the local QB-role candidate, successful source/import/coverage checks are followed by a read-only preview of postgame QB roles; source-held and unresolved roles are reported separately. This automatic step does not write QB labels or evidence JSON. Persisting roles requires the existing explicitly reviewed single-game command. See [QB identity flow](docs/operations/nfl-quarterback-identity-flow.md).
- At `08:13` Central in season, `nfl:sync-matchup-tracking --season=<current>` imports weekly QB release times from the aggregate NGS passing feed and PFR player missed/combined tackles plus rushing yards before/after contact and carries via nflverse. It excludes season-total rows, validates game/team/player keys, and publishes all three datasets atomically; unresolved source game rows are reported as failures.
- At `08:14` Central in season, `nfl:sync-matchup-win-rates --season=<current>` retrieves the configured ESPN team win-rate article. It validates all 32 teams, percentages, published ranks and the dated covered week, archives the source, and retains immutable snapshots. Matchups require the selected baseline week, publication and first observation before cutoff, a publication age of at most 14 days and at least two prior games per team. Configure each new season’s official article in `nfl.matchup_win_rate_sources`; an unknown season fails instead of reusing last season. No AI requests are used.
- At `08:11` Central in season, `nfl:sync-matchup-pressure --season=<current>` imports free PFR weekly pressure counts via nflverse after roster and play-by-play refreshes. Game/opponent/player identities must match; matchup evaluation normalizes pressure counts to play-by-play dropbacks and requires matching sacks. Missing player rows remain ineligible, never zero pressure.
- `nfl:sync-matchup-participation --season=<completed>` is a historical import, not a current-season scheduled substitute. It joins FTN postseason coverage, pressure flags, exact rusher counts and eleven-player personnel lists to verified game/play/team identities. Incomplete personnel stays unknown, and the command rejects the current year.
- At `08:10` Central in season, `nfl:sync-matchup-charting --season=<current>` joins the public FTN release to existing play identities after the play-by-play refresh. It archives the source, preserves unknown charting as missing, and fails on unmatched plays or insufficient scrimmage coverage.
- At `08:12` Central in season, `nfl:sync-matchup-schedule --season=<current>` verifies completed regular-season games from the current and prior three seasons against public schedule identities and scores. It appends separate retrospective rest, division, overtime, official international-schedule, validated roof/venue and closing-line evidence for matchup records; it never rewrites games, odds snapshots or predictions.
- At `08:15` Central in season, `nfl:sync-game-quarterbacks --season=<current> --apply` fills missing final-game starter identities from the public nflverse schedule. It validates event/team/date/score identity, preserves existing conflicting values and all forecasts, records source provenance, and fails its heartbeat when source coverage is incomplete. Without `--apply`, the command is read-only; `--file` accepts a reviewed source archive.

- Daily current-calendar-window dispatch at `08:00`: the retained `espn:sync-nfl-current --skip-teams` name now requests the existing unique scoreboard job for each application-calendar date from 7 days back through 8 days forward (16 dates), matching the eight-day pregame/odds horizon, rather than guessing a season/week from September 1. Explicit `--days-back`/`--days-forward` must be nonnegative integers with at most 31 inclusive dates; invalid windows dispatch nothing. Without `--skip-teams`, one team refresh is queued. The command heartbeat records dispatch completion, not completed ingestion; queue workers must finish these jobs before downstream inputs can be considered current. Existing season guard, schedule identity, overlap and provider/worker policies are unchanged.
- Live scoreboard sync every 5 minutes between `06:00` and `02:00`
- Game details sync every 30 minutes between `06:00` and `02:00`, checking a 14-day lookback for missing details or plays that have not reached the final score.
- The NFL pregame pipeline and registry predict/full stage generate canonical forecasts from stored inputs. The pipeline fails on generation errors or missing fresh, pregame-safe published forecasts for its eight-day slate. The daily `10:50` canonical cutover sentinel independently verifies frozen quotes, candidate decisions, and EPA coverage, including quarantine and promotion blockers. Research ingestion, four-game revision batches, and research readiness retain their own scheduled runs. Native snapshot capture keeps the stored-data true-EPA preflight and deterministic recommendation evidence. Unchanged fresh inputs may reuse immutable revisions. Research market expiry remains 36 hours by default.
- Private canonical shadow collection runs every five minutes only when `NFL_ML_PRIVATE_SHADOW_ENABLED=true` (default false), through the existing scheduled worker dispatcher. `nfl:collect-private-shadow --limit=3` uses stored sources, limits each batch to three unrecorded current-season regular games within the next 24 hours, and leaves public forecasts, selection and promotion unchanged. Actual inference is protected by persistent SQL capacity rather than cache mutex expiry. Qualify the installed worker/runtime and explicit artifact/producer pins before enablement; see [private collection operations](docs/operations/nfl-historical-qb-provenance.md).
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
- Daily at `04:35` and hourly at `:45`, `08:00`–`23:00`: run the canonical pregame pipeline across the next eight days, so the full weekly board follows shared metric refreshes. The pipeline repairs and normalizes source history, recalculates Elo and metrics, then refreshes markets and forecasts in kickoff order. Metrics batches report individual refreshed/failed teams and continue through the slate; games touching failed required teams remain blocked, while independently refreshed games proceed through the unchanged release and approval checks. `--week` scopes manual recovery to a season week. Explicit non-FBS-only games are outside its forecast scope. Required source/integrity failures remain visible; unavailable odds and weather do not prevent an unpriced forecast. Optional weather refreshes follow publication, and a single-game recovery requests weather only for that game. Scheduled runs checkpoint shared inputs, then queue up to five forecasts per job in kickoff order. Each continuation yields the worker to jobs already waiting. Optional weather runs after publication within each batch. The full-run heartbeat is recorded after the last batch. A worker interruption can redeliver the same run once. Its queued lock expires before Redis redelivery, and a terminal heartbeat suppresses repeated execution.
- Before ratings, odds matching, and forecast generation, the pipeline verifies each upcoming FBS game’s official summary kickoff and venue, synchronizes the canonical event, then reapplies its horizon. Unverified metadata holds only the affected game. `espn:sync-cfb-pregame-metadata` provides standalone recovery without fetching box scores or plays.
- Forecast resume keys include matchup-specific accepted historical evidence, publication-gate reliability, and the selected calculation release. Worker status carries a unique run ID; late completion or failure callbacks cannot replace a newer run.
- Failed historical repair and normalization stages with unchanged input revisions wait six hours before another attempt; changed revisions are eligible immediately. A failed team-metric batch is retried per team so only affected matchups remain held. Worker hard failures enter queue failure monitoring while exit-code-2 partial outcomes retain their published forecasts and cached partial status.
- Completed history normalization is reused for unchanged accepted source revisions and the same prior-season EPA baseline revision. A newly trained EPA baseline invalidates normalization reuse before metrics and forecast generation. EPA updates write only existing accepted play rows in bounded batches. Historical game and Elo reads omit large odds payloads.
- CFBD weighted EPA is optional enrichment. An explicit paid-subscription denial records WEPA as unavailable with null values; supported metric refreshes continue. Invalid credentials and exhausted transient provider failures still preserve prior metrics and fail the affected refresh. CFBD GETs make at most three attempts (250 ms and 1,000 ms backoff) for connection failures, 429, and 500/502/503/504; authentication and other permanent errors are not retried. An exhausted source is cached as failed within a metrics process to avoid repeating its request budget for every team in that batch.
- Daily/hourly CFB pregame refreshes dispatch with `--queued` to the existing bulk `sync` worker. A unique season lock prevents duplicate queued refreshes. Dispatch does not record a success heartbeat or external success ping. Optional weather refreshes are limited to the validated future game selection, including scoped `--games` recovery. Terminal worker outcomes persist in `command_heartbeats` with source `worker`, a run UUID, exit state, per-game results, selected/pending/held/failed counts, actual publication counts, and separate reused counts. Partial/failed workers are marked failed in the queue and record a failure heartbeat; external scheduled heartbeat pings occur only on full worker completion. `cfb:pregame:worker-status` retains the latest running/complete/partial/failed outcome. Per-run progress caches preserve completed publications if a worker is interrupted. The worker allows two attempts for Redis reservation redelivery; a terminal run heartbeat suppresses duplicate completed work. Bounded HTTP retries do not by themselves replay the entire job. Sequential isolated forecast processes retain their 192 MB cap and have a 300-second generation budget (below the 600-second evidence lock and 1,700-second worker limit), so a cold evidence build is not killed at the former 120-second cutoff. Resume hashes include failed input cohorts so cached completed stages cannot bypass new holds. Football-signal evidence reads only required prediction columns and pages by `(generated_at, id)` instead of offsets; older revisions are skipped only after existing frozen-evidence checks accept a game, preserving fallback for rejected revisions.
- Daily at `04:50`: the CFB operations sentinel validates health. Every hour at `:55`, `healthcheck:validate-data --sport=cfb --if-stale=120 --skip-ai-summary --skip-alerts --report-only` retries when no audit has completed in two hours. Each finding is saved as its check finishes; abandoned runs older than two hours are marked interrupted on retry.
- Sync odds every four hours and injuries every thirty minutes between `08:00` and `23:00`.
- CFB injury workers and the pregame pipeline also run `cfb:sync-official-availability`. Public SEC, Big Ten and ACC conference widgets feed immutable game/team report revisions with source publication and observation times. Matching uses both opponents and the conference-time kickoff date, with game-specific injury scope in the application timezone; unlinked absences and exemptions remain partial coverage. Reports older than 36 hours remain stale, not healthy. Official absences and source-verified corrections are preserved across empty ESPN refreshes. Forecasts retain unknown/stale/partial coverage and QB-conflict flags rather than interpreting zero ESPN rows as a healthy roster. Unavailable conferences (including the Pac-12 public page until a working feed is published) and nonconference games without a report remain explicitly unknown; known source-linked corrections still apply.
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

The CFB pregame pipeline refreshes returning production, transfers, talent, and recruiting every five days. Head-coach continuity and quarterback usage refresh daily. Each refresh group retries independently on failure. The pipeline checks CFBD quota at most hourly and logs the allowance, remaining calls, and reset time. Season-wide advanced stats, basic stats, and WEPA responses are shared across worker batches for one hour. When CFBD quota is exhausted, provider requests pause until reset or a quota check confirms available calls. The pipeline can proceed with verified season affiliations and stored FPI and team metrics up to 14 days old. Missing or stale required inputs hold the affected forecast, and existing release evidence checks still apply.


### NFL prospective prop probability evaluation

`nfl:prop-probability-experiment capture --season=YEAR` runs at :25 and :55 from 08:00–23:59 in the existing scheduler timezone, after the :20 pregame pipeline when it runs. It captures only scheduled kickoffs within 24 hours using fresh stored quotes, without provider refreshes or publishing recommendations. The first forecast for each code-version/player/game/market is immutable. `NFL_PROP_PROBABILITY_EXPERIMENT_ENABLED` defaults true and controls these scheduled jobs. Capture uses a single-server overlap lock and heartbeat. Grading runs at 09:05 after ingest; missing actuals stay pending. The daily 09:15 report writes per-market, per-code-version Brier/log-loss and pending counts to `storage/logs/nfl-prop-probabilities.log`. The scheduled command runs through the existing worker dispatch wrapper; no paid AI call is needed. Deployment and future completed outcomes are required for prospective evidence.

### NFL prospective matchup evidence

`nfl:materialize-signal-observations --capture-evidence --season=<fall season> --limit=16` runs at :35 during 06:00–23:59 America/Chicago in season, with one-server and overlap locks plus the existing command heartbeat. It follows the :20 stored prediction runs and freezes at most an early and late capture per game in the next 24 hours. Early captures occur more than 90 minutes before kickoff; late captures occur within 90 minutes. Each invocation creates at most sixteen captures, reading existing sources only; it never refreshes providers or calls AI. The existing :05/:20/:35/:50 grader grades the same observation ledger; newly captured records can be picked up at :50. Snapshot materialization/grading can be repeated safely. `nfl:report-signal-grades --reconcile --season=<season>` diagnoses gaps without mutation. Reconciliation selects verified frozen canonical recommendation inputs when either NFL canonical switch is enabled, preserves frozen-kickoff and quote-time diagnostics, and separates native forecast identity from historical observation/grade coverage. Capture now uses those canonical inputs under the distinct `nfl-evidence-canonical-v1` policy, requiring the frozen source marker and full runtime configuration hash. Older inputs without that contract stay held until future scheduled generation supplies it. Apply the native evidence-lineage migration before running this code. Native observations retain explicit canonical identity and no legacy prediction ID; grading and latest-row reports separate sources. Use `--forecast-source=legacy` for historical reports. Both switches off preserve historical capture. Preregistered historical evidence trials record shadow outputs only for the old policy; native captures remain tracking-only with no trial outputs or approvals. The cadence, limits and heartbeat are unchanged; report evaluation is read-only and never promotes a model.


## NFL admin monitor report snapshots

`nfl:refresh-model-monitor --batch` checks pending scopes every minute Central and queues work only when an admin requested a report in the preceding thirty minutes, including during the NFL season. The worker checks for recent demand again before calculating reports, so a job delayed past that window exits without rebuilding. Each saved scope and the shared legacy report refresh at most once every fifteen minutes. Idle dashboards retain their last saved report and request a refresh when opened. One-server and overlap locks prevent concurrent builders. Each worker invocation builds one requested dashboard or the shared five-category signal report. Fresh scopes skip the worker build and older pending scopes run first. A bounded registry holds sixteen requested scopes. Report values are atomically replaced only after successful generation and retained without a short expiry; failures keep last-good results and fail the command heartbeat. Reports older than thirty minutes are visibly stale. HTTP requests never calculate reports or dispatch synchronous jobs; cache misses show preparation status and register the scope for the next scheduled build. Refresh only reads a newer saved result. Use `--force` for an explicit operator rebuild. Cache eviction/clear requires the next scheduled build or an explicit operator refresh; it never triggers request-time recomputation.

`nfl:calibrate-player-props --season=YEAR --through=YYYY-MM-DD --validation-from=YYYY-MM-DD` is a manual read-only retrospective replay and fixed chronological logistic calibration report. It compares neutral legacy, recent-five and matchup projections, and evaluates reliability and returns at saved pregame prices. It never enables calibrated probabilities in production. Source revisions and historical injury states are not point-in-time verified.

CBB cutover preparation: `cbb:generate-canonical-predictions` defaults to an eight-day rolling horizon (`--days-forward`), while explicit `--game` and `--date` targets retain their scope. Placeholder matchups are reported as holds and skipped without publishing. Existing registry ownership, native pipeline gates, ending-year seasons, schedules, grading and approval rules remain unchanged. NBA/CBB readiness also checks that switching reads cannot discard an in-flight legacy baseline.

MLB offseason cutover uses the existing canonical generation/evaluation schedules and finalization listener. The explicit `mlb:reconcile-stale-games` repair command is manual, bounded and dry-run by default; applied verified finals queue existing grading after commit, while unresolved holds never finalize. No retrospective native pregame forecasts are generated for the completed season. The next real slate must pass normal coverage checks; offseason empty-slate readiness is explicitly requested with `--offseason`.

WCBB canonical cutover preparation retains the existing season guard, 03:35 canonical evaluation and 05:05 canonical generation schedules, after the existing Elo/metric steps. The CBB/WCBB shared canonical command defaults to an eight-day horizon, keeps explicit game/date scopes, and reports placeholder holds. WCBB release `1.1.1` enables fallback to usable previous-season efficiency and tempo when the current row is unusable. WCBB reports unusable rows without a usable fallback as intentional input holds under the full-model release; it does not publish those games or change existing approval rules. No production switch is changed by this preparation. Register the explicit `1.1.0` release only during an authorized rollout, with its real effective time; never create retrospective pregame forecasts for games that have already started.

WCBB live cutover compatibility retains only existing pinned live baselines observed before the effective full-model release, for games already underway at that release. No cadence or live formula changes: the existing live updater continues from those frozen snapshots, while canonical pregame generation and grading keep their ownership. Compatibility expires at final status and never repairs missing inputs or creates retrospective pregame forecasts. Unverified live baselines still block activation.

WNBA offseason cutover preparation leaves the April–October season guard, daily canonical evaluation at 00:05 and canonical generation at 02:05 unchanged. The normal metric step remains at 01:30 before generation. Both native schedules still require the pipeline switch; enabling a switch does not force offseason generation or fabricate a slate. The existing queue-backed game-details job now verifies and updates summary state as well as stats, with event/team identity and final-score guards. A stale-record rollout can target the existing `espn:sync-wnba-game-details <eventId> --sync` command; inspect its outcome and remaining readiness holds before activation. Neither scheduler dispatch nor missing provider evidence proves finalization.

The post-cutover shared cleanup removes empty service adapters and the unused simpler NFL writer, without changing any schedule or season guard. WCBB's temporary pre-cutover live bridge is retired only after production confirmed all seven protected games final and no remaining bridge consumers. Missing native inputs continue to hold; schedule aliases continue to route to canonical writers when both switches select canonical. Historical reconstruction and grading paths remain available.

Canonical command consolidation leaves all seven sports' scheduled command names, options, cadence, season guards, worker/heartbeat behavior and pipeline ownership unchanged. Basketball evaluation and readiness wrappers now use the same existing shared handlers as football/baseball. Finalization/missing-score guards and per-game failure continuation remain intact; readiness reports preserve unresolved/input/approval holds and never publish forecasts or rewrite historical results.

Scheduled CFB prop refreshes enqueue one job per upcoming game in kickoff order. Each child imports quotes, prepares only its teams and recent history, and records its own completion heartbeat. Async worker attempts log enqueue-to-start time, runtime, outcome, and PHP process peak memory as `queue.job.timing` events.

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


## Failed-job recovery safeguards

CBB stale-game recovery uses the supported `--sync` option. CBB injury refreshes dispatch one bounded, unique job per real team. WCBB schedule imports skip unresolved placeholder identities, preserve opponent orientation and neutral-site data, and keep generated team abbreviations within the database limit. Tournament completeness audits defer until March of the ending season year; direct audits remain strict.

New NFL prop shadow captures freeze numeric values to eight decimals with versioned, typed fingerprints. Grading reports invalid snapshot IDs and continues with valid records, but invalid records keep the command failing. Existing snapshots and hashes are never rewritten. Charting accepts whole-number decimal counts and rejects invalid counts before writes. Pregame market selection requires complete same-book quote pairs.

Automatic CFB incremental EPA waits for final games; explicit single-game requests still reject unsafe inputs. Odds sync measures matches against offered events in the requested window, reports local coverage separately, and reuses its execution response for diagnostics. CFB neutral-site provider home/away reversals require one exact reversed school matchup, a verified kickoff within the existing six-hour tolerance, and consistent canonical event ownership. Extracted market labels follow stored game sides; outcome names, prices, spread signs and totals are preserved. Ambiguous, unconfirmed-clock and non-neutral reversals remain unmatched. An empty response with actionable local games still fails, and readiness continues to report missing local markets. Football signal audits read batches of 100; shadow decisions skip already-decided outputs and apply limits to pending work.


### Opt-in shared game analysis

All new schedules require `GAME_ANALYSIS_SCHEDULE_ENABLED=true` (default false), with per-sport capabilities independently gated. `sports:reconcile-game-analysis` runs every 15 minutes, `sports:reconcile-prediction-reviews` at minutes 2/17/32/47, and `sports:run-prediction-reviews` every minute. These use the existing heartbeat hook, single-server and overlap protection. Shared reconciliation selects future game windows and uses bounded default-queue work; dispatch is not completion. It consumes stored documents without fetching new reports. Existing NFL schedules and flags retain ownership. See [NBA rollout](docs/operations/nba-research-rollout.md).

## NFL custom EP quarantine

When `nfl.predictions.true_epa.custom_epa_quarantined` is true, the NFL custom EP baseline, blend-calibration and incremental play-calculation tasks are not registered. Manual `nfl:calculate-play-epa` exits without reading/writing plays. This affects only custom internal EP, not nflverse matchup EPA, prop capture/grade/report, research ingestion, canonical forecasts, live updates or final-result grading. The admin experimental rating page reads retained aggregates only and never dispatches these jobs.

### Durable publication reconciliation

`routes/console.php` schedules dispatch of `sports:reconcile-publication-effects --limit=100` every minute, with single-server execution, five-minute overlap protection and the existing queued heartbeat wrapper. The dispatcher is not a detached scheduler child; worker completion is separate. It runs independently of `GAME_ANALYSIS_SCHEDULE_ENABLED`: it recovers only transactionally admitted publication receipts and does not enable research/reviews or manufacture previously disabled work. `--limit` is capped at 500; `--dry-run` lists a bounded due batch without claiming it.

`prediction_publication_effects` stores immutable admission and expiring ownership for cache, analysis and canonical narrative delivery. The after-commit callback is best effort. Reconciliation retries failed handoffs and abandoned leases, including conversion of a final expired attempt to terminal `exhausted`. Defaults are 8 attempts, 300-second lease and 60-second initial retry with capped exponential backoff. The command reports selected-batch failures; operators need exhausted-receipt monitoring and verified scheduler/default-worker liveness. Dispatch and completed handler receipts are distinct from analysis approval.

Cache invalidation executes inline; analysis/narrative wrappers use the existing default queue with a 90-second job timeout. Handler work occurs outside database transactions and remains at least once after crash; existing handler deduplication/budget controls remain necessary. Current feature/selection admission is rechecked before execution. No new outbound feature flag is enabled by this schedule.

Deploy `2026_11_25_030000_create_prediction_publication_effects.php` before activating its publisher/worker code, drain old workers, and retain receipts during forward-only repair/rollback. Historical migration counts do not establish current deployed schema. Verify the exact current ledger and release prerequisites privately; see [publication effect recovery](docs/contracts/publication-effects.md).

### Finite API credential cleanup

`auth:prune-policy-tokens --hours=24 --limit=1000 --apply` is dispatched hourly only after `API_TOKEN_FINITE_ISSUANCE_ENABLED=true`, with single-server execution, ten-minute overlap protection and the existing queued command heartbeat wrapper. Dispatch does not prove completion. Each run removes at most 1,000 eligible epoch-marked expired tokens and excludes actual native-session-linked rows. Issuance is disabled by default. This cleanup does not enforce authentication expiry; the policy guard always checks marked tokens, including while issuance is off. Manual dry-run/cursor cleanup and fleet/rollback/legacy-client gates are described in [API token policy](docs/operations/api-token-policy.md). No live schedule execution or production token deletion was used as verification.

### Activation and evidence boundaries

Finite-token issuance and shared research/review scheduling are disabled by default and have separate explicit gates. Durable publication reconciliation does not turn either feature on. These defaults do not mean supported MLB/NFL model training, shadow inference, or existing automatic promotion is globally disabled: model schedules retain their configured production policy and must pass their own current-source, artifact and approval admission. Published NFL prop analysis retains the production v4 opportunity-neutral policy; positional v5 stays in its explicitly labeled shadow experiment, and retained v5 history is history only. Quarantined custom EP remains excluded under its existing policy.

Source registration, a passing local test, or a scheduled dispatch is not proof of scheduler/worker liveness, successful external delivery, production deployment, or a fleet latency guarantee. Dated private native and functional receipts apply only to their recorded source and fixture scopes.


### November 27 private worker execution contract

The NFL pregame pipeline and canonical-readiness commands now share a worker execution lock. Exact identical MLB generation command lines share a lock across different schedule names; different command bytes remain separate. Pending-job uniqueness is preserved. Lock contention releases the queued job for 30 seconds without calling the command or recording success. New grouped jobs carry a fixed dispatch-time deadline using the existing 86,400-second uniqueness window; the first ordinary command exception remains terminal through `maxExceptions=1`. Old serialized payloads retain their original one-attempt retry policy.

Locks use owner-aware release in `finally`. The lease is the job timeout plus 60 seconds and must be shorter than the Redis queue reservation (currently configured fallback 2,100 seconds); the intended sync lease is 1,760 seconds. All workers must use the same shared lock-capable cache and enforce the job hard timeout. A process that outlives its lease is outside this guarantee. Scheduler mutexes protect dispatch and cannot alone establish completed-worker ordering.

Controlled local checks exercise contention retries, terminal exceptions, deadline expiry and successor-owner protection using a deterministic local transport/cache. They do not certify actual Redis or fleet concurrency, deployed worker liveness, effective configuration or recovery latency. Verify those operating conditions on the approved target before relying on the execution boundary.

## Remote weekly training routing

The existing NFL/MLB weekly challenger command resolves an explicitly configured
`ML_REMOTE_NFL_WORKER_UUID` / `ML_REMOTE_MLB_WORKER_UUID` before dispatching training.
A configured worker requires remote admission and a valid UUID; it cannot silently
fall back to local Python. Sport enablement and season guards still apply. Remote
preparation and registration do not promote or activate a model. See
[remote training operations](docs/operations/remote-model-training.md) for enrollment,
supervision, resource bounds and actual round-trip acceptance.

### CFB future schedule discovery

The existing `03:25` `espn:sync-cfb-current --skip-teams` run dispatches date-based
scoreboard discovery for the entire remaining postseason through January 31 during
November–January (at most 92 dates). Other months retain the bounded eight-day
rolling scan. January keeps the preceding football season. Future-date jobs use
a discovery mode that skips unrelated live/scheduled orphan recovery and fails
on missing or malformed provider responses; a valid empty events list is distinct
from acquisition failure. Unresolved matchup slots are deferred until both teams
map, with their provider event IDs logged. Today's job retains live recovery. Discovery remains
independent of existing local weeks and uses the existing default worker and
per-date unique jobs. Dispatch does not establish successful ingestion.

Prediction refresh remains focused on the next eight days. At `:20` each hour,
`cfb:check-forecast-coverage --season=... --days-forward=8 --max-age-hours=6 --notify`
checks stored FBS/unknown-membership matchups with resolved teams. It runs after
the previous `:45` refresh's 28-minute worker budget, with Chicago timezone,
season/canonical-pipeline gates, single-server execution and overlap protection.
The check persists a `cfb_forecast_coverage` health finding and fails its heartbeat
for missing, stale, incomplete or unsafe forecasts and unverified kickoff facts.
Core forecasts with betting holds are valid coverage; current team metrics and
bet approval are not substituted for the actual input snapshot's safety.

Admin mail alerts use the existing default notification queue. The same incident
is deduplicated for six hours, changed incidents alert immediately, and a healthy
check rearms notifications. Actual delivery depends on the configured mail
transport and worker. The check does not acquire providers or generate forecasts;
zero stored matchups does not certify provider schedule completeness.

The unchanged approved pre-integrity CFB 1.11.0 release can use its existing
completed-results baseline after pregame metadata verification. This score-only
route skips unrelated FPI/Elo/metric refreshes, retains source/release ownership
and future-kickoff checks, and always holds betting qualification. Newer release
pipelines retain their strict Elo requirements; no release approval is automated.
