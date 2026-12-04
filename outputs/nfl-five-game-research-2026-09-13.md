# Five Sunday NFL games: model versus current context

Research date: September 12, 2026. Games: Sunday, September 13. All kickoff times below are Central. Prices were retrieved through the production Odds API at 6:15 p.m. CT; bookmaker timestamps were 6:15:13 p.m. CT. Predictions were generated September 8. This is an audit of five previously identified model leans, not a claim that five bets meet every production filter.

The strongest qualitative agreement is Detroit, followed by a more qualified Baltimore lean. Philadelphia and Jacksonville have arguments for winning but insufficient agreement to override their spread filters. Minnesota has a material quarterback-history defect. None should be described as a fully validated high-confidence bet from this audit.

## Prices, projections and eligibility

Projected margins below use sportsbook-style favorite notation. Internally, predicted_spread is a home-minus-away margin: a positive Philadelphia projection means Philadelphia is expected to win, not Philadelphia +10.2 as a betting handicap.

| Game | CT kickoff | Current favorite quote | Model fair spread | Point gap | General classification | Spread tier / pro tier |
|---|---|---|---|---|---|---|
| Saints at Lions | Noon | DET -6.5 (-122), FanDuel; -7 (-110), DraftKings | DET -9.6 | 3.1 / 2.6 | bet | pass / pass |
| Ravens at Colts | Noon | BAL -3.5 (-102), FanDuel | BAL -7.4 | 3.9 | bet | watchlist / pass |
| Browns at Jaguars | Noon | JAX -8.5 (-112), either book | JAX -11.8 | 3.3 | model_rule_watchlist | pass / pass |
| Commanders at Eagles | 3:25 p.m. | PHI -5.5 (-110), FanDuel; -6 (-108), DraftKings | PHI -10.2 | 4.7 / 4.2 | no_bet_rule_pass | pass / watchlist |
| Packers at Vikings | 3:25 p.m. | MIN -1.5 (-110), FanDuel; -2.5 (-105), DraftKings | MIN -4.1 | 2.6 / 1.6 | no_bet_rule_pass | pass / pass |

Point gaps are differences between forecasts and market handicaps, not expected ROI or calibrated cover probabilities. General classifications and specialist tiers conflict. That conflict must remain visible; selecting only the favorable label would exaggerate model conviction.

## 1. Saints at Lions: strongest agreement, with a protection caveat

**What our data says.** Detroit has favorable quarterback and trench signals. The stored quarterback profiles show Goff at 7.652 yards per attempt and a 5.33% sack rate, versus Shough at 7.131 and 8.63%. The QB signal favors Detroit by 1.886 before its weighting, and the trench signal favors Detroit by 1.641 before weighting. These are internal historical samples, not clean 2025 regular-season comparison tables. The projected score derived from total and margin is Detroit 26.2, New Orleans 16.6.

**Current support.** New Orleans ruled out Cameron Jordan, Oscar Delp and Audric Estimé. Alvin Kamara remains questionable despite full Friday participation. Jordan's absence provides a plausible reason Detroit's offense could face less disruption; a Kamara absence would further weaken the Saints' available backfield. Neither guarantees a cover. [Saints final injury report](https://www.neworleanssaints.com/news/injury-report-detroit-lions-vs-new-orleans-saints-2026-nfl-week-1-friday).

**What pushes back.** Detroit is introducing coordinator Drew Petzing, replacing injured center Cade Mays with Juice Scruggs, and considering a left-guard rotation. Historical line strength may overstate this particular starting unit's continuity. [Detroit coordinator coverage](https://www.detroitlions.com/news/10-takeaways-from-petzing-sheppard-fipp-mcneill-bates-white).

**Interpretation.** This is the most coherent favorite thesis in this group: the QB and line components point the same direction, and opponent absences offer some support. However, the specialist spread tier still says pass. My research assessment is a conditional lean, not an automatic system bet. At FanDuel, -6.5 avoids needing an eight-point win but costs -122; DraftKings -7 costs -110 and pushes on seven. Without a calibrated margin distribution, we cannot establish which price has superior expected value. I would not chase -7.5.

**Totals and props.** The model total is 42.8 against 49.5. That is a meaningful discrepancy to investigate, not proof of an under edge. The market-derived score using DET -6.5 is approximately 28–21.5, so most disagreement concerns Saints scoring. A Saints team-total under is a logical next market to price; no actual team-total quote was retrieved for this report. Goff completion overs require enough attempts: a comfortable Detroit lead could support the spread while hurting passing volume. Kamara props require a confirmed role, not merely an active designation.

## 2. Ravens at Colts: quarterback support, line and opponent context disagree

**What our data says.** Baltimore's model margin is 7.4 versus a 3.5-point handicap. Lamar Jackson's historical QB score exceeds Daniel Jones's, producing a Ravens-favoring QB signal. The trench component points toward Indianapolis, however. The stored protection metric is 9.29% for Baltimore and 5.25% for Indianapolis; this particular line metric uses sacks divided by pass attempts, so it should not be equated with the QB profile's dropback-based sack rate.

