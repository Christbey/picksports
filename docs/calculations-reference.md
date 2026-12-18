# Calculations Reference

This document is the reference for the main calculations used by PickSports.

It is meant to answer:
- what we calculate
- how we calculate it
- where the source code lives

If this document and the code ever disagree, the code is the source of truth.

## Scope

This reference covers the primary calculation systems:
- shared season/game filtering inputs
- Elo updates
- team metrics
- prediction generation
- live prediction updates
- betting value analysis
- validation and evaluation helpers

It does not try to document every display-only formatter or every narrative sentence builder.

## Shared Inputs

### Completed game filtering

Source:
- `app/Concerns/FiltersTeamGames.php`

Shared team-metric calculations start by loading completed games for a team and season.

Rules:
- filter by `season`
- filter by final status from `config("{sport}.statuses.final")`
- optionally filter by analytics season types
- for MLB regular-season analytics, ignore pre-opener games unless spring training is explicitly requested
- eager-load `teamStats`, `homeTeam`, and `awayTeam`

### Team stat gathering

Source:
- `app/Concerns/FiltersTeamGames.php`

For each completed game:
- identify the team stat row
- identify the opponent stat row
- prefer the exact `team_id` match for each side
- use `team_type` only as a safe fallback when it does not conflict with the expected team
- collect opponent pre-game Elo when available from Elo history
- fall back to current opponent Elo if per-game history is missing

Team-metric calculators must not persist season metrics from partial final-game stats. A completed game needs both the selected team's stat row and the opponent stat row before it can be included in the official metric row. This guard exists for MLB, NBA, WNBA, CBB, WCBB, NFL, and CFB.

Shared derived inputs:
- `wins` / `losses`
- `strength_of_schedule = average(opponent pre-game Elo)`
- `recent_form_rating = weighted average scoring margin over recent games`
- `rest_travel_fatigue = heuristic fatigue score based on spacing and away games`

## Elo

Source:
- `app/Actions/Sports/AbstractEloCalculator.php`
- sport-specific implementations in `app/Actions/{SPORT}/CalculateElo.php`

### Core Elo formula

Expected score:

```text
expected = 1 / (1 + 10^((ratingB - ratingA) / 400))
```

Update:

```text
elo_change = k_factor * (actual_result - expected_result)
new_elo = old_elo + elo_change
```

Shared behavior:
- add configured home advantage unless neutral site
- skip non-final games
- optionally skip games that already have Elo history
- save one Elo history row per team per game

Sport-specific implementations control:
- base K-factor
- playoff multiplier
- margin-of-victory multiplier
- season-type or recency adjustments

## Team Metrics

### Professional basketball: NBA and WNBA

Source:
- `app/Actions/Sports/AbstractProfessionalBasketballCalculateTeamMetrics.php`
- concrete classes:
  - `app/Actions/NBA/CalculateTeamMetrics.php`
  - `app/Actions/WNBA/CalculateTeamMetrics.php`

Main formulas:

Possession estimate:

```text
possessions = FGA - ORB + TO + (possession_coefficient * FTA)
```

Offensive efficiency:

```text
offensive_efficiency = (total_points / total_possessions) * 100
```

Defensive efficiency:

```text
defensive_efficiency = (opponent_points / opponent_possessions) * 100
```

Net rating:

```text
net_rating = offensive_efficiency - defensive_efficiency
```

Tempo:

```text
tempo = total_possessions / games_played
```

Also stored:
- `strength_of_schedule`
- `recent_form_rating`
- `injury_adjusted_team_rating`
- `injury_total_adjustment`
- `rest_travel_fatigue`
- optional true-EPA fields when enabled

### College basketball: CBB and WCBB

Source:
- `app/Actions/Sports/AbstractCollegeBasketballCalculateTeamMetrics.php`
- `app/Services/OpponentAdjustmentCalculator.php`
- concrete classes:
  - `app/Actions/CBB/CalculateTeamMetrics.php`
  - `app/Actions/WCBB/CalculateTeamMetrics.php`

WCBB additionally requires complete paired scoring and possession evidence before replacing a team metric. An empty box-score row does not establish zero points or zero possessions. Each side must have observed scoring consistent with an available final score, and either positive observed possessions or all fields needed by the existing possession estimate. Invalid replacements preserve the prior stored rows and metrics. Current-season inputs with incomplete source coverage remain held; an approved release may use its explicitly permitted valid prior-season fallback. New WCBB forecasts require usable team metrics even before their first eligible completed game; no-data teams remain held rather than receiving an average-default strength. These checks change input eligibility, not the metric formulas or previously published forecasts.

The existing WCBB missing-details sweep also selects final games when either participant's stored box-score points are missing or disagree with that game's final score, even when both team rows and player rows already exist. For example, a final of 80–36 with retained partial stats of 67–24 must be re-fetched through the existing guarded details job. Two matching rows are not sufficient evidence of a complete box score. This selection retains the command's date window, dispatch limit and active/final status filter; it does not rewrite scores, invent metrics or backfill unobserved history.

Raw formulas are the same as pro basketball:
- offensive efficiency
- defensive efficiency
- net rating
- tempo
- possession estimate

Additional calculations:
- minimum-games gating
- rolling window metrics
- home/away splits
- true-EPA metrics
- opponent-adjusted metrics

Opponent-adjusted metrics use an iterative adjustment process inspired by KenPom:

For each game:

```text
adjusted_off_eff = raw_off_eff * (league_avg_def / opponent_current_def)
adjusted_def_eff = raw_def_eff * (league_avg_off / opponent_current_off)
adjusted_tempo   = raw_possessions * (league_avg_tempo / opponent_current_tempo)
```

Then per team:
- average the adjusted game values
- damp toward the target value each iteration
- stop when max change falls below the convergence threshold or max iterations is reached
- normalize to the configured baseline

### Gridiron: NFL and CFB shared base metrics

Source:
- `app/Actions/Sports/Concerns/CalculatesGridironTeamMetrics.php`

Shared formulas:

Average by stat:

```text
average = sum(values) / count(values)
```

Turnover differential:

```text
turnover_differential =
  (opponent_interceptions + opponent_fumbles_lost
   - team_interceptions - team_fumbles_lost)
  / games_played
```

Gridiron metrics require complete team and opponent stat rows for every completed game used in the calculation. Incomplete final-game stats return no metric row instead of saving misleading yards, turnover, or opponent-context values.

### NFL team metrics

Source:
- `app/Actions/NFL/CalculateTeamMetrics.php`

Base rating model:

```text
offensive_rating = points_per_game
defensive_rating = points_allowed_per_game
net_rating = offensive_rating - defensive_rating
```

Additional season metrics:
- `yards_per_game`
- `yards_allowed_per_game`
- `passing_yards_per_game`
- `rushing_yards_per_game`
- `strength_of_schedule`
- `recent_form_rating`
- `predictive_rating`
- division/non-division splits
- home/away ratings
- last 5 / last 10 ratings
- quality bucket ratings by opponent rank
- first-half / second-half ratings
- true-EPA fields

Predictive rating:

```text
sos_adjustment = (season_sos - league_average_elo) / 25

predictive_rating =
  (net_rating * 0.65)
  + (recent_form_rating * 0.25)
  + (turnover_differential * 0.75)
  + sos_adjustment
```

### CFB team metrics

Source:
- `app/Actions/CFB/CalculateTeamMetrics.php`
- `app/Services/CollegeFootballData/CollegeFootballDataService.php`

CFB starts with the same base gridiron metrics as NFL, then adds external and composite ratings:
- FPI
- WEPA
- power rating
- resume rating
- CFP rating
- preseason metric rows for FBS teams even before completed games

Power rating:

```text
sos_component    = ((strength_of_schedule ?? 1500) - 1500) * 0.020
recent_component = recent_form_rating * 0.180
fpi_component    = fpi * 0.150
wepa_component   = wepa_net * 4.000
capped_net       = min(18.0, net_rating)

power_rating =
  (capped_net * 0.400)
  + sos_component
  + recent_component
  + fpi_component
  + wepa_component
```

Resume rating is a score built from:
- FBS win percentage
- strength of schedule
- conference adjustment
- per-game quality-win / bad-loss scoring
- location bonus
- championship bonus
- non-FBS penalties
- elite resume bonus

CFP rating is then derived from normalized power and resume inputs in the same action.

### MLB team metrics

Source:
- `app/Actions/MLB/CalculateTeamMetrics.php`

MLB uses custom composite indices, not standard OPS+, FIP or calibrated win probabilities. The following equations show `config/mlb.php` defaults, verified against the current implementation on November 25, 2026; configured overrides change the coefficients.

```text
offensive_rating = clamp(100
  + (runs_per_game - 4.40) * 12
  + (OPS - 0.720) * 120
  + (home_runs_per_game - 1.10) * 5, 50, 180)

pitching_rating = clamp(100
  + (4.40 - runs_allowed_per_game) * 8
  + (4.20 - ERA) * 7
  + (1.30 - WHIP) * 35
  + (strikeouts_minus_walks_per_game - 5.20) * 3
  + (1.10 - home_runs_allowed_per_game) * 4, 50, 180)
```

