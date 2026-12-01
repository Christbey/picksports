# Initial operating targets — December 1, 2026

These are recommended engineering targets researched at the owner's request. They are not measurements, a service guarantee, or evidence that the deployment meets them. No infrastructure, scheduler, provider budget, alert destination, staging environment, or production setting was changed. Start with the targets below, measure the actual workload, and revise with retained evidence after 30 days.

## Recovery

Use a maximum five-minute recovery point objective (RPO) and a 60-minute recovery time objective (RTO) for the core application, including authentication and access to retained evidence. A stale read-only board is a degraded mode, not successful application recovery. These starting values reflect the impact of losing paid-access state, frozen decisions, receipts and history; they are design judgments, not values prescribed by a vendor.

Daily snapshots alone cannot establish the five-minute RPO. Verify that the actual database service supports continuous logs and point-in-time recovery, measure the latest restorable transaction age, and retain encrypted backup copies in an independent failure domain. If five-minute recovery points are unavailable, record the actual gap and hold this gate rather than claim compliance. Protect immutable object versions, artifact manifests, APP_KEY, Passport keys and infrastructure configuration in the same recovery plan. Re-fetching a provider response cannot recreate original source availability or immutable historical evidence.

Measure an isolated restore from incident declaration through database restore, object/key attachment, migration compatibility, login, saved-board read, evidence/hash checks, and queue resume. Verify no loss of acknowledged transactions before the measured recovery point, preserve audit history and suppress outbound delivery/provider requests during the drill. Record end-to-end elapsed time and transaction loss; a database-only restore is insufficient. Recommend monthly isolated drills and an additional drill after material storage/schema/key changes; no scheduled automation is created by this guide.

AWS recommends deriving RPO/RTO from business impact and dependency capabilities, then testing full recovery and data integrity in isolation. The exact numeric recommendations here are PickSports-specific starting assumptions. [Recovery objectives](https://docs.aws.amazon.com/wellarchitected/latest/framework/rel13-bp01.html), [recovery testing](https://docs.aws.amazon.com/wellarchitected/latest/framework/rel09-bp04.html).

## User-facing service and data

| Indicator | Initial target and definition | Action |
| --- | --- | --- |
| Availability | At least 99.9% of eligible interactive requests succeed over a rolling 30 days; expected validation/auth denials do not count as outages, server timeouts/5xx do. Include representative guest and signed-in board probes. | Budget is 0.1% of requests. Track time-based probe availability separately. A single disaster may exhaust the budget even if the 60-minute RTO is met. |
| API latency | p95 at most 500 ms; p99 at most 1.5 s for stored board/game reads, including normal auth/database work. Measure cold and warm behavior, endpoint and tier, at the admitted peak workload. | Investigate sustained regression or burn; don't exclude slow successes. |
| Live ingest | During configured active/in-season windows, at least 99% of expected five-minute scoreboard opportunities finish within seven minutes of their due time. | Alert after two consecutive missed opportunities or oldest critical queue age above five minutes. Exclude inactive schedules, not outages. |
| Live display truth | Never label the CFB live snapshot fresh after its existing three-minute validity. Unknown/future timestamps remain unavailable/stale. | This is an integrity rule, separate from ingest cadence. Five-minute polling cannot guarantee continuous three-minute freshness. Keep stale withholding unless a separately approved cadence/cost change is made. |
| Pregame pipeline | At least 99% of hourly due runs finish within 15 minutes; publish only with admitted source evidence before kickoff. | Warn on a missed due run; escalate a second miss or approaching kickoff with no admitted forecast. Missing evidence never becomes an approval. |
| Odds | At least 99% of scheduled price batches finish within 15 minutes of their due time. Display actual source observation age; retain the existing 36-hour stale ceiling. | Current four-daily generic schedule and five-daily NFL schedule do not promise minute-level or live prices. No provider refresh is authorized here. |
| Final grading | At least 99% of due final-result grading batches finish within 30 minutes of their scheduled due time after complete final evidence is available. | Daily grading schedules remain daily; this target does not claim immediate postgame settlement. Report final-observation-to-grade lag separately. |

The repository's `routes/console.php` defines active windows, season gates and cadence. The CFB board's three-minute freshness rule is documented in [the live board guide](cfb-live-prediction-board.md). Measure source observation time, scheduler due time, queue admission, start and completion separately so a recent query or heartbeat does not conceal stale underlying data.

Google recommends user-centered, measurable SLOs with an explicit error budget and iterative refinement. [Implementing SLOs](https://sre.google/workbook/implementing-slos/).

## Capacity, spend and alarm handling

Accept capacity only after a bounded isolated test reproduces at least twice the highest observed five-minute request and job arrival rate from a representative 30-day period, including the busiest slate. Retain the actual rate, concurrent users, payload sizes, game/market cardinalities, cache hit ratio, query counts, RSS/CPU, database connections and queue lag. Sustain the rate for 30 minutes and demonstrate recovery from a five-minute burst without losing or duplicating an acknowledged write. Do not invent a requests-per-second capacity from test counts or unmeasured traffic. Until the production-shaped baseline is available, this criterion remains unmeasured.

For initial cost control, recommend a reviewed daily/monthly allowance based on the existing provider and infrastructure subscriptions and a trailing 30-day usage baseline. Warn at 80% of that allowance, escalate at 100%, and require a separate decision before increasing it or issuing unbudgeted paid requests. Reuse existing deduplication, per-operation admission and hard provider limits; never conceal an unavailable paid feed or disable critical integrity/recovery work to meet a budget. A currency-denominated cap cannot be researched from public reliability guidance without the account's actual contracts and usage. No cap or billing setting is changed by this document.

Route critical failures to the existing designated operations owner and retain a backup contact and escalation timer before accepting the alarm gate. Proposed response: acknowledge a critical page within 15 minutes; investigate a warning within one business day. The actual named owner and delivery verification remain required, and this document sends no messages.

For 99.9% availability, start with multi-window error-budget alerts: page at burn above 14.4 times budget in both one hour and five minutes, or above six times in both six hours and 30 minutes. Use representative synthetic probes alongside request ratios on a low-traffic service, and validate false positives and notification delivery. Freshness, backup/PITR lag and integrity faults also need direct indicators; an HTTP availability ratio does not cover them. [Google SRE alerting guidance](https://sre.google/workbook/alerting-on-slos/).

## Acceptance still required

The code review and synthetic tests cannot verify production-shaped traffic, actual PITR and key/object recovery, live worker coverage, alarm recipients, subscription allowances, or assistive-technology usability. Keep those gates open until their measurements and observations exist. Implementing this proposal in staging or production requires separate authorization; the current instruction excludes changes to both.
