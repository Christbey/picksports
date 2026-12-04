# NFL Week 3 divisional and recent head-to-head review

Read-only production review on September 21, 2026. Latest saved DraftKings quotes were captured at 21:10 CDT. No model regeneration, settings changes, bets, deployment or historical data writes.

## Scope and method

Three divisional games: Houston at Indianapolis (AFC South), Cincinnati at Pittsburgh (AFC North), Arizona at San Francisco (NFC West). Production team division/conference and upcoming division flags are null; classification uses the codebase's existing NFL_DIVISION_MAP fallback, not null-field comparisons.

Recent head-to-head = the last six completed regular-season meetings within the 2023–2025 seasons. Same-venue subset = the three of those six at this week's venue. Historical ATS grades each game using its actual nflverse closing handicap, correctly normalized from source home-margin convention; it does not apply today's line to every previous score. All 18 H2H games have verified archive lines.

Broader divisional results scan games since 2023; the ATS figures below have 18 graded 2023–2025 games per team. SF and ARI also have one completed 2026 divisional game apiece without an eligible archive closing line; those two games are excluded from ATS, not treated as losses.

## Team-specific evidence

| Candidate at saved line | Last six H2H outright | Last six H2H ATS | H2H at current venue ATS | Divisional ATS, 2023–2025 |
| --- | --- | --- | --- | --- |
| Pittsburgh +3.5 (-105) | 4–2 | 5–1 | 3–0 | 13–5 |
| Indianapolis +2.5 (-105) | 1–5 | 4–2 | 1–2 | 11–7 |
| Arizona +8.5 (-115) | 2–4 | 3–3 | 2–1 | 6–12 |

Pittsburgh has the strongest recent team/H2H ATS support. But all six meetings were under Mike Tomlin; Pittsburgh is now coached by [Mike McCarthy](https://www.steelers.com/team/coaches-roster/mike-mccarthy). Four of the six meetings were against Jake Browning or Joe Flacco, not Joe Burrow. PIT was 2–0 ATS but 1–1 outright in the two Burrow-started meetings. That is a two-game subset, not reliable stand-alone evidence. Production projects Cincinnati by 3.3, leaving only 0.2 points of cushion at +3.5.

Indianapolis lost its last three home meetings with Houston by 4, 2 and 4 points. It is 0–3 outright and 1–2 ATS in that venue subset. This tempers its broader 4–2 H2H ATS record and does not independently make +2.5 attractive. Production still projects Houston by 0.7.

Arizona is 2–1 ATS in its last three trips to SF, but only 3–3 over the last six meetings and 6–12 against division opponents in 2023–2025. The current model projects SF by 8.1, only 0.4 points inside Arizona +8.5. Those prior games were under Jonathan Gannon; [Mike LaFleur is now head coach](https://www.azcardinals.com/team/coaches-roster/mike-lafleur), and several prior QB matchups differ from the projected Brissett/Purdy pairing.

## Does the exact-line Week 3 trend survive the divisional filter?

These are league cohorts, not the named team's records. Since 2009 through 2025, regular season, exact signed line, non-neutral venue:

| Situation | All-week divisional ATS | Week 3 divisional ATS |
| --- | --- | --- |
| Home divisional underdog +2.5 | 29–32 | 0–2 |
| Home divisional underdog +3.5 | 32–35 | 1–1 |
| Road divisional underdog +8.5 | 7–6 | No sample |

Important: the earlier 7–1 Week 3 home +3.5 cohort included nondivisional games. After restricting it to divisional matchups, it is only 1–1. Do not market 7–1 as a validated divisional trend. None of these tightly filtered Week 3 cohorts is large enough for a strong inference.

## Avoid double-counting

Production already applies recent H2H scoring context. The stored divisional-rivalry metadata shows home-margin adjustments of -0.083 for IND, +0.442 for PIT and +0.258 for SF, along with other contextual inputs. Recent ATS is useful supporting/counterevidence, but these overlapping records are not independent model votes or win probabilities. No confidence adjustment was made.

Minnesota–Tampa Bay and Las Vegas–New Orleans are not divisional matchups. This divisional layer does not supply extra confirmation for the earlier two-pick shortlist.

## Meeting ledger (current home team's perspective)

### HOU @ IND

ATS and handicap are from IND's perspective, regardless of historical venue.

| Date | Venue role | Score (team–opponent) | Historical handicap | ATS | Team QB | Opponent QB |
| --- | --- | --- | ---: | --- | --- | --- |
| 2026-01-04 | Away | 30–38 | +9.5 | W | Riley Leonard | C.J. Stroud |
| 2025-11-30 | Home | 16–20 | -3 | L | Daniel Jones | C.J. Stroud |
| 2024-10-27 | Away | 20–23 | +5 | W | Joe Flacco | C.J. Stroud |
| 2024-09-08 | Home | 27–29 | +3 | W | Anthony Richardson | C.J. Stroud |
| 2024-01-06 | Home | 19–23 | +1.5 | L | Gardner Minshew | C.J. Stroud |
| 2023-09-17 | Away | 31–20 | -1 | W | Anthony Richardson | C.J. Stroud |

### CIN @ PIT

ATS and handicap are from PIT's perspective, regardless of historical venue.

| Date | Venue role | Score (team–opponent) | Historical handicap | ATS | Team QB | Opponent QB |
| --- | --- | --- | ---: | --- | --- | --- |
| 2025-11-16 | Home | 34–12 | -5.5 | W | Aaron Rodgers | Joe Flacco |
| 2025-10-16 | Away | 31–33 | -5.5 | L | Aaron Rodgers | Joe Flacco |
| 2025-01-04 | Home | 17–19 | +2.5 | W | Russell Wilson | Joe Burrow |
| 2024-12-01 | Away | 44–38 | +3 | W | Russell Wilson | Joe Burrow |
| 2023-12-23 | Home | 34–11 | +3 | W | Mason Rudolph | Jake Browning |
| 2023-11-26 | Away | 16–10 | -2 | W | Kenny Pickett | Jake Browning |

### ARI @ SF

ATS and handicap are from SF's perspective, regardless of historical venue.

| Date | Venue role | Score (team–opponent) | Historical handicap | ATS | Team QB | Opponent QB |
| --- | --- | --- | ---: | --- | --- | --- |
| 2025-11-16 | Away | 41–22 | -3.5 | W | Brock Purdy | Jacoby Brissett |
| 2025-09-21 | Home | 16–15 | -1.5 | L | Mac Jones | Kyler Murray |
| 2025-01-05 | Away | 24–47 | +4.5 | L | Joshua Dobbs | Kyler Murray |
| 2024-10-06 | Home | 23–24 | -7 | L | Brock Purdy | Kyler Murray |
| 2023-12-17 | Away | 45–29 | -12.5 | W | Brock Purdy | Kyler Murray |
| 2023-10-01 | Home | 35–16 | -15 | W | Brock Purdy | Joshua Dobbs |

The companion JSON preserves game and snapshot IDs, counts, missing-line coverage, source quotes and production model context. These are small observational samples, not tested predictive probabilities or wager approvals.