Higher values mean stronger offense/run prevention within these custom definitions. OPS uses OBP plus total bases/at-bats. The offensive index includes HBP/SF in its OBP denominator when any input row supplies either field, treating absent values as zero; otherwise it uses the hits/walks approximation. This branch does not prove complete official component coverage. ERA and WHIP use normalized innings, not arithmetic on baseball's outs notation. Runs allowed comes from opponent runs where supplied, otherwise earned runs/game. No games returns zero; pitching also returns zero without innings, and nonfinite index values return zero rather than the normal clamp.

The defensive implementation retains its existing custom fielding proxy:

```text
fielding_pct = (putouts + assists - errors) / (putouts + assists + errors)
defensive_rating = fielding_pct * 100
  + putouts_per_game + assists_per_game - errors_per_game * 10
```

The fielding fraction is zero when putouts+assists is not positive; no games returns zero. This is the application's proxy, not the conventional fielding-percentage definition or a validated measure of range. These source-matching descriptions do not establish predictive accuracy or justify changing coefficients.

Additional MLB metrics:
- `runs_per_game`
- `runs_allowed_per_game`
- `run_differential_per_game`
- `home_runs_per_game`
- `batting_average`
- `on_base_percentage`
- `slugging_percentage`
- `ops = obp + slg`
- `team_era`
- `strikeouts_pitched_per_game`
- `whip`
- `strength_of_schedule`
- `recent_form_rating`
- `injury_adjusted_team_rating`
- `injury_total_adjustment`
- `rest_travel_fatigue`

## Prediction Generation

### Shared prediction framework

Source:
- `app/Actions/Sports/AbstractPredictionGenerator.php`

Shared flow:
1. skip completed games
2. load teams and season metrics
3. calculate spread and total with sport-specific logic
4. apply context adjustments
5. apply injury adjustments when persisted team-metric adjustments are not available
6. convert spread into win probability
7. convert win probability into confidence
8. persist prediction and feature snapshot

Shared formulas:

Win probability from spread:

```text
win_probability = 1 / (1 + exp(-spread / spread_to_probability_coefficient))
```

Confidence:

```text
confidence_score = max(win_probability, 1 - win_probability) * 100
```

### NBA prediction model

Source:
- `app/Actions/NBA/GeneratePrediction.php`

Spread components:
- Elo spread
- efficiency spread
- home/away split adjustment
- form spread
- rest adjustment
- turnover adjustment
- rebound adjustment
- injury spread adjustment
- optional Vegas blend
- true-EPA spread blend

Core shape:

```text
elo_spread = (home_elo + home_court_advantage - away_elo) / elo_to_spread_divisor
efficiency_spread = ((home_net - away_net) / 2) + home_court_points
form_spread = ((home_form_net - away_form_net) / 2) + home_court_points

model_spread =
  (elo_weight * elo_spread)
  + (efficiency_weight * efficiency_spread)
  + (form_weight * form_spread)
  + situational_adjustments
  + injury_spread_adjustment
```

If market spread exists:

```text
final_spread =
  (model_weight_with_vegas * model_spread)
  + (vegas_weight * vegas_spread)
```

The total model blends:
- season offense/defense scoring components
- recent offense/defense scoring components
- venue efficiency
- season and recent pace
- pace floors and regressions
- rest-based pace downticks
- injury total adjustment
- true-EPA total blend
- optional market-aware calibration

NBA recent-form and venue inputs use complete paired team statistics from finals strictly before target tipoff. Canonical event start times take precedence over raw UTC date/time fields. Regular-season forecasts exclude preseason and All-Star games; postseason forecasts may use regular-season and postseason history. Rest uses America/Chicago calendar dates, including prior scheduled series games, rather than UTC date differences.

NBA totals use `min(valid_games / total_full_weight_games, 1)` support (default full weight at ten games). Current-season efficiency and pace shrink toward the configured league defaults until supported by that many paired pre-tipoff games. Season support is capped by the metric row's wins plus losses. Prior-season metric fallback is not treated as current-season evidence. Recent and venue weights, plus the recent share of pace, scale with the smaller matchup sample; absent data contributes no extra weight. Post-model recent-form adjustments scale separately by each team's valid sample. This is a conservative rules policy, not an empirically fitted calibration.

A missing stored possession count is estimated only when all four required nonnegative box-score inputs exist: `FGA - ORB + turnovers + possession_coefficient * FTA`. Recent, venue, and season metrics use this same formula. Explicit zero possessions and incomplete pairs remain invalid. NBA injury points enter once inside the total model; the generic injury-loss total penalty and second persisted-injury deduction are suppressed. Metadata records the applied sample weights, calibrated total, contextual recent/fatigue changes, rounding, and final total.

`nba:backtest-totals` evaluates frozen observed-pregame forecast/market pairs, never current-metric replays or mutable final-game odds. It independently checks actual canonical/UTC tipoff, generation time, feature availability, run provenance, and phase (regular season by default), chooses the latest usable snapshot per game, and reports games excluded for missing evidence. The compatibility `--stored` flag follows the same safe path. Historical gaps remain unavailable rather than being rebuilt with future information. NBA snapshot provenance uses canonical starts or UTC split fields; unknown tipoff cannot be labeled observed pregame.

The market-total blend ramps linearly from zero at `high_market_total_threshold` (default 229) to the configured maximum weight (default 0.68) over `high_market_total_transition_points` (default 10). Thus the full blend applies at 239 or higher without a threshold discontinuity. This transition is a rule setting, not an empirically validated calibration. Metadata records both the maximum and actually applied market weight.

### CBB and WCBB prediction model

Source:
- `app/Actions/Sports/AbstractCollegeBasketballPredictionGenerator.php`
- concrete classes:
  - `app/Actions/CBB/GeneratePrediction.php`
  - `app/Actions/WCBB/GeneratePrediction.php`

The college basketball spread model follows the same ensemble structure as NBA:
- Elo
- efficiency
- form
- rest
- turnover
- rebounding
- optional Vegas blend
- true-EPA blend

The total model is similar as well, but includes additional college-basketball pace controls:
- season pace regression
- recent pace regression
- max recent pace drop
- pace floor blend
- factor-based total adjustments
- tournament calibration hooks
- win-probability calibration metadata

CBB season readiness (`cbb-season-v2`) initializes the current season once from the latest prior-season Elo history with the configured offseason regression (30% by default); teams without history start at the configured mean. Initialization is locked and recorded as a completed `season_initialization` model run, and existing current-season Elo history prevents retroactive rollover. It then uses `CbbSeasonInputs` to build inputs from completed, scoreboard-reconciled box scores before the target game date. It excludes incomplete historical snapshots, preseason games, and neutral-site games from venue splits. Prior-season efficiencies and tempo regress halfway toward defaults, and current-season evidence replaces the prior over eight validated games. These are explicit provisional transition settings, not fitted or calibrated probabilities. Persisted summary metrics remain available for display; unverified summaries do not enter this CBB input path. Missing efficiency/form components receive zero spread weight, and available component weights are normalized.

The legacy CBB generator prepares its admitted inputs before publication SQL. Publication locks the already-known linked event (when present), game, and two distinct participant teams in that order, then refuses changed source context or a closed tipoff window before storing the prepared forecast. Elo evidence keeps its original admission timestamp; it is not recaptured under game locks or represented as a fresh publication-time head. Forecast and snapshot rows commit together, and narrative dispatch follows commit. Foreign caller transactions or database targets are refused.

CBB box-score reconciliation can account for an explicit, unattributed two-point team tip-in in stored play-by-play. `TeamScoringCredit` requires start/end coverage and all made scoring events to sum to both official final scores. It preserves player points and shooting totals, adds the verified team credit only to team points, and retains the scoring play as evidence. Unknown discrepancies and incomplete scoring coverage remain rejected.


CBB release `1.7.0` disables the extra recent factor correction and unconditional three-point total offset. The retired factor correction had inverted defensive effects and overlapped the efficiency inputs; disabling it is a containment change, not a fitted replacement model. Season/recent/venue efficiencies and pace controls remain. Total pace now calculates rest directly, independently of the selected spread model, including one possession of reduction per team on one day of rest or less.

CBB public canonical reads require frozen home/away team IDs to match the current game slots. Mismatched and missing identities are held rather than relabelled. CBB result revisions freeze participant IDs alongside scores; a participant change can create a new result revision even when the scores are unchanged. Evaluation version `canonical-cbb-market-v2` aligns scores to the forecast's frozen team IDs, reverses score positions for a verified slot swap, and holds changed-participant forecasts. Legacy results without team IDs require an exact match with the current final game scores before their slots can be inferred. Forecast outputs and historical snapshots remain immutable.

