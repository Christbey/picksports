# MLB observed-start integrity — November 26, 2026

MLBTIME-01 is a verified open integrity defect. No historical row was changed and no production/provider request was made. The existing date/time columns do not encode a single recoverable timezone contract.

## Producer and consumer matrix

| Boundary | Current contract and observed consequence |
| --- | --- |
| MLB ESPN all-games / team schedule (including partial existing games) | ResolvesMlbGameDateParts converts explicit provider instant to city/state venue wall time; unknown venue falls back to UTC. No timezone/provenance is stored beside the two fields. |
| MLB ESPN scoreboard + orphan/scheduled summary fallback | Same trait overrides DTO UTC parts, including summaryDateParts. Existing shared event→game identity transaction is the necessary local atomic boundary. |
| MLB detail summary | Sport-specific updateGame does not update date/time, but the shared identity transaction synchronizes the current fields afterward. A later detail sync can reproduce a wrong canonical start rather than repair it. |
| MLBGameData generic DTO | Its toArray independently extracts UTC date/time; the live MLB writer overrides those fields with venue-local values. Direct DTO consumers must not be assumed equivalent to the writer. |
| MlbGameStart / MlbGamePhase::scheduledStartAt | Parse persisted wall fields as application Chicago timezone, despite producer venue-dependent wall time. These feed pitcher history/forecasts, period feature storage, picks, backtests and trusted historical reconstruction. |
| SportEventIdentitySynchronizer / historical identity backfill | Parse persisted fields as UTC. Backfill cannot reconstruct an authoritative instant from the mixed historical contract. Canonical event starts then affect publication, input cutoff and relative-time admission. |
| SportsDateWindowService | SQL date+time combines as UTC; shared gameDateTimeUtc also uses UTC. MLB API date queries, daily picks/repository/page data, recommendation-date filtering and stage classification use these shared paths. |
| SnapshotProvenanceResolver | Non-NFL branch parses application timezone and invents 23:59:59 when time is absent. For MLB this can misclassify source observation as before kickoff; no empirical training-leak claim is made. |
| MLB market-aware projection | Independently parses app timezone to select pregame odds and label point-in-time safety. Tracking-only output does not make this timestamp evidence correct. |
| Calculation audit / weather | Audit invents midnight for absent time; weather invents noon. Neither is authoritative start evidence. |
| Odds API live/historical match | Shared gameScheduledTime parses UTC for matching tolerance/historical target. MLB local selection additionally uses stored-date filtering. Missing time currently permits name-only time tolerance and needs explicit unavailable admission. |
| ScoresAndOdds historical match | Independent app-timezone scheduledTime; not equivalent to Odds API UTC interpretation. |
| MLB period history and rotation ordering | Some SQL predicates compare game_date/game_time directly even when a helper returns an instant. Replacing only the helper would leave mixed-clock SQL ordering: these callsites need explicit epoch predicates or unavailable handling. In particular liveFeatures applies its historical restriction only when gameStart is truthy; an unavailable start must explicitly decline time-sensitive features, never remove the cutoff and replay all later finals. |
| Resource/UI | Existing MLB GameResource exposes unqualified stored date/time, no provenance. Frontend owner is withholding authoritative starts/relative ordering for unknown MLB rows and coordinating generic resource changes. |

These are source traces: the large forecasting, odds and shared services were inspected at material time/selection callsites, not certified as complete-file mathematical reviews. Date-only season/history calculations can retain labeled stored calendar facts, but are not precise kickoff or point-in-time proof.

## Synthetic before proof

An explicit synthetic source instant **2026-07-02T06:30:00Z** was passed through the actual venue date-part trait, persisted using real MLB Game models, then evaluated by the actual MlbGameStart helper, canonical synchronizer and SQL date-window query. No external sports facts were supplied; city/state mappings are the repository's own table.

| Venue mapping | Stored wall clock | MlbGameStart result UTC | Canonical start UTC | Correct Chicago July 2 date query |
| --- | --- | --- | --- | --- |
| Boston/MA | July 2 02:30 | July 2 07:30 | July 2 02:30 | Wrongly excluded |
| Los Angeles/CA | July 1 23:30 | July 2 04:30 | July 1 23:30 | Wrongly excluded |
| Chicago/IL | July 2 01:30 | July 2 06:30 | July 2 01:30 | Wrongly excluded |
| Missing venue | July 2 06:30 | July 2 11:30 | July 2 06:30 | Included (control) |

