# NFL teams when an established starting quarterback returns

Read-only production extraction: September 25, 2026 at 18:58 CDT. Dataset: 4,431 completed regular-season games, 2009–2025, all with verified nflverse closing-line archive records. Reproducible runner: `scripts/audits/NflQuarterbackReturnProduction.php`. Full game-level evidence: `nfl-qb-return-study-2026-09-25.json`.

## Definition declared in the analyzer

- Same team and provider QB identity, with at least four starts in its previous 16 team games.
- That QB started the last two games before the absence.
- One to eight intervening team games, all with known other starting QBs. Byes are not missed games; unknown identities invalidate the gap.
- First return game only, at most one offseason later. Separate later return episodes can qualify.
- Regular-season history only. Prior games before the archive starts are unavailable; borderline 2009 cohorts can therefore be omitted.

This is a **return-to-start cohort, not an injury-return cohort**. It can include injury, rest, suspension, benching and other reasons. Production had **zero QB rows in `nflverse_injuries`** at extraction; none of these events has been injury-verified by this study.

## Results

| Cohort | Events | Straight up W–L–T | ATS W–L–P | ATS win % excluding pushes |
| --- | ---: | ---: | ---: | ---: |
| All, 2009–2025 | 315 | 153–161–1 | 159–149–7 | 51.6% |
| Since 2020 | 130 | 59–71–0 | 61–65–4 | 48.4% |
| After one missed game | 144 | 71–72–1 | 68–72–4 | 48.6% |
| After two to eight missed games | 171 | 82–89–0 | 91–77–3 | 54.2% |
| Same-season returns | 220 | 98–122–0 | 109–104–7 | 51.2% |
| Returns across an offseason | 95 | 55–39–1 | 50–45–0 | 52.6% |

The two-plus-games subset is descriptive, not a discovered betting system: it overlaps other rows and was not validated out of sample. These figures do not establish that a return causes improvement or predicts a particular matchup. Injury severity, recovery, opponent, QB quality and market expectations differ. A return alone does not justify adding forecast points or declaring a bet.

## Grading and source checks

For the returning QB's team, ATS margin is its final score margin plus its own closing handicap. Pushes and missing lines are tracked separately. Only `source=nflverse`, `bookmaker_key=nflverse_closing`, `market_context.source=nflverse_schedules`, `line_type=closing` archive records qualify; conflicting line values are excluded. The provider's positive home-margin convention is negated to a sportsbook home handicap. Mutable live `odds_data` is not used. These are historical records at closing lines, not this application's picks, price-dependent ROI, or today's displayed line.

The public [nflreadr injury-report documentation](https://nflreadr.nflverse.com/reference/load_injuries.html) documents weekly injury data since 2009, including injury, report-status and practice-status fields. Those reports, matched by team, week and QB identity, are the appropriate next evidence source to separate injury returns from other absences. A missing injury row must not be treated as proof the QB was healthy. Import completeness, actual inactivity and a verified return would need checking before calling any cohort “injury returns.”

The [official schedules dictionary](https://nflreadr.nflverse.com/articles/dictionary_schedules.html) identifies the archive's schedule source. The records above were calculated from the application's production rows; they were not copied from a betting site's claimed trend. No production records, configuration or forecast weights were changed by the study.