CBB release `1.2.1` uses `cbb-score-margin-v1` for spreads. It solves opponent-adjusted scoring-margin ratings from stored regular/postseason final scores before the target date, with neutral-site home-court handling. Prior-season ratings regress by the configured Elo offseason factor; current-season scores update them with the existing eight-game prior strength. Missing team score history retains the ensemble fallback and records the missing coverage. This avoids treating missing box scores as equal team strength and avoids reusing one-game venue/form blowouts as independent spread adjustments. The inputs record the cutoff, sample sizes, and a source hash. Rating evidence is rounded to six decimal places before hashing so SQL JSON serialization cannot change publication hashes. These transition choices remain uncalibrated; retrospective comparisons do not establish future betting performance.

CBB release `1.3.0` uses `cbb-score-margin-v2`. Analytics accept numeric and archived text regular/postseason labels consistently across score history, reconciled box-score inputs, and metrics; preseason and unreconciled rows remain excluded. Prior score ratings regress toward the median of their explicitly stored Division I or non-Division I peer group, preserving between-group strength. Each median requires at least eight prior-season teams. Teams without score history receive that supported group median only when their stored division/conference identifies the group; unknown classifications retain the missing-history fallback. The existing 30% regression, eight-game current-season prior, home court, and market blend remain unchanged. Snapshot evidence includes group support, classification, individual prior source, and source hash. Retrospective replays use stored profiles and exclude target-day/future scores; they do not prove prospective accuracy or calibrated betting probabilities.

CBB release `1.4.0` (`cbb-score-margin-v3`) adds a supported cold-start prior only for teams with neither prior-season score ratings nor a supported explicit division group. For unclassified newcomers, it uses the median prior-season rating of teams with fewer score-history games than the existing transition window (eight), requiring the same minimum peer support (eight distinct teams). It does not assign a division, override known team histories, or substitute this cohort for an explicitly identified but unsupported division. Snapshots record `sparse_history_peer` provenance, pool size, threshold and median. Insufficient support retains the unavailable-history fallback. Offseason regression and market weights are unchanged. Retrospective diagnostic comparisons must distinguish date-exclusive hindsight replays from comparisons additionally restricted by recorded result-availability timestamps; neither replaces evaluation of frozen prospective forecasts.

CBB release `1.5.0` captures immutable current/prior-season roster observations and measured returning/incoming-player context alongside the unchanged score-margin forecast. Explicit provider season/team IDs, unique athletes, minimum five members, pagination/completeness checks, shrink guards and transactional writes protect roster ingest. Historical imports do not move current player ownership; absent members disappear from the latest roster without deleting identities or statistics. Roster evidence requires observations and ingestion before the forecast cutoff and flags current observations older than 72 hours. Prior player production uses only scoreboard/box-score reconciled prior-season games whose player points and minutes also reconcile. Incoming players without historical measurements remain unmeasured. The experimental continuity/incoming-program adjustment is recorded but disabled: it and a separately tested prior-season player-minute model worsened the separate current-season retrospective sample. Newly observed historical-season rosters do not make old forecasts pregame-safe. No roster adjustment, probability calibration or betting approval is promoted by this capture-only release.

The offline `scripts/audits/cbb_strength_study.py` experiment reads an explicit production extract with `--dataset` and writes a separate `--output`; it never changes the production calculator. Its player-production proxy uses lagged points, shot opportunities, assists, turnovers and rebounds per 40 minutes, shrunk by 200 prior minutes. Expected rotation minutes exclude target-day games; coefficient signs constrain scoring/playmaking/rebounding positively and shot cost/turnovers negatively. Regularization is selected against a zero-adjustment control using prior-season January validation, then refitted before February test games. Player changes are capped at four points per team, regress by the existing 30%, decay with current-game support, and require eight prior team boxes, five measured members and 60% projected measured-minute coverage on both sides. Unknown player quality is neutral relative to the destination team, not a weak-player assumption. A separate sparse-score candidate limits only the part outside the peer group's fifth/ninety-fifth percentile range for histories under eight games, with reliability `games / 8`; ordinary and well-supported ratings remain unchanged. Both candidates are research only: the November 6, 2026 extract's 304-game retrospective comparison moved mean absolute error from 12.612 to 12.378 points combined (184-game cohort: 12.567 to 12.314; additional 20: 10.754 to 10.015). The player-only prior-season February/postseason test improved only 9.170 to 9.156 on 949 games. A 10,000-replicate repeated-team bootstrap sensitivity interval includes zero benefit; the observed gain is not statistically secure. Historical roster timing, mutable player rows, limited coverage and previously examined cohorts prevent treating these as prospective gains. No release, market weight, approval or production forecast is changed by this study.

CBB canonical snapshots now freeze pregame quote IDs, sportsbook lines, both-side prices, source observation times and independent spread/total coverage. Quotes must have been ingested before capture, precede kickoff, match its time, and satisfy the freshness window. The model matches the exact provider home-team outcome, avoiding school-substring sign reversals. Evaluation stores tracking-only ATS and totals results against these quotes. For older forecasts without market inputs, new evaluation revisions may recover only already-stored quotes known at forecast time, without modifying forecasts or input snapshots. Backtests may use that audited evaluation evidence. Missing quotes remain missing; no post-tipoff lines are substituted.

Normal CBB generation freezes at tipoff. Historical reconstruction remains explicit, timestamped at execution, and marked `pregame_safe=false`. CBB spread and total backtests default to stored observed pregame forecasts; `--cohort=reconstruction` selects reconstructions, `--cohort=all` includes unverified history, and `--recompute` explicitly labels a current-model retrospective exercise. Pregame total comparisons require the frozen market total. API audit fields expose provenance and provisional input status. The CBB betting-value adapter withholds recommendations for provisional/missing statistical inputs or odds over 36 hours old. Existing probability-calibration artifacts cannot activate output for the new model version without a validation change.

#### WCBB metric admission and explicit season policy

New WCBB captures and legacy forecast writes require usable metrics for both teams. Missing rows, a zero or invalid completed-game sample, nonfinite net rating, or missing/nonpositive offensive efficiency, defensive efficiency or tempo hold the forecast. A team with no observed sample does not receive average efficiency or default Elo as a substitute for strength evidence. Minimum admission runs on the actual selected metric objects before arithmetic; the canonical builder also validates raw metrics before numeric snapshot conversion. A hold creates no new forecast, snapshot or market and does not rewrite an existing stored forecast.

The opt-in full-model `1.2.0` release freezes `wcbb-season-metrics-v1` in both its input contract and established-model configuration. It retains the `1.1.1` source-recovery behavior: requested-season metrics take precedence when usable and supported by complete paired source evidence. Explicit fallback is limited to the immediately previous season, observed by capture and calculated by capture/kickoff. An invalid or incompletely sourced current row may use a usable prior row only under the frozen recovery and fallback settings. A prior row is retained with its actual `record_season`; its presence does not certify complete current-season coverage.

Capture primes one source-evidence world under the release's frozen season filters and uses that same world for selected snapshot metrics and established-model arithmetic. Readiness uses the same release policy and filters. Policy and evidence scopes restore prior context on failure; later captures and different games load fresh evidence. Old `1.0.0`, `1.1.0` and `1.1.1` definition hashes and registration defaults remain unchanged, and pure replay of old stored outputs does not query current metrics. The stronger minimum admission applies when producing new forecasts, including through old active releases.

