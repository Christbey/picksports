# Production signal inventory — September 19, 2026

Database observation time: 2026-09-19T14:45:01-05:00. This is a count, not an assertion of independent predictive value.

| CFB table/category | Numeric/boolean field count | Fields with any non-null 2026 values |
|---|---:|---:|
| cfb_team_metrics | 43 | 25 |
| cfb_preseason_team_signals | 32 | 27 |
| cfb_game_context_signals | 42 | 33 |
| cfb_team_stats | 21 | Not queried |
| cfb_player_stats | 27 | Not queried |
| cfb_game_weather | 11 | Not queried |
| cfb_fpi_ratings | 5 | 5 |
| cfb_elo_ratings | 4 | Not queried |
| cfb_plays | 15 | Not queried |

**Total: 200 table-qualified numeric/boolean columns, representing 187 distinct field names.** Excludes IDs, season/week/version fields, string categories and nested JSON payload fields. Includes raw statistics, context, derived measurements and bookkeeping-like numeric fields, not 200 independent executable signal definitions. Non-null coverage is not freshness, correctness or meaningful variability. This inventory is bounded to the nine listed tables and is not an exhaustive whole-system count.

**NFL stored materialized keys: 296 distinct (signal_type, signal_key) pairs:** 252 reason codes, 25 matched rules, 7 pass rules, 8 risk flags, 4 validated-combination labels. These labels do not independently establish validation, and they are not 296 CFB signals.

**Current CFB calculator: nine contribution groups**, seven affecting spreads and five affecting totals. The latest signal report found two to five nonzero spread impacts and three to four nonzero total impacts per eligible replayed game. Eligibility-only personnel and unapplied legacy/context fields are not counted as applied point adjustments.

CFB team metrics with no non-null 2026 values: cfbd_wepa_offense, cfbd_wepa_defense, cfbd_wepa_net, defensive_front_rating, qb_environment_rating, offensive_line_rating, offensive_sack_rate, offensive_stuff_rate, offensive_line_yards, net_havoc_rate, defensive_havoc_rate, offensive_havoc_rate, net_explosiveness, defensive_explosiveness, offensive_explosiveness, net_success_rate, defensive_success_rate, offensive_success_rate.

The legacy CFB generation path contains additional adjustments, but storage/legacy implementation does not establish use by the current canonical calculator. The generic sports signals API currently provides NFL, NBA and MLB services; it does not include CFB. The new CFB contribution view and report cover the canonical calculator groups.

Machine-readable field names, coverage and NFL keys: `cfb-signal-inventory-2026-09-19.json`. No production data or model weights were changed in this inventory.