**Current context.** Baltimore has a new head coach, Jesse Minter, a new offensive playcaller, Declan Doyle, and three new interior offensive-line starters. Two interior players are making their first career starts. That adds uncertainty to historical offensive strength. [Ravens game preview](https://www.baltimoreravens.com/news/game-preview-ravens-colts-week-1-2026-lamar-jackson-jesse-minter-jonathan-taylor-daniel-jones).

**The opponent case matters.** Jones is returning from his Achilles injury after a long game absence, while Indianapolis reports extensive first-team practice participation during camp. The Colts' 2025 offense performed very differently before its late-season collapse, so a season-wide team average can obscure the available-QB context. [Jones's return](https://www.colts.com/news/daniel-jones-won-t-be-thinking-of-his-achilles-injury-sunday-when-he-returns-to-the-field), [camp participation](https://www.colts.com/news/daniel-jones-availability-throughout-training-camp-preseason-underscores-colts-confidence-in-2026-offense), [Colts offensive review](https://www.colts.com/news/5-colts-things-the-biggest-reasons-to-be-optimistic-about-shane-steichen-daniel-jones-jonathan-taylor-colts-2026-offense).

**Interpretation.** Baltimore remains a lean, but the evidence does not support describing Indianapolis as an easy opponent. A -3 price would be materially more attractive than -3.5; at the current -3.5 (-102), the specialist watchlist classification is appropriate. New protection combinations, a road opener and the Colts' healthy-QB upside keep this below a strong recommendation.

**Totals and props.** The model projects 25.9–18.5, total 44.4, versus 47.5 at the books. The quarterback-return and coaching uncertainties cut both ways. Avoid making an under bet solely from that gap. For receiving props, Indianapolis presents a different secondary: its preview identifies Sauce Gardner and Charvarius Ward outside. That weakens any simple extrapolation of Baltimore receiver averages without coverage and target-role analysis. [Colts matchup preview](https://www.colts.com/news/colts-week-1-preview-what-could-we-learn-about-2026-colts-in-season-opener-vs-jesse-minter-lamar-jackson-baltimore-ravens).

## 3. Browns at Jaguars: stronger winner thesis than spread thesis

**What our data says.** The model projects Jacksonville 25.35–13.55. Lawrence's profile is stronger than Watson's: 6.869 versus 6.045 yards per attempt, with respective QB sack rates of 5.44% and 10.85%. The trench component disagrees with the favorite and favors Cleveland. Cleveland's stored defensive sacks-per-pass-attempt metric is 10.9%, a reason to question Jacksonville's ability to sustain comfortable scoring drives.

**Support.** Cleveland has ruled out right guard Teven Jenkins, will start rookie Austin Barber there, and lists center Parker Brailsford questionable. This supports concern about the Browns' protection and offensive consistency. [Browns injury report](https://www.clevelandbrowns.com/news/teven-jenkins-out-for-week-1-vs-jaguars-injury-report).

**Counterargument.** Jacksonville's line has multiple position changes and a rookie left guard. Its preparation coverage emphasizes a physical running game and notes that repeating last year's 31 takeaways will be difficult. These conditions can support winning without creating a large margin. [Jaguars matchup analysis](https://www.jaguars.com/news/10-things-jaguars-must-do-to-beat-browns-in-2026-season-opener). Cleveland also intends to attack through the air; its team coverage identifies explosive passing as a priority against Jacksonville's run defense. [Browns offensive preview](https://www.clevelandbrowns.com/news/browns-offense-looks-to-establish-explosive-passing-attack-against-jaguars).

**Interpretation.** Pass on Jacksonville -8.5 at -112. A low-scoring game allows a late touchdown to defeat the spread without changing the winner. The moneyline is not an automatic substitute: -455 at DraftKings requires approximately 82% wins to break even. This audit has not established that probability.

**Totals and props.** DraftKings offers 39.5 while FanDuel offers 40.5; the model is 38.9. At the lower total the numerical gap is only 0.6. A passing-volume under and a receiver-reception over can conflict if the same analysis assumes Jacksonville controls the game on the ground. Meyers's prior catch rate alone cannot resolve that. Cole Van Lanen's availability was described differently in preview prose and the injury-page snapshot; do not assign him an absence penalty from the preview alone.

## 4. Commanders at Eagles: largest displayed spread gap, mixed evidence

**What our data says.** Philadelphia's margin is 10.2 against FanDuel -5.5. But its QB signal is only +0.124, while the trench signal favors Washington. The gap is not evidence that the detailed model sees overwhelming superiority at every position. The general no-bet rule and spread pass should remain decisive for an automated recommendation.

**Support.** Washington placed left tackle Laremy Tunsil on injured reserve. This provides a concrete protection concern against Philadelphia's interior defense. [Washington roster transaction](https://www.commanders.com/news/commanders-place-tunsil-newton-on-ir-sign-moreau-tuttle).

**Counterargument.** Both offenses have new coordinators, and Washington has a new defensive coordinator. That limits the transferability of prior matchup results. [Eagles matchup preview](https://www.philadelphiaeagles.com/news/6-things-to-watch-game-preview-commanders-vs-eagles-2026-week-1). Washington cleared Oweh and Chaisson, preserving its primary edge-rush options. [Washington final status](https://www.commanders.com/news/game-status-commanders-eagles-week-1-2026).

**Saturday correction.** Philadelphia moved Eli Stowers to injured reserve after the earlier production research report had described him as questionable. This demonstrates why a report inside a six-hour freshness window can still miss material news. [Eagles Saturday transaction](https://www.philadelphiaeagles.com/news/eagles-elevate-wr-britain-covey-place-te-eli-stowers-on-injured-reserve).

**Interpretation.** Pass at the current quote. Philadelphia has a plausible winning case, but new schemes, the opposing rush and the model's own rejection prevent treating the 4.7-point gap as a verified edge. If one independently chooses this side, -5.5 (-110) offers a better handicap than -6 (-108), but this audit does not establish positive expected value for either.

**Totals and props.** The derived score is Philadelphia 25.9–15.7, compared with market-derived 25–19.5. The disagreement is principally Washington offense. A Commanders scoring under is a hypothesis to test against actual team-total odds. Stowers's absence creates a possible tight-end role change, but Goedert target gains need projected routes and formation usage; an injury does not mechanically reallocate all targets to one player.

## 5. Packers at Vikings: contextual positives cannot repair missing QB history

**What our data says.** Minnesota -4.1 versus -1.5 appears attractive. But the stored Kyler Murray profile has zero prior games and attempts, despite eight years of experience. It labels him first_year_starter and disables the QB form adjustment for insufficient attempts. The local priorQbStats query filters by both player ID and current team ID, which explains why a transfer can lose prior-team history. This is a data-selection defect, not evidence that Murray is a novice. The direction and size of a corrected prediction remain unknown.

**Current context.** Minnesota has no game-status designations on its active roster. [Final injury report](https://www.vikings.com/news/injury-report-week-1-green-bay-packers-2026). Green Bay's roster reporting places Micah Parsons on PUP, an absence not captured by merely counting Friday questionable/out entries. [Packers roster report](https://www.packers.com/news/packers-keep-six-receivers-seven-defensive-linemen-here-s-the-initial-2026-roster).

**Counterargument.** Murray is making his Vikings debut against new Packers defensive coordinator Jonathan Gannon, his former coach. Minnesota's preview also notes Jordan Love's effectiveness against the blitz. Aggressive pressure therefore is not automatically a Minnesota advantage. [Vikings game preview](https://www.vikings.com/news/packers-week-1-game-preview-2026).

**Interpretation.** Pass until cross-team QB history is included and the forecast is recalculated and checked. Positive injury context does not validate the current model number. Its general and specialist spread classifications already say pass.

**Props.** Downgrade confidence in a Jordan Addison reception under based on previous Minnesota passing production. A new quarterback and changed receiving group undermine that direct extrapolation. A run-oriented plan also does not establish Aaron Jones's individual attempts without accounting for Jordan Mason and Murray. No fresh prop prices or recalculated workload distributions were produced in this research pass.

## What this establishes about correlation and the system

This is qualitative agreement testing. It is not a measured correlation, historical backtest or proof of betting profitability. We deliberately retained counterevidence, including the opposing team's account. Team previews are useful for personnel and direct coach statements; their optimistic expectations are not independent win probabilities.

The production forecasts already blend market and model inputs: spread model weight 0.5 and total model weight 0.6. A market-favorite article plus a market-blended model is not two independent confirmations. All five stored forecasts report the true-EPA adjustment unapplied because net true EPA is missing. Local QB and trench queries also lack an explicit regular-season-only filter. Consequently, historical values in this report are labeled internal model samples rather than clean season statistics.

Fresh research reports do not establish that their facts have been incorporated into the September 8 projections. The Jaguars report was refreshed through the existing production service, producing report 95 with ready status at 6:15 p.m. CT. The Eagles refresh produced report 96 at 6:17 p.m. CT but repeated Stowers's outdated questionable status. The report was corrected using the official Saturday source and marked partial, preserving the original provider raw_payload. A fresh timestamp or ready label therefore does not establish factual completeness. Existing pregame predictions were not regenerated by these calls.

The practical next calculation is a separately versioned rerun after fixing cross-team QB history, verifying season-type filters, reconciling reserve-list absences, and resolving general-versus-specialist eligibility. Preserve the original prediction and research timestamps so that later grading can distinguish the old model from any researched revision. This report identifies that work; it does not claim those model defects have been repaired.

**Decision:** Detroit is the first conditional lean to revisit, Baltimore the second. Jacksonville and Philadelphia remain passes at these quotes; Minnesota is a pass because the model inputs are incomplete. The research does not justify forcing five bets.
