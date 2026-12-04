# NFL context layers — production-backed review

Generated 2026-09-21T22:07:17-05:00. Read-only; no production writes, deployment, or prediction changes.

## Added layers and limits

- Noon: 12:00–12:59 Central; afternoon: 15:00–15:59; night: 18:00–22:59. Any day; other times remain separate. Night is a kickoff window, not confirmed national TV.
- Previous-year playoff opponents: separate playoff and non-playoff cohorts; use the prior season's complete postseason field.
- Historical top/bottom 5/10 **scoring defense**: points allowed per game before each game date, all 32 teams with at least three games. These historical records are in the JSON; **not applicable to current Week 3 rankings**, which fail the sample minimum. Not EPA.
- Coach vs rookie starting QB and coach vs rookie head coach: evaluator accepts verified career rookie-season maps, but no mappings were supplied. **Unavailable**, not zero wins/losses and not evidence of veteran status. New team does not mean rookie coach.

No historical week-number filter. Time/defense archives cover 2009–2025; prior-playoff classification covers 2010–2025. Completed 2026 games are outside this historical closing-line audit. Every count is retrospective history, not a forecast probability or moneyline ROI.

## Data coverage

4431 regular-season games; 4431 normalized original-source closing lines; all 4431 kickoff times verified against [nflverse schedules](https://raw.githubusercontent.com/nflverse/nfldata/master/data/games.csv) and converted from Eastern to Central. Source SHA-256: `5cb4e05b2987a920ac3ddb3a0df9f8b5424f6d7426986215152ff3889cd75054`.

Rank-qualified scoring-defense appearances: 7,202/8,862. Prior playoff classification: 8,350/8,862; 2008 playoffs are missing, so 2009 cannot qualify.

## All 16 matchups — both team perspectives

ATS columns are W–L–P; outright columns W–L–T. Broad team history is not restricted to the current coach. League columns match the team's **signed line and venue**, plus that row's angle. The two league columns are separate samples, not their intersection.

| Team / current line | Kickoff window | Team ATS in window | Team outright in window | League ATS: line + venue + window | Opponent made prior playoffs? | Team ATS vs that group | League ATS: line + venue + playoff status |
| --- | --- | --- | --- | --- | --- | --- | --- |
| ATL +6.5 | night | 27–19–0 | 26–20–0 | 12–16–0 | Yes | 49–45–1 | 33–32–0 |
| GB -6.5 | night | 46–35–3 | 49–34–1 | 16–12–0 | No | 75–78–3 | 47–46–0 |
| LAC +7 | noon | 36–24–2 | 34–28–0 | 43–43–7 | Yes | 47–54–3 | 38–39–10 |
| BUF -7 | noon | 95–86–7 | 102–86–0 | 43–43–7 | Yes | 54–45–2 | 21–15–0 |
| CAR -2.5 | noon | 97–99–1 | 86–110–1 | 38–39–0 | No | 77–87–4 | 57–55–0 |
| CLE +2.5 | noon | 86–120–6 | 72–139–1 | 39–38–0 | Yes | 48–55–3 | 33–38–0 |
| NYJ +6.5 | noon | 80–91–3 | 74–100–0 | 42–29–0 | No | 71–88–2 | 28–31–0 |
| DET -6.5 | noon | 95–84–3 | 85–96–1 | 29–42–0 | No | 86–63–3 | 47–46–0 |
| HOU -2.5 | noon | 96–97–6 | 101–97–1 | 38–39–0 | No | 79–77–7 | 57–55–0 |
| IND +2.5 | noon | 92–84–3 | 97–81–1 | 39–38–0 | Yes | 50–41–3 | 33–38–0 |
| KC -11.5 | noon | 60–66–4 | 78–52–0 | 3–1–0 | No | 70–82–3 | 3–4–0 |
| MIA +11.5 | noon | 96–85–4 | 95–90–0 | 1–3–0 | No | 81–73–2 | 1–1–0 |
| TEN +6 | noon | 72–114–8 | 82–112–0 | 37–33–2 | No | 59–95–9 | 37–19–0 |
| NYG -6 | noon | 66–74–4 | 62–81–1 | 33–37–2 | No | 79–73–4 | 30–54–3 |
| CIN -3.5 | noon | 97–85–8 | 99–89–2 | 51–43–0 | Yes | 56–47–3 | 17–15–0 |
| PIT +3.5 | noon | 79–58–4 | 93–46–2 | 43–51–0 | No | 81–71–1 | 32–38–0 |
| SEA -7 | noon | 31–25–4 | 37–23–0 | 19–20–3 | No | 83–68–7 | 37–35–4 |
| WSH +7 | noon | 83–84–3 | 69–100–1 | 20–19–3 | Yes | 41–60–2 | 33–30–2 |
| NE +3 | noon | 77–62–6 | 98–47–0 | 90–74–24 | Yes | 46–51–3 | 61–51–10 |
| JAX -3 | noon | 94–102–7 | 69–134–0 | 74–90–24 | Yes | 44–52–3 | 45–54–13 |
| ARI +8.5 | afternoon_3 | 82–79–3 | 79–84–1 | 2–3–0 | Yes | 52–52–3 | 11–16–0 |
| SF -8.5 | afternoon_3 | 69–72–4 | 77–67–1 | 3–2–0 | No | 85–68–3 | 16–14–0 |
| MIN -1.5 | afternoon_3 | 20–15–1 | 16–20–0 | 10–6–0 | No | 82–66–6 | 26–14–0 |
| TB +1.5 | afternoon_3 | 33–29–1 | 32–31–0 | 6–10–0 | No | 76–85–4 | 14–15–0 |
| BAL -3 (neutral) | afternoon_3 | 20–21–0 | 24–17–0 | 0–1–0 | No | 71–75–4 | 5–2–0 |
| DAL +3 (neutral) | afternoon_3 | 51–54–1 | 52–54–0 | 1–0–0 | No | 74–78–3 | 2–5–0 |
| LV +3 | afternoon_3 | 73–78–3 | 61–93–0 | 49–25–5 | No | 73–80–1 | 104–83–23 |
| NO -3 | afternoon_3 | 32–26–0 | 35–23–0 | 25–49–5 | No | 87–76–2 | 89–111–20 |
| LAR -1.5 | night | 23–25–2 | 23–27–0 | 5–6–0 | Yes | 48–54–5 | 6–9–0 |
| DEN +1.5 | night | 29–34–2 | 34–31–0 | 6–5–0 | Yes | 53–52–1 | 9–17–0 |
| PHI -3.5 | night | 45–35–2 | 50–32–0 | 21–19–0 | Yes | 48–56–2 | 17–15–0 |
| CHI +3.5 | night | 30–35–2 | 29–38–0 | 19–21–0 | Yes | 41–63–4 | 42–54–0 |

## Interpretation examples, not automatic picks

- **PIT +3.5:** team noon record 79–58–4 ATS, but league noon home +3.5 record 43–51. Mixed, not uniformly pro-Pittsburgh. McCarthy does not inherit Tomlin's coaching record.
- **LV +3:** league road +3 teams in the 3 p.m. window are 49–25–5 ATS; LV itself is 73–78–3 ATS in that window. The strong number is a league situation, **not the Raiders' record**.
- **MIN −1.5:** league road −1.5 teams in the afternoon window are 10–6 ATS; road −1.5 versus prior-year non-playoff opponents is 26–14 ATS. These overlap; they are not two independent probabilities.
- **ARI +8.5 / SF −8.5:** the same-line afternoon league sample is only five games (ARI side 2–3, SF side 3–2). Too small for strong confidence.

Broad long-term records span changing players, coaches and rules. Explore recent-season and current-coach samples separately; do not cherry-pick whichever interval looks best. Many filters are tested, so apparent patterns need out-of-sample validation. No conclusion here establishes profitable prices.

## Saved quote timestamps

- ATL @ GB: 2026-09-21T21:40:12-05:00, DraftKings, snapshot 23630.
- LAC @ BUF: 2026-09-21T21:40:12-05:00, DraftKings, snapshot 23631.
- CAR @ CLE: 2026-09-21T21:40:12-05:00, DraftKings, snapshot 23632.
- NYJ @ DET: 2026-09-21T21:40:12-05:00, DraftKings, snapshot 23634.
- HOU @ IND: 2026-09-21T21:40:12-05:00, DraftKings, snapshot 23635.
- KC @ MIA: 2026-09-21T21:40:13-05:00, DraftKings, snapshot 23637.
- TEN @ NYG: 2026-09-21T19:10:14-05:00, DraftKings, snapshot 23493.
- CIN @ PIT: 2026-09-21T21:40:12-05:00, DraftKings, snapshot 23633.
- SEA @ WSH: 2026-09-21T21:40:13-05:00, DraftKings, snapshot 23638.
- NE @ JAX: 2026-09-21T21:40:13-05:00, DraftKings, snapshot 23636.
- ARI @ SF: 2026-09-21T21:40:13-05:00, DraftKings, snapshot 23639.
- MIN @ TB: 2026-09-21T21:40:13-05:00, DraftKings, snapshot 23640.
- BAL @ DAL: 2026-09-21T21:40:13-05:00, DraftKings, snapshot 23641.
- LV @ NO: 2026-09-21T21:40:14-05:00, DraftKings, snapshot 23642.
- LAR @ DEN: 2026-09-21T19:10:16-05:00, DraftKings, snapshot 23499.
- PHI @ CHI: 2026-09-21T21:40:14-05:00, DraftKings, snapshot 23643.

## Verification

24 targeted tests passed (114 assertions), including the context, first-divisional-coach and historical market suites. Formatting passed. This is an offline report/evaluator, **not a deployed UI feature**. Full game-ID evidence and historical defensive-band tables are in the adjacent JSON report.
