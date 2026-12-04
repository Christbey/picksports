# Alert fixture kickoff determinism — November 25, 2026

The diagnostic whole PHP run failed the basic-tier notification assertion. Read-only tracing identified that six game fixtures set tomorrow's local date but inherited a random factory game time. The delivery guard combines those fields in UTC. During Chicago evening, an early UTC time on the local tomorrow date can already be past. Alert reservation/counting happens before NotificationFake invokes the delivery-time guard, explaining a positive service count with no delivered notification.

An exclusive synthetic reproduction at November 25, 2026, 20:00 America/Chicago with local tomorrow and 00:01 UTC reproduced the exact failure: **1 failed / 2 assertions / 2.23 s**. All six fixtures now set coherent future UTC date and time. The basic case retains the synthetic evening clock. Notification, quota and channel assertions remain intact; no production service or delivery guard changed.

Final whole alert file: **10 passed / 35 assertions / 1.94 s**. Scoped Pint and diff checks passed. The exclusive test/storage slot was released immediately; no further test processes remained. Other whole-run failures from moving external-chat source are outside this fixture fix.

Coverage is bounded to fixture construction and notification assertions, plus the traced service/delivery call paths. It is not a full-file semantic certification of AlertService, notification delivery or tier policy.