The new version is a draft candidate until the normal release process approves it. No stored forecast, active release, or deployment is changed by introducing this code. See the [release lifecycle guide](model-lifecycle.md#wcbb-missing-team-admission-and-the-120-candidate).

Sources: `app/Services/WCBB/Predictions/WcbbTeamMetricPolicy.php`, `WcbbSeasonMetricReleaseDefinition.php`, `WcbbInputSnapshotBuilder.php`, `WcbbCalculator.php`, `WcbbPregameInputReadiness.php`, and `app/Actions/WCBB/GeneratePrediction.php`.


### NFL and CFB prediction model

The shared model below is not a complete description of the NFL historical-Elo
forecast pipeline. For that path, use the September 21, 2026
[NFL formula reference](operations/nfl-prediction-formulas.md), covering all 18
steps from Elo through output/grading. Confirm behavior against the current
calculator and regression tests; the dated review ledger has been retired.

Source:
- `app/Actions/Sports/AbstractAmericanFootballPredictionGenerator.php`
- concrete classes:
  - `app/Actions/CFB/GeneratePrediction.php`

Spread:

```text
elo_diff = (home_elo + home_field_advantage) - away_elo
predicted_spread = elo_diff * points_per_elo
```

Then clamp to configured min/max spread.

Default total:

```text
predicted_total = configured_average_total
```

Each sport can extend or override this with more domain-specific logic.

### MLB prediction model

Source:
- `app/Actions/MLB/GeneratePrediction.php`

MLB combines team Elo and pitcher Elo.

Process:
- resolve team Elo
- resolve pitcher Elo with three-tier fallback:
  1. probable starter Elo
  2. likely-starter or recent team pitcher average
  3. league-average fallback
- derive a season-progress scale
- dynamically weight team Elo vs pitcher Elo
- apply home-field advantage
- convert combined Elo into spread and total
- blend in context adjustments
- apply injury adjustments
- apply probable-pitcher injury adjustments

The exact MLB spread/total conversions live in:
- `calculateSpread()`
- `calculateTotal()`

## Canonical pregame retirement boundary

Retiring mutable pregame writes does not equate the legacy and native calculators. Native generation continues through approved calculation releases and frozen input snapshots; legacy calculators remain for non-persisting previews and historical reconstruction. Both canonical pipeline and read switches must be enabled before active mutable writes are rejected.

MLB F3/F5 live feature construction reads pitcher Elo from the selected verified canonical input snapshot, while historical replay retains legacy provenance. Tabular shadow feature mapping uses frozen native team/pitcher/metric inputs and native primary markets; spread markets are converted from sportsbook home lines to home margins. Missing native inputs do not fall back to legacy snapshots. Native shadow observations carry exact prediction/run/input identifiers and cannot inherit a legacy artifact's betting approval.

NFL simulation residual fitting uses the same canonical release and model version, completed regular-season results mature before the as-of cutoff, and forecasts observed before kickoff. Legacy and native residual corpora are not combined. Minimum history, provisional-preview, integrity, and no-bet rules remain. A native forecast without a separately frozen pre-market basis cannot support that counterfactual.

## Live Prediction Updates

Live calculation formulas and rounding are unchanged. NBA, CBB, WNBA, WCBB, NFL, and MLB now append observations to `live_prediction_snapshots` through `LivePredictionStore`; CFB retains its existing specialized snapshot stream and no longer mirrors into legacy columns. Each observation records game state, calculator, selected pregame baseline, projection, and observation time. Identical observations are idempotent; delayed older observations do not displace newer state. Inactive or missing-baseline observations hide live fields without mutating pregame predictions.

The per-sport canonical read switch selects the pregame source. Canonical misses do not fall back to legacy forecasts; the baseline is pinned on the first live projection, and withdrawn native baselines fail closed. Existing legacy-mode pregame reads remain at the shared source boundary. Native pregame markets, approvals, and calculation runs stay immutable. Live projections do not grant betting approval. Historical legacy columns remain stored but are no longer the delivery source.

### Shared football live model

Source:
- `app/Actions/Sports/AbstractFootballUpdateLivePrediction.php`
- `app/Actions/NFL/CalculateLiveWinProbability.php`
- concrete live updaters:
  - `app/Actions/NFL/UpdateLivePrediction.php`
  - `app/Actions/CFB/UpdateLivePrediction.php`

Live win probability:
- convert current margin into a stronger signal as more time elapses
- blend that with pre-game log-odds

Formula shape:

```text
point_value = 0.02 + (0.15 * time_elapsed_fraction^2)
margin_adjustment = margin * point_value
pre_game_log_odds = log(p / (1 - p))
pre_game_weight = 1 - time_elapsed_fraction^0.5

combined_log_odds =
  (pre_game_log_odds * pre_game_weight)
  + margin_adjustment

live_probability = logistic(combined_log_odds)
```

Live spread:
- current margin
- remaining pre-game contribution
- pace-of-game margin projection
- regression back toward current margin

Live total:
- current scoring pace
- projected remaining scoring
- blend with pre-game total
- sport-specific upper bound

### Shared simple basketball live model

Source:
- `app/Actions/Sports/AbstractSimpleBasketballUpdateLivePrediction.php`
- concrete users:
  - `app/Actions/WNBA/UpdateLivePrediction.php`
  - `app/Actions/WCBB/UpdateLivePrediction.php`

The simple basketball live model uses the same structure as the football live updater, adapted to basketball game length.

### NBA and CBB advanced live models

Source:
- `app/Actions/NBA/UpdateLivePrediction.php`
- `app/Actions/CBB/UpdateLivePrediction.php`
- `app/Actions/Sports/AbstractAdvancedBasketballUpdateLivePrediction.php`

These use the same live-update pattern but add sport-specific possession and pacing logic beyond the simple model.

### MLB live model

Source:
- `app/Actions/MLB/UpdateLivePrediction.php`

MLB live logic is outs-based.

Live win probability:
- compute outs remaining
- increase run leverage as the game gets later
- double leverage in late bottom-inning walk-off style spots
- blend current margin adjustment with pre-game log-odds

Live spread:
- blend current margin with remaining pre-game expectation
- regress harder to actual margin late

Live total:
- project from runs-per-out pace
- blend with remaining pre-game expectation
- clamp to a bounded MLB range

## Betting Value

Source:
- `app/Actions/Sports/AbstractLineBasedCalculateBettingValue.php`
- `app/Actions/Sports/Concerns/InteractsWithBettingMarkets.php`
- sport-specific entry points such as:
  - `app/Actions/NBA/CalculateBettingValue.php`
  - `app/Actions/NFL/CalculateBettingValue.php`
  - `app/Actions/CBB/CalculateBettingValue.php`

Markets analyzed:
- spreads
- totals
- moneyline

### Spread edge

```text
edge = abs(model_spread - market_spread_in_model_convention)
```

Recommendation only triggers if edge exceeds the configured threshold.

Spread confidence:

```text
confidence = min(95, 50 + edge * 4)
```

### Total edge

```text
edge = abs(predicted_total - market_total)
confidence = min(95, 50 + edge * 5)
```

### Moneyline edge

Implied probability from American odds:

```text
if odds > 0:
  implied = 100 / (odds + 100)
else:
  implied = abs(odds) / (abs(odds) + 100)
```

Edge:

```text
edge = model_probability - implied_probability
```

Kelly bet sizing:

```text
decimal_odds =
  (odds / 100) + 1      if odds > 0
  (100 / abs(odds)) + 1 if odds < 0

kelly = ((probability * decimal_odds) - 1) / (decimal_odds - 1)
bet_size = kelly * fraction
```

Moneyline confidence:

```text
confidence = min(95, 50 + ((edge / threshold) * 7))
```

## Validation and Evaluation

### Metric validation ranges

Source:
- `app/Services/MetricValidator.php`

The validator applies sanity ranges per sport, for example:
- NFL offensive/defensive ratings
- basketball offensive/defensive efficiency ranges
- MLB rating / ERA / batting average ranges

This is a guardrail, not the metric source.

### Prediction evaluation

Source:
- `app/Services/Predictions/PredictionEvaluationRecorder.php`

Recorded errors include:
- absolute win probability error
- Brier score
- log loss
- spread/total error fields when available

Formulas:

```text
probability_error = abs(actual_home_win - predicted_probability)
brier_score = (actual_home_win - predicted_probability)^2
log_loss = -[y*log(p) + (1-y)*log(1-p)]
```

## External Rating Inputs

### CFB external data

Source:
- `app/Services/CollegeFootballData/CollegeFootballDataService.php`

Used external inputs:
- WEPA team season data
- FPI ratings

These are not calculated locally; the app maps them and blends them into CFB ratings.

## Per-Sport Config Keys And Coefficients

This section lists the main config keys that directly change model output. It is not every config key in the repo; it is the coefficient set that materially changes calculations documented above.

### NBA

Source:
- `config/nba.php`

| Area | Keys |
| --- | --- |
| Team metrics | `possession_coefficient` |
| Elo | `elo.default`, `elo.base_k_factor`, `elo.playoff_multiplier`, `elo.home_court_advantage`, `elo.margin_multipliers.*` |
| Spread model | `prediction.elo_to_spread_divisor`, `prediction.elo_weight`, `prediction.efficiency_weight`, `prediction.form_weight`, `prediction.home_court_points`, `prediction.home_away_split_weight`, `prediction.turnover_diff_weight`, `prediction.rebound_margin_weight`, `prediction.rest_day_adjustment`, `prediction.back_to_back_penalty`, `prediction.recent_spread_weight`, `prediction.fatigue_spread_weight`, `prediction.injury_spread_weight` |
| Total model | `prediction.average_pace`, `prediction.default_efficiency`, `prediction.total_recent_efficiency_weight`, `prediction.total_venue_efficiency_weight`, `prediction.total_season_tempo_regression_weight`, `prediction.total_recent_tempo_regression_weight`, `prediction.total_calibration.*`, `prediction.recent_total_weight`, `prediction.fatigue_total_weight`, `prediction.injury_total_weight` |
| Win probability | `prediction.spread_to_probability_coefficient` |
| Market blend | `prediction.vegas_weight`, `prediction.model_weight_with_vegas` |
| Injury model | `prediction.injury_out_spread_penalty`, `prediction.injury_questionable_spread_penalty`, `prediction.injury_out_total_penalty`, `prediction.injury_questionable_total_penalty`, `prediction.injury_epa_*`, `prediction.depth_chart.*` |
| True EPA | `prediction.true_epa.*` |
| Betting | `betting.edge_thresholds.*`, `betting.kelly.*` |

### WNBA

Source:
- `config/wnba.php`

| Area | Keys |
| --- | --- |
| Team metrics | `possession_coefficient` |
| Elo | `elo.default`, `elo.base_k_factor`, `elo.playoff_multiplier`, `elo.home_court_advantage`, `elo.margin_multipliers.*` |
| Prediction | `prediction.elo_to_spread_divisor`, `prediction.average_pace`, `prediction.default_efficiency`, `prediction.total_tempo_regression_weight`, `prediction.spread_to_probability_coefficient`, `prediction.confidence.*` |
| Injury model | `prediction.injury_out_spread_penalty`, `prediction.injury_questionable_spread_penalty`, `prediction.injury_out_total_penalty`, `prediction.injury_questionable_total_penalty`, `prediction.injury_epa_*` |

### CBB

Source:
- `config/cbb.php`

| Area | Keys |
| --- | --- |
| Team metrics | `metrics.minimum_games`, `metrics.possession_coefficient`, `metrics.rolling_window_size`, `metrics.max_adjustment_iterations`, `metrics.adjustment_convergence_threshold`, `metrics.adjustment_damping_factor`, `normalization_baseline` |
| Elo | `elo.default`, `elo.base_k_factor`, `elo.playoff_multiplier`, `elo.home_court_advantage`, `elo.margin_multipliers.*`, `elo.sos_adjustment.*` |
| Spread model | `prediction.elo_to_spread_divisor`, `prediction.elo_weight`, `prediction.efficiency_weight`, `prediction.form_weight`, `prediction.home_court_points`, `prediction.home_away_split_weight`, `prediction.turnover_diff_weight`, `prediction.rebound_margin_weight`, `prediction.rest_day_adjustment`, `prediction.back_to_back_penalty` |
| Total model | `prediction.average_pace`, `prediction.default_efficiency`, `prediction.total_recent_efficiency_weight`, `prediction.total_venue_efficiency_weight`, `prediction.total_season_tempo_regression_weight`, `prediction.total_recent_tempo_regression_weight`, `prediction.total_factor_weights.*`, `prediction.total_calibration.*` |
| Win probability | `prediction.spread_to_probability_coefficient`, `prediction.win_probability_calibration.*` |
| Market blend | `prediction.vegas_weight`, `prediction.model_weight_with_vegas` |
| Injury model | `prediction.injury_out_spread_penalty`, `prediction.injury_questionable_spread_penalty`, `prediction.injury_out_total_penalty`, `prediction.injury_questionable_total_penalty`, `prediction.injury_epa_*` |
| True EPA and live possession | `prediction.true_epa.*`, `prediction.live_possession.*` |
| Betting | `betting.edge_thresholds.*`, `betting.filters.*`, `betting.kelly.*` |
| Tournament forecast | `tournament_forecast.selection_weights.*`, `tournament_forecast.champion_weights.*` and related simulation keys |

### WCBB

Source:
- `config/wcbb.php`

| Area | Keys |
| --- | --- |
| Team metrics | `metrics.minimum_games`, `metrics.possession_coefficient`, `metrics.rolling_window_size`, `metrics.max_adjustment_iterations`, `metrics.adjustment_convergence_threshold`, `metrics.adjustment_damping_factor`, `normalization_baseline` |
| Elo | `elo.default`, `elo.base_k_factor`, `elo.playoff_multiplier`, `elo.home_court_advantage`, `elo.margin_multipliers.*` |
| Prediction | `prediction.elo_to_spread_divisor`, `prediction.average_pace`, `prediction.default_efficiency`, `prediction.elo_weight`, `prediction.efficiency_weight`, `prediction.form_weight`, `prediction.spread_to_probability_coefficient`, `prediction.home_court_points`, `prediction.home_away_split_weight`, `prediction.turnover_diff_weight`, `prediction.rebound_margin_weight`, `prediction.total_season_tempo_regression_weight`, `prediction.total_recent_tempo_regression_weight`, `prediction.vegas_weight`, `prediction.model_weight_with_vegas`, `prediction.win_probability_calibration.*` |
| Injury model | `prediction.injury_out_spread_penalty`, `prediction.injury_questionable_spread_penalty`, `prediction.injury_out_total_penalty`, `prediction.injury_questionable_total_penalty`, `prediction.injury_epa_*` |
| True EPA | `prediction.true_epa.*` |

### NFL

Source:
- `config/nfl.php`

| Area | Keys |
| --- | --- |
| Elo | `elo.default_rating`, `elo.base_k_factor`, `elo.home_field_advantage`, `elo.playoff_multiplier`, `elo.recency_multiplier`, `elo.recency_weeks`, `elo.mov_coefficient`, `elo.max_mov_multiplier` |
| Prediction | `predictions.points_per_elo`, `predictions.max_spread`, `predictions.min_spread`, `predictions.average_total` |
| Injury model | `predictions.injury_out_spread_penalty`, `predictions.injury_questionable_spread_penalty`, `predictions.injury_out_total_penalty`, `predictions.injury_questionable_total_penalty`, `predictions.depth_chart.*` |
| True EPA | `predictions.true_epa.*` |
| Betting | `betting.edge_thresholds.*`, `betting.kelly.*` |

### CFB

Source:
- `config/cfb.php`

| Area | Keys |
| --- | --- |
| Elo | `elo.default_rating`, `elo.offseason_regression_factor`, `elo.base_k_factor`, `elo.home_field_advantage`, `elo.playoff_multiplier`, `elo.recency_multiplier`, `elo.recency_weeks`, `elo.mov_coefficient`, `elo.max_mov_multiplier` |
| Prediction | `predictions.points_per_elo`, `predictions.max_spread`, `predictions.min_spread`, `predictions.average_total`, `predictions.min_total`, `predictions.max_total`, `predictions.fpi_spread_weight`, `predictions.wepa_spread_weight`, `predictions.efficiency_spread_weight`, `predictions.wepa_total_offense_weight`, `predictions.wepa_total_defense_weight`, `predictions.fpi_total_weight`, `predictions.use_previous_season_metrics_fallback`, `predictions.model_version`, `predictions.confidence.*` |
| Injury model | `predictions.injury_out_spread_penalty`, `predictions.injury_questionable_spread_penalty`, `predictions.injury_out_total_penalty`, `predictions.injury_questionable_total_penalty` |

### MLB

Source:
- `config/mlb.php`

| Area | Keys |
| --- | --- |
| Filtering | `season.analytics_types` |
| Elo | `elo.default_rating`, `elo.base_k_factor`, `elo.playoff_multiplier`, `elo.home_field_advantage`, `elo.team_weight`, `elo.pitcher_weight`, `elo.recent_starts_limit`, `elo.average_runs_per_game`, `elo.team_regression_factor`, `elo.pitcher_regression_factor`, `elo.pitcher_k_factor`, `elo.pitcher_margin_dampening`, `elo.pitcher_home_field_advantage`, `elo.margin_multipliers.*` |
| Team metrics | `metrics.offensive_rating` (baseline/bounds, league RPG/OPS/HRG references and `runs_per_game_weight` / `ops_weight` / `home_run_rate_weight`), `metrics.pitching_rating` (baseline/bounds, league references and `runs_allowed_weight` / `era_weight` / `whip_weight` / `k_minus_walk_weight` / `home_runs_allowed_weight`), `metrics.defensive_rating.fielding_pct_multiplier`, `metrics.defensive_rating.errors_multiplier` |
| Prediction | `prediction.use_previous_season_metrics_fallback`, `prediction.spread_to_probability_coefficient`, `prediction.elo_diff_to_spread_divisor`, `prediction.total_model.base_runs`, `prediction.total_model.average_elo_baseline`, `prediction.total_model.average_elo_divisor`, `prediction.early_season.*` |
| Injury model | `prediction.injury_out_spread_penalty`, `prediction.injury_questionable_spread_penalty`, `prediction.injury_out_total_penalty`, `prediction.injury_questionable_total_penalty`, `prediction.probable_pitcher_out_spread_penalty`, `prediction.probable_pitcher_questionable_spread_penalty`, `prediction.probable_pitcher_out_total_boost`, `prediction.probable_pitcher_questionable_total_boost`, `prediction.depth_chart.*` |
| Forecasting | `playoff_forecast.regression.*`, `playoff_forecast.selection_weights.*` and related playoff forecast keys |

## Metric Column Map

This section maps persisted team-metric columns to their formula family and owning code. Where a column is a simple persisted snapshot of another calculation, the formula column references that upstream function rather than repeating the whole equation.

### NBA and WNBA team metrics

Source:
- `app/Actions/Sports/AbstractProfessionalBasketballCalculateTeamMetrics.php`

| Column | Formula / meaning | Source |
| --- | --- | --- |
| `wins`, `losses` | Win-loss record from completed games | `calculateWinLossRecord()` in `app/Concerns/FiltersTeamGames.php` |
| `offensive_efficiency` | `(total_points / total_possessions) * 100` | `calculateOffensiveEfficiency()` |
| `defensive_efficiency` | `(opponent_points / opponent_possessions) * 100` | `calculateDefensiveEfficiency()` |
| `net_rating` | `offensive_efficiency - defensive_efficiency` | `execute()` |
| `tempo` | `total_possessions / games_played` | `calculateTempo()` |
| `strength_of_schedule` | Average opponent pre-game Elo | `calculateStrengthOfSchedule()` in `app/Concerns/FiltersTeamGames.php` |
| `recent_form_rating` | Weighted recent scoring-margin form metric | `calculateRecentFormRating()` in `app/Concerns/FiltersTeamGames.php` |
| `injury_adjusted_team_rating` | Elo-style team rating after injury weighting | `calculateInjuryAdjustedTeamRating()` in `app/Concerns/FiltersTeamGames.php` |
| `injury_total_adjustment` | Team total-scoring adjustment from injuries | `calculateInjuryAdjustedTotalAdjustment()` in `app/Concerns/FiltersTeamGames.php` |
| `rest_travel_fatigue` | Rest/travel heuristic from schedule spacing and away sequence | `calculateRestTravelFatigue()` in `app/Concerns/FiltersTeamGames.php` |
| `offensive_true_epa_per_play` | Team offensive true EPA per play, if enabled | `calculateTeamTrueEpaMetrics()` in `app/Actions/Sports/Concerns/CalculatesTeamTrueEpaFromPlays.php` |
| `defensive_true_epa_per_play` | Team defensive true EPA per play, if enabled | same as above |
| `net_true_epa_per_play` | `offensive_true_epa_per_play - defensive_true_epa_per_play` in the EPA helper output | same as above |
| `calculation_date` | Date stamp of metric refresh | `execute()` |

Shared possession estimate used by the efficiency and tempo columns:

```text
possessions = FGA - ORB + TO + (possession_coefficient * FTA)
```

### CBB and WCBB team metrics

Source:
- `app/Actions/Sports/AbstractCollegeBasketballCalculateTeamMetrics.php`
- `app/Services/OpponentAdjustmentCalculator.php`

| Column | Formula / meaning | Source |
| --- | --- | --- |
| `wins`, `losses` | Win-loss record from completed games | `calculateWinLossRecord()` in `app/Concerns/FiltersTeamGames.php` |
| `offensive_efficiency` | `(total_points / total_possessions) * 100` | `calculateOffensiveEfficiency()` |
| `defensive_efficiency` | `(opponent_points / opponent_possessions) * 100` | `calculateDefensiveEfficiency()` |
| `net_rating` | `offensive_efficiency - defensive_efficiency` | `execute()` |
| `tempo` | `total_possessions / games_played` | `calculateTempo()` |
| `strength_of_schedule` | Average opponent pre-game Elo | `calculateStrengthOfSchedule()` in `app/Concerns/FiltersTeamGames.php` |
| `recent_form_rating` | Weighted recent scoring-margin form metric | `calculateRecentFormRating()` in `app/Concerns/FiltersTeamGames.php` |
| `injury_adjusted_team_rating` | Elo-style team rating after injury weighting | `calculateInjuryAdjustedTeamRating()` in `app/Concerns/FiltersTeamGames.php` |
| `injury_total_adjustment` | Team total-scoring adjustment from injuries | `calculateInjuryAdjustedTotalAdjustment()` in `app/Concerns/FiltersTeamGames.php` |
| `rest_travel_fatigue` | Rest/travel heuristic from schedule spacing and away sequence | `calculateRestTravelFatigue()` in `app/Concerns/FiltersTeamGames.php` |
| `games_played` | Count of completed games used in the calculation | `execute()` |
| `meets_minimum` | `games_played >= config('{sport}.metrics.minimum_games')` | `execute()` |
| `possession_coefficient` | Persisted config snapshot for possession estimation | `execute()` |
| `rolling_offensive_efficiency` | Offensive efficiency over the last `rolling_window_size` games | `calculateRollingMetrics()` |
| `rolling_defensive_efficiency` | Defensive efficiency over the last `rolling_window_size` games | `calculateRollingMetrics()` |
| `rolling_net_rating` | `rolling_offensive_efficiency - rolling_defensive_efficiency` | `calculateRollingMetrics()` |
| `rolling_tempo` | Tempo over the last `rolling_window_size` games | `calculateRollingMetrics()` |
| `rolling_games_count` | Number of games in the rolling window actually used | `calculateRollingMetrics()` |
| `home_offensive_efficiency` | Offensive efficiency in home games only | `calculateHomeAwayMetrics()` |
| `home_defensive_efficiency` | Defensive efficiency in home games only | `calculateHomeAwayMetrics()` |
| `away_offensive_efficiency` | Offensive efficiency in away games only | `calculateHomeAwayMetrics()` |
| `away_defensive_efficiency` | Defensive efficiency in away games only | `calculateHomeAwayMetrics()` |
| `home_games` | Count of home games in split calculation | `calculateHomeAwayMetrics()` |
| `away_games` | Count of away games in split calculation | `calculateHomeAwayMetrics()` |
| `adj_offensive_efficiency` | Iterative opponent-adjusted offense, normalized to baseline | `OpponentAdjustmentCalculator::persistAdjustedMetrics()` |
| `adj_defensive_efficiency` | Iterative opponent-adjusted defense, normalized to baseline | same as above |
| `adj_net_rating` | `adj_offensive_efficiency - adj_defensive_efficiency` | same as above |
| `adj_tempo` | Opponent-adjusted tempo after iterative normalization | same as above |
| `iteration_count` | Iterations recorded for the opponent-adjustment run | `OpponentAdjustmentCalculator::setIterationCount()` |
| `offensive_true_epa_per_play` | Team offensive true EPA per play | `calculateTeamTrueEpaMetrics()` |
| `defensive_true_epa_per_play` | Team defensive true EPA per play | same as above |
| `net_true_epa_per_play` | Net true EPA per play | same as above |
| `calculation_date` | Date stamp of metric refresh | `execute()` |

Shared possession estimate used by the college basketball efficiency and tempo columns:

```text
possessions = FGA - ORB + TO + (possession_coefficient * FTA)
```

Opponent-adjusted per-game transforms:

```text
adjusted_off_eff = raw_off_eff * (league_avg_def / opponent_current_def)
adjusted_def_eff = raw_def_eff * (league_avg_off / opponent_current_off)
adjusted_tempo   = raw_possessions * (league_avg_tempo / opponent_current_tempo)
```

### NFL team metrics

Source:
- `app/Actions/NFL/CalculateTeamMetrics.php`
- `app/Actions/Sports/Concerns/CalculatesGridironTeamMetrics.php`

| Column | Formula / meaning | Source |
| --- | --- | --- |
| `wins`, `losses` | Win-loss record from completed games | `calculateWinLossRecord()` in `app/Concerns/FiltersTeamGames.php` |
| `offensive_rating` | `points_per_game` | `execute()` |
| `defensive_rating` | `points_allowed_per_game` | `execute()` |
| `net_rating` | `offensive_rating - defensive_rating` | `execute()` |
| `points_per_game` | Average points scored | `calculateAverage()` |
| `points_allowed_per_game` | Average points allowed | `calculateAverage()` |
| `yards_per_game` | Average offensive yards | `calculateAverageYards()` |
| `yards_allowed_per_game` | Average defensive yards allowed | `calculateAverageYards()` |
| `passing_yards_per_game` | Average passing yards | `calculateAveragePassingYards()` |
| `rushing_yards_per_game` | Average rushing yards | `calculateAverageRushingYards()` |
| `turnover_differential` | `(opp_int + opp_fumbles_lost - team_int - team_fumbles_lost) / games_played` | `calculateTurnoverDifferential()` |
| `strength_of_schedule` | Average opponent pre-game Elo | `calculateStrengthOfSchedule()` in `app/Concerns/FiltersTeamGames.php` |
| `recent_form_rating` | Weighted recent scoring-margin form metric | `calculateRecentFormRating()` in `app/Concerns/FiltersTeamGames.php` |
| `injury_adjusted_team_rating` | Elo-style team rating after injury weighting | `calculateInjuryAdjustedTeamRating()` in `app/Concerns/FiltersTeamGames.php` |
| `injury_total_adjustment` | Team total-scoring adjustment from injuries | `calculateInjuryAdjustedTotalAdjustment()` in `app/Concerns/FiltersTeamGames.php` |
| `rest_travel_fatigue` | Rest/travel heuristic from schedule spacing and away sequence | `calculateRestTravelFatigue()` in `app/Concerns/FiltersTeamGames.php` |
| `predictive_rating` | `(net_rating * 0.65) + (recent_form_rating * 0.25) + (turnover_differential * 0.75) + ((season_sos - league_average_elo) / 25)` | `calculatePredictiveRating()` |
| `home_rating`, `away_rating` | Average scoring margin split by venue | `averageFromContexts()` over `margin` |
| `home_advantage_rating` | `home_rating - away_rating` | `execute()` |
| `future_strength_of_schedule` | Average opponent Elo over remaining schedule | `calculateFutureStrengthOfSchedule()` |
| `season_strength_of_schedule` | Same season-wide SOS used in base metrics | `execute()` |
| `strength_of_schedule_basic` | Simplified average opponent-strength context score | `calculateBasicStrengthOfSchedule()` |
| `in_division_strength_of_schedule` | Average opponent Elo in division games | `averageFromContexts()` |
| `non_division_strength_of_schedule` | Average opponent Elo in non-division games | `averageFromContexts()` |
| `last_5_rating`, `last_10_rating` | Average margin over last 5 or 10 games | `recentWindowMargin()` |
| `in_division_rating`, `non_division_rating` | Average margin in division or non-division games | `averageFromContexts()` |
| `luck_rating` | Record over/under-performance versus point differential expectation | `calculateLuckRating()` |
| `consistency_rating` | Margin-volatility consistency score | `calculateConsistencyRating()` |
| `vs_1_to_5_rating`, `vs_6_to_10_rating`, `vs_11_to_16_rating`, `vs_17_to_22_rating`, `vs_23_to_32_rating` | Average margin versus opponent Elo-rank bucket | `averageMarginForRankBucket()` |
| `first_half_rating`, `second_half_rating` | Average first-half and second-half margin | `averageFromContexts()` with split half margins |
| `offensive_true_epa_per_play` | Team offensive true EPA per play | `calculateTeamTrueEpaMetrics()` |
| `defensive_true_epa_per_play` | Team defensive true EPA per play | same as above |
| `net_true_epa_per_play` | Net true EPA per play | same as above |
| `calculation_date` | Date stamp of metric refresh | `execute()` |

### CFB team metrics

Source:
- `app/Actions/CFB/CalculateTeamMetrics.php`
- `app/Actions/Sports/Concerns/CalculatesGridironTeamMetrics.php`
- `app/Services/CollegeFootballData/CollegeFootballDataService.php`

| Column | Formula / meaning | Source |
| --- | --- | --- |
| `wins`, `losses` | Win-loss record from completed games, or `0/0` preseason seed row | `calculateWinLossRecord()` / `buildPreseasonMetric()` |
| `fpi` | Latest imported FPI rating for team and season | `latestFpiForTeam()` |
| `offensive_rating` | `points_per_game` | `execute()` |
| `defensive_rating` | `points_allowed_per_game` | `execute()` |
| `net_rating` | `offensive_rating - defensive_rating` | `execute()` |
| `points_per_game`, `points_allowed_per_game` | Average points scored / allowed | `calculateAverage()` |
| `yards_per_game`, `yards_allowed_per_game` | Average yards gained / allowed | `calculateAverageYards()` |
| `passing_yards_per_game`, `rushing_yards_per_game` | Average passing / rushing yards | `calculateAveragePassingYards()`, `calculateAverageRushingYards()` |
| `turnover_differential` | Shared gridiron turnover differential formula | `calculateTurnoverDifferential()` |
| `strength_of_schedule` | Average opponent pre-game Elo | `calculateStrengthOfSchedule()` in `app/Concerns/FiltersTeamGames.php` |
| `recent_form_rating` | Weighted recent scoring-margin form metric | `calculateRecentFormRating()` in `app/Concerns/FiltersTeamGames.php` |
| `injury_adjusted_team_rating` | Elo-style team rating after injury weighting | `calculateInjuryAdjustedTeamRating()` in `app/Concerns/FiltersTeamGames.php` |
| `injury_total_adjustment` | Team total-scoring adjustment from injuries | `calculateInjuryAdjustedTotalAdjustment()` in `app/Concerns/FiltersTeamGames.php` |
| `rest_travel_fatigue` | Rest/travel heuristic from schedule spacing and away sequence | `calculateRestTravelFatigue()` in `app/Concerns/FiltersTeamGames.php` |
| `cfbd_wepa_offense`, `cfbd_wepa_defense` | Imported WEPA offense / defense values | `wepaForTeam()` |
| `cfbd_wepa_net` | Imported or derived `offense - defense` WEPA net | `wepaForTeam()` |
| `cfbd_wepa_payload` | Raw WEPA payload snapshot from CFBD | `wepaForTeam()` |
| `power_rating` | `(min(18, net_rating) * 0.400) + (((strength_of_schedule ?? 1500) - 1500) * 0.020) + (recent_form_rating * 0.180) + (fpi * 0.150) + (wepa_net * 4.000)` | `calculatePowerRating()` |
| `resume_rating` | Composite resume score from win pct, SOS, game quality, location, titles, and penalties | `calculateResumeRating()` |
| `cfp_rating` | Normalized blend of power and resume ratings | `calculateCfpRating()` |
| `offensive_true_epa_per_play` | Team offensive true EPA per play | `calculateTeamTrueEpaMetrics()` |
| `defensive_true_epa_per_play` | Team defensive true EPA per play | same as above |
| `net_true_epa_per_play` | Net true EPA per play | same as above |
| `calculation_date` | Date stamp of metric refresh | `persistMetric()` |

### MLB team metrics

Source:
- `app/Actions/MLB/CalculateTeamMetrics.php`

| Column | Formula / meaning | Source |
| --- | --- | --- |
| `wins`, `losses` | Win-loss record from completed games | `calculateWinLossRecord()` in `app/Concerns/FiltersTeamGames.php` |
| `offensive_rating` | 100-centered runs/game, OPS and HR/game deviations; default equation in [MLB team metrics](#mlb-team-metrics) | `calculateOffensiveRating()` |
| `pitching_rating` | 100-centered runs-allowed, ERA, WHIP, K-minus-walk and HR-allowed deviations; default equation [above](#mlb-team-metrics) | `calculatePitchingRating()` |
| `defensive_rating` | `(fielding_pct * fielding_pct_multiplier) + putouts_per_game + assists_per_game - (errors_per_game * errors_multiplier)` | `calculateDefensiveRating()` |
| `runs_per_game` | Average runs scored | `calculateRunsPerGame()` |
| `runs_allowed_per_game` | Average runs allowed | `calculateRunsAllowedPerGame()` |
| `run_differential_per_game` | `runs_per_game - runs_allowed_per_game` | `execute()` |
| `home_runs_per_game` | Average home runs | `calculateHomeRunsPerGame()` |
| `batting_average` | `hits / at_bats` | `calculateBattingAverage()` |
| `on_base_percentage` | OBP from hits, walks, hit by pitch, and at-bats / plate components | `calculateOnBasePercentage()` |
| `slugging_percentage` | `total_bases / at_bats` | `calculateSluggingPercentage()` |
| `ops` | `on_base_percentage + slugging_percentage` | `execute()` |
| `team_era` | `(earned_runs / innings_pitched) * 9` | `calculateTeamEra()` |
| `strikeouts_pitched_per_game` | Average pitching strikeouts | `calculateStrikeoutsPitchedPerGame()` |
| `whip` | `(walks_allowed + hits_allowed) / innings_pitched` | `calculateWhip()` |
| `strength_of_schedule` | Average opponent pre-game Elo | `calculateStrengthOfSchedule()` in `app/Concerns/FiltersTeamGames.php` |
| `recent_form_rating` | Weighted recent scoring-margin form metric | `calculateRecentFormRating()` in `app/Concerns/FiltersTeamGames.php` |
| `injury_adjusted_team_rating` | Elo-style team rating after injury weighting | `calculateInjuryAdjustedTeamRating()` in `app/Concerns/FiltersTeamGames.php` |
| `injury_total_adjustment` | Team total-scoring adjustment from injuries | `calculateInjuryAdjustedTotalAdjustment()` in `app/Concerns/FiltersTeamGames.php` |
| `rest_travel_fatigue` | Rest/travel heuristic from schedule spacing and travel | `calculateRestTravelFatigue()` in `app/Concerns/FiltersTeamGames.php` |
| `season_type` | Regular / postseason analytics scope used for the row | `resolveMetricSeasonType()` |
| `calculation_date` | Date stamp of metric refresh | `execute()` |

## Related Files

Useful files when extending or auditing calculations:
- `app/Services/MetricValidator.php`
- `app/Services/Predictions/PredictionFeatureSnapshotRecorder.php`
- `app/Services/Predictions/PredictionEvaluationRecorder.php`
- `app/Services/PlayerStats/NbaPlayerEpaCalculator.php`
- `app/Services/PlayerStats/NflPlayerEpaCalculator.php`
- `app/Services/NBA/TrueEpaCalculator.php`
- `app/Services/NFL/TrueEpaCalculator.php`
- `app/Services/CFB/TrueEpaCalculator.php`

## Maintenance Note

When you change a formula:
- update this document
- update or add tests near the owning action/service
- keep config-driven coefficients documented in the relevant `config/{sport}.php` file


## CFB paired forecast candidates

Release 1.8.0 retains the independent projection and freezes a separate `comparison_forecasts` suite. The opponent-adjusted total candidate learns league scoring from prior/current season final results available at capture, uses fixed four-game regularization for offense and defense, and gives prior-season games half weight. It requires 100 distinct history games; missing teams/history remain unavailable. Possession effects are not imputed. Result ratings use exactly the same frozen history; the market blend uses a fixed 50% weight on matched stored sportsbook contracts. None is automatically promoted or treated as an approved bet.

`cfb:review-model-candidates` reports identical-game comparisons per market and release, paired mean errors/uncertainty, direction settlements at frozen quote prices, and release-specific whole-date probability holdouts. Historical replay is distinguished from prospectively frozen candidates. CFB grading now appends versioned `canonical-cfb-candidates-v1` evaluations containing exact quote identity, selected side, price, result, and tracking-only unit profit. Earlier grades and forecasts remain immutable. Raw win estimates are not exposed as confidence percentages; calibrated probability and bet approval require separate evidence.


### CFB final forecast coordination (release 1.9.0)

`CfbForecastCoordinator` produces the published forecast from the frozen primary and results-based comparisons. Margin and total weights are selected separately on earlier compatible games using mean absolute error, without a price or profitability objective. The initial policy retains zero alternative-model weight because alternatives did not improve the training sample. Market weight is limited to 10%, with a maximum one-point margin adjustment and two-point total adjustment. Market data cannot reverse the independent winner or decide an independent tie. Missing or stale paired quotes leave the independent forecast unchanged.

Market-dependent football rules (spread thresholds, ATS cover rates, and over/under rates) are removed and the original independent coefficients and caps reaggregated before combination. External FPI assumptions and pre-snapshot Elo history remain indirect effects. The original primary projection, model disagreement, removed rules, effective weights, exact quote IDs, and final projection are frozen in `forecast_coordination`; all normal game-page, board, and dashboard consumers continue reading the same canonical final market fields. Unsupported primary families retain their original forecast. Signal residual training explicitly excludes this final coordination stage to avoid applying market adjustments twice.

The policy is frozen in `config/cfb_forecast_coordination.php` and then in its calculation release; it checks formula identity, policy identity, availability at capture, and the evaluated scope. Historical forecasts are never rewritten. The initial evaluation used 68 earlier complete cases and 49 later games. Its winner-preservation rule was revised after inspecting the first candidate, so reported improvements are exploratory historical results, not an untouched or prospective validation. Win estimates remain uncalibrated. `cfb:evaluate-forecast-coordination` is a local-file evaluation command and does not generate predictions, call providers, change release settings, or modify approval statuses.


### CFB efficiency challenger and postgame diagnostics

Newly trained possession artifacts use `cfb-efficiency-context-v2`. The existing pass/rush EPA, success, explosive-play and sack estimates feed the opponent-adjusted drive scorer; pace now includes both teams. Success uses 50%/70%/100% of required yards by down; explosives use 20 passing or 10 rushing yards. Venue effects are fitted separately for the home and visiting offense and excluded on neutral fields. Frozen original personnel/weather observations can enter learned context terms only with at least 20 observed team-games and variation; missing injury records are unknown, not a healthy-roster assertion. Market-dependent catalog rules are excluded. Legacy artifacts retain their original inference policy.

Drive normalizer v5 ignores changing provider drive references within an otherwise continuous possession. Football transitions determine boundaries, preventing reference changes from inflating possession counts. Prior normalized records must be rebuilt before v5 exports; source revisions and scoring reconciliation remain mandatory.

`cfb:export-scoring-training` supports an explicit completed test window using `--test-from` and `--test-until`, each Monday 00:00 UTC, exclusive at the end and before `--as-of`. This allows current-season held-out weeks with earlier-season training without calling a partial year a complete-season holdout. Selection, calibration and test periods remain separate. Current-game venue fallback is explicitly retrospective metadata; source availability includes the game record update.

`cfb:report-postgame-expectancy` reads an immutable artifact and hashed dataset manifest. It conditions a separately fitted historical drive-scoring model on observed regulation success, explosiveness, yards per play, sacks and drive length. It excludes target final scores, direct turnover inputs, EPA, and target membership in training. Regulation ties receive half credit. Missing play evidence produces an exclusion. This is an uncalibrated postgame diagnostic: observed drive count and efficiency retain indirect turnover and game-state effects, and it does not model special teams separately. Reports do not change predictions or approval status.

These additions do not promote the challenger. The registered artifact must still pass the existing historical and prospective forecast gates before replacing the released baseline.


Scoring-model hyperparameters are selected on regulation-score energy with at least 50 evaluated games and 80% coverage. This prevents sparse deep-overtime history from restricting selection to a few blowouts. Full final-score distributions remain the target for later calibration and testing. Manifests may set explicit `selection_from` and `calibration_from` Monday UTC boundaries, strictly before `test_from`, so current-season efficiency can be represented in the fit and calibration periods. Cross-season decay is fixed at 1.0 unless at least two earlier training seasons each supply 20 games; an unidentifiable one-season decay is not described as learned.

CFB EPA calculation reads and updates only the accepted play revision, applies reconciled scoring, and holds completion if that revision changes during calculation. Existing play rows are updated in bounded parameterized batches; missing IDs and other revisions are never inserted or updated. Scheduled normalization also fingerprints the prior-season EPA baseline revision, so a new baseline is applied before subsequent metrics and forecast generation.

The scoring challenger freezes its selected `fpi_weight` and exposes it through the CFB game-page resource. The card shows both FPI and efficiency shares explicitly, including a 100% FPI selection; fitting EPA components alone is not described as evidence that they improved the selected forecast. Independent-component comparisons are read-only previews with the same coefficients, calibration and inputs, and do not change production settings or approval status.


### Source-aware trend model context

`TrendForecastSource` supplies the existing trend collectors with selected canonical primary margins/totals and frozen home/away Elo after each sport's canonical read cutover. Native margins are normalized to home-minus-away; legacy mode retains the prior trend conventions, including NFL's home-minus-away interpretation and the other existing legacy handicap interpretations. Model comparisons remain comparisons against forecasts, not market ATS records or calibrated betting edges.

Native model context requires the shared verified pregame-input checks, publication strictly before the source game's kickoff, and any supplied evidence cutoff. Withdrawn or ineligible canonical revisions do not fall back to legacy values. NFL profiles retain the legacy rule that a prediction updated at or after its own kickoff or the target cutoff is excluded. These guards affect model/Elo context only; observed final scores, team-stat coverage, season windows, ties, ranks and comparison samples retain their existing calculations.

### CFB replacement-quarterback impact (release 1.11.0)

Frozen `quarterback_replacement` evidence links stored QB identities to explicit passer/rusher participants in accepted play revisions. It includes only completed games before kickoff and data/EPA/acceptance timestamps available at capture. Non-QB trick plays, kneels, spikes, penalties and second-half plays with a 21-point margin are excluded. Previous-season plays receive half weight. Prior-school history follows the same canonical QB identity, while the baseline uses only the current team's current-season plays. An absent last-observed QB requires a unique observed backup without a recorded absence; missing injury coverage does not certify the backup healthy, and multiple plausible backups remain unresolved, and doubtful status is not treated as a confirmed absence. Observed participation never confirms the next starter.

The provisional team-scoring delta is `(replacement EPA/play - current-team QB mixture EPA/play) * n/(n+100) * observed QB plays/game`, capped at 45 plays/game and ±6 team points. Both QB profiles require 40 weighted plays across two games, at least 80% passing identity coverage, and the baseline requires two games covering at least 75% of current-season observed passing games. These thresholds, shrinkage and caps are conservative policy choices, not fitted or calibrated parameters. Missing or insufficient evidence leaves the explicit QB hold and the existing generic fallback; it does not assert replacement equivalence.

Where applied, the generic charge for that QB and the potentially overlapping aggregate injury-rating delta are excluded from the working baseline; source injuries remain frozen. Other direct injury charges remain. A promoted scoring challenger holds the replacement overlay until its learned personnel effects can be separated, preventing duplicate injury effects. Otherwise the dedicated QB delta is applied once after coordination: home delta minus away delta changes home margin, and their sum changes the total. Moneyline estimates are recomputed from the resulting margin with the retained scale. Diagnostics retain the pre-adjustment forecast, participant-linked profile IDs, replacement identity basis, limits, and actual applied points. Original releases without this frozen policy replay their original formulas.

Historical EPA includes teammate/opponent effects, and external FPI assumptions may already contain injury news. The estimate remains explicitly provisional and carries `quarterback_replacement_unvalidated`; neither starter certainty, betting eligibility nor probability calibration is granted by it.
