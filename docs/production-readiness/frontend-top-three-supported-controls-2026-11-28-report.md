# Three queued supported-path controls

Source-only preparation; no runtime execution or app changes.

## 1. Can explicit old --date capture current TeamMetric values as point-in-time eligible history?

nfl:snapshot-team-metrics --season=... --date=<past> without --backfill-records

CLI description promises point-in-time capture; capture reads current metric columns and assigns supplied timestamp to captured/created/updated. Dedicated backfill is a distinct reconstructive policy. Existing capture test uses supplied date but does not establish source time <= cutoff.

Control: Own SQLite COW: freeze now, create current metric after old cutoff, invoke actual command with old --date, inspect source time/values and historical selector eligibility; positive default-now capture and actual backfill using older completed inputs. Do not overwrite history or change accepted policy before evidence.

Limits: No production incidence claim; no native/current-lock certificate; only source trace until actual test slot.

## 2. Does supported nullable MLB starter confidence/probability render unknown as 0%?

resources/js/pages/MLB/Game.vue -> useMlbDetailedGamePage -> ProbableStartersCard

Actual resource/types/composable preserve nullable confidence. Card Number(null) becomes0 in rotation status/forecast/candidate labels; displayed confidence should distinguish unavailable from genuine0 without changing projection/ratings.

Control: Compile actual component and render via owning parent/real composable fixture: rotation-projection null confidence, forecast null confidence and candidates null probability vs known0, knownnonzero, noforecast/loading. Prove actual DOM before narrow null-presence format fix. Preserve status/grade and rating0.

Limits: No provider calls or probabilities retuned; component rendering not real backend/SSRserver/browser acceptance.

## 3. Can query team_id override route team only in CBB roster provenance metadata?

GET /api/v2/sports/cbb/teams/{team}/players?team_id=<other>

paginateForTeam overwrites filters team_id with route. Controller rosterEvidence builds route team then spreads query filters, so query may own snapshot status/id while actual player data is route-scoped. No claim unauthorized player data leaks.

Control: Actual authenticated HTTP with two synthetic current observed CBB rosters, distinct snapshot ids/statuses; routeA/queryB expects A data and A provenance. Positives omitted/null/same query, search/pagination preservation and unsupported sport behavior.

Limits: No execution yet; request validation and reachability must be proved; do not broaden input validation policy.

Actual CFB ingestion unknown-clock downgrade clears Event start; no stale-Event ingestion defect is claimed.