Desired contract tests produced **nine semantic failures, three controls, 12 assertions in 1.82 seconds**. Log `/private/tmp/picksports-mlb-start-contract-before-fixture-corrected.log`. The initial attempt had 12 fixture setup errors/zero assertions because MLB GameFactory requires explicitly supplied teams; that invalid attempt is preserved separately at `/private/tmp/picksports-mlb-start-contract-before.log` and is not defect evidence. Test source intentionally remains desired/red pending design implementation; no complete passing-suite claim includes it.

## Proposed minimal future-observation contract (awaiting implementation approval)

Add nullable MLB-only version, UTC Unix start seconds, source hash, UTC DATETIME(6) observation time and context hash. Context binds provider event identity and the simultaneously stored date/time; the hash prevents silent reuse after a raw identity/time rewrite. Recognized complete metadata is required; partial/unknown metadata returns unavailable. The source digest is computed internally from the observed event/time payload, never caller-certified text. A new observation timestamp is ingestion evidence, not proof the schedule was known before an old forecast.

Only explicit offset/Z source timestamps can populate the marker. Date-only, naive, malformed and omitted values cannot invent an instant. A malformed present timestamp should refuse the affected observation before game/event writes; an omitted timestamp preserves known data, while an old unmarked row remains unknown. Existing display wall fields remain for compatibility, and missing venue does not impair an explicit source instant. All five ingestion paths must update the marker and canonical start in the existing local identity transaction; remote/stats/finalization work stays outside SQL.

The shared authoritative reader is MlbGameStart::for(Game): UTC Carbon or null. Canonical sync/backfill, provenance/review/cutoff, period/pitcher consumers, weather and odds selectors must use that reader; no UTC/app-timezone fallback may certify old rows. Model-aware SQL date windows use epoch bounds for typed rows. Stored date-only legacy inventory may remain visible with explicit legacy_time_unverified provenance, but cannot satisfy before/after/relative ordering or point-in-time certification. Shared SportGameQuery/resource edits require frontend-owner coordination. Do not derive old epochs from current venue, current canonical start, timestamps or model artifacts; those could have been written under different conventions.

Acceptance requires all venue/missing-venue desired cases; offset equivalence and DST fold distinction; missing/naive/malformed/partial/context mismatch refusal; same-instant venue changes; atomic rollback on identity failure; explicit stored-only legacy behavior; source observation timing retained; SQL query/odds/cutoff integration; existing descriptive/non-PIT paths; and actual MySQL metadata/epoch roundtrip after the additive migration. Historical forecast/snapshot/approval/artifact bytes remain unchanged. No model calibration or probability claim is part of this repair.

### Read-path parity correction (November 26, intermediate checkpoint)

Source review found `MlbPeriodFeatureStore::forGames` materialized missing captures only in the testing environment. That branch hid the production contract: reads return stored verified captures or unavailable evidence, and never build captures. The testing-only writer fallback has been removed. Positive inning API fixtures now explicitly invoke the real materialization writer before requesting data; synthetic source observations and compatible synthetic artifact declarations are explicit. Historical persisted captures and artifact approval states are not rewritten.

The direct store regression checks absent evidence returns empty with zero rows, explicitly materialized valid evidence can be read unchanged, and a trusted-SQL corrupted payload is declined without repair or an extra row. The existing schedule-correction regression retains its no-rewrite assertion. These two tests passed 12 assertions (1.72 seconds). The inning/consumer companion replay passed 17 tests / 113 assertions (2.03 seconds), covering current-context fencing, same-clock observation reversion, cross-fold quote capture, weather receipt availability and retained legacy canonical-time refusal. Six scoped paths passed Pint. This is SQLite scoped evidence; the revised native JSON integrity test is still unexecuted, and earlier global checkpoints do not prove production auto-materialization or the subsequent complete MLB closure.

An additional serialization boundary surfaced during the inning replay: critical calculations use the authoritative epoch, but the existing candidate `game_start_at` column/cast needs a lossless legacy timestamp adapter. Candidate serialization now uses that adapter and declines an unrepresentable instant instead of persisting a shifted wall clock. This does not certify generic SQL/session timestamp semantics.
