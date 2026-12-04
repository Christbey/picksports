# CFB recommendation improvements — September 19, 2026

Production release: **1.5.1**. Deployment and final operational evidence are recorded in the accompanying rollout JSON.

| Request | Implementation |
|---|---|
| 1. Multiple sportsbooks | CFB ingestion requests DraftKings, FanDuel and BetMGM. Approval requires two fresh, paired, priced books confirming the same side. Quotes with stale/missing provider timestamps, mismatched kickoff, excessive prices or wide line disagreement are held. Selected bookmaker, exact line and price are preserved. |
| 2. Large-spread validation | Reports separate under-20, 20–under-28, 28–under-35 and 35+ spreads. New snapshots retain historical passing/rushing-attempt pace proxies and regulation fourth-quarter scoring, with observation times and source IDs. These are descriptive evidence, not an invented garbage-time adjustment. |
| 3. FPI/Elo/blend comparison | Daily frozen-snapshot comparison measures paired FPI, corrected Elo and fixed half-blend MAE/bias, including spread cohorts. Missing historical provenance is excluded. No automatic blend promotion. |
| 4. Cover probability and price-aware EV | Empirical margin residual calibration handles wins, pushes and losses separately. Actual American prices determine expected value. Training requires chronological 500/200/200 samples and independent large-spread domain checks. Weekly training creates challengers only. Production needs explicit validated promotion, prospective shadow evidence and matching release/configuration; otherwise probability and EV remain unavailable and the candidate is held. |
| 5. Early-season personnel | Returning production, transfers, talent, recruiting and head-coach continuity have component-specific timestamps and payload hashes. Wrong-season data is rejected; empty required feeds remain retryable. Current/prior observed passers are compared even when the previous quarterback left. Verified CFBD season passing usage fills missing local usage evidence without claiming a confirmed starter; unrated transfers retain identities and explicit unknown values. Missing personnel coverage blocks the prior-season exception. Raw personnel covariates are preserved for validation; no arbitrary points are added on top of FPI. |
| 6. Closing-line grading | Every fresh canonical revision records an immutable bet-or-hold decision. Reports grade ATS, price-adjusted returns and CLV, separating recommendations from held counterfactuals. Closing means the last actually stored same-market/side quote strictly before kickoff, ordered by storage time and ID. Settlement regrading preserves previous values; unknown prices produce null returns and are excluded from ROI stake counts. |

Validation: initial release **287 backend tests / 1,463 assertions**, targeted frontend lint, and a successful production frontend build. The 1.5.1 personnel follow-up passed **256 backend tests / 1,243 assertions**, formatting and diff checks. These test counts are not accuracy claims.

The pre-upgrade backup preserved 347 personnel rows, 690 settlements, and the approved calculation release; the system had 1,737 existing CFB decisions. No frozen decisions or historical forecasts are deleted or backdated.

Data provider probe: 136 current returning-production rows, 4,471 transfer rows, 138 talent rows, 221 recruiting rows, and 138 current head-coach records. These are feed counts, not proof of complete team-level evidence. Confirmed starters and offensive/defensive coordinator continuity are not inferred from those feeds. Head-coach source schema: [CFBD Coaches API](https://api.collegefootballdata.com/api/coaches).

Operational commands:

- `cfb:run-pregame-pipeline --season=2026 --days-forward=2`
- `cfb:report-personnel-evidence --season=2026`
- `cfb:compare-frozen-baselines --season=2026`
- `cfb:train-spread-calibration --release-version=1.5.1`
- `cfb:report-frozen-decisions --season=2026`
- `sports:settle-bet-decisions --sport=cfb --regrade-cfb`

Daily reports and weekly challenger training are scheduled with heartbeat monitoring. Approved bets require more evidence than point-edge watchlists. Model tracking records do not represent placed wagers.

Production verification at **1:34 p.m. Central, September 19, 2026**:

- Sole approved calculation release: **1.5.1**, commit `599d4c99754c3b4916563b15f28acb1fa02f8f1c`.
- **55 forecasts succeeded, zero failed**, with 55 immutable held-candidate decisions.
- **37 games** had at least two qualifying books confirming the model side. **27 displayed point-edge candidates; zero playable bets** under the full rules. These counts describe different checks and are not interchangeable.
- Odds ingestion matched **69 of 71** actionable games; all **138 FBS** team metrics refreshed.
- Complete personnel evidence improved from **6 to 73 of 110 upcoming teams**. Imported 259 prior/current quarterback usage comparisons; all 110 upcoming teams now have usage-continuity evidence. Separate current quarterback availability checks still hold some games: season usage does not prove today's starter or health.
- Remaining personnel gaps: head-coach continuity 37 teams, returning production 16, talent 14, recruiting 6, transfers 1. Ambiguous prior coaching records and absent feeds remain unresolved; no continuity is invented.
- **690 settlements regraded**, preserving prior values. **353 returns remain unknown** because entry prices are unavailable and are excluded from ROI denominators.
- Calibration has **zero qualifying completed examples for release 1.5.1**. The 4,980 historical games cannot be retroactively treated as contemporaneous forecasts. No calibration artifact was promoted. Large-spread performance and FPI/Elo/blend comparisons now collect prospective evidence; predictive improvement is not yet established.

The combined production refresh stopped during metrics. After verifying no active pipeline, its stale lock was cleared; metrics, odds and generation completed separately. One temporary provider HTTP 503 was retried successfully. The scheduled pipeline retains its evidence checks.

Evidence: [rollout audit](cfb-six-improvements-rollout-2026-09-19.json), [live forecast audit](cfb-six-live-audit-2026-09-19.json), [personnel coverage](cfb-six-personnel-report-2026-09-19.json), [calibration eligibility](cfb-six-calibration-2026-09-19.json), [frozen decision report](cfb-six-frozen-decisions-2026-09-19.json).
