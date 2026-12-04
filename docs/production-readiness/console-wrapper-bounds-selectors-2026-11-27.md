# Console bounds and explicit selectors — November 27, 2026

Twenty-five fresh small Console wrappers were fully read, plus the declared shared consumers/tests in the coverage CSV. Selection compared current hashes against explicit reviewed coverage and excluded inventory-only records. The prior 25-wrapper odds-window batch is separate. HISTODDS-01 and SELECTOR-01 are fixed locally; current full integrated acceptance remains pending.

## HISTODDS-01: historical acquisition bounds

The shared historical-odds command cast negative/nonnumeric/fractional limits into zero, which means unlimited in the downstream historical query. An explicit empty date passed the presence check and became NULL before dispatch, removing the intended scope. Other malformed season/hour/date values reached dispatch, and NFL performed automatic season discovery even when no scope was supplied.

The command now validates before sport-key discovery/action resolution: supplied season must be a positive integer; limit/hours must be nonnegative integers; explicit date values must be nonempty valid Y-m-d dates and ordered when both bounds are present. Existing season-vs-date exclusivity remains. Omitted hours 24, omitted limit 0, explicit zero for unlimited/zero hours, valid season, one-sided dates and explicit odds-sport/hydration semantics retain their original forwarding. No arbitrary maximum or new acquisition policy was added. Direct action callers and maximum permitted workload remain outside this CLI guard.

## SELECTOR-01: explicit IDs must not fall through to bulk

The shared team-metrics helper treated explicit --team=0/empty as omission and selected bulk calculation. The shared generation command similarly treated --game=0/empty as omission and generated the ordinary date/stage-selected games. They now distinguish null omission from explicit input and require a positive integer for explicit IDs. Invalid game IDs refuse before generator resolution; invalid team IDs refuse before team lookup/bulk execution. Omitted bulk and valid selected-team/game paths remain unchanged. No forecasts, metrics or historical rows were recalculated by these tests.

## Verification and limits

Corrected unchanged-runtime beforeproof:19 semantic failures,8 positive controls,37assertions,2.35s. An initial attempt had four missing-required-WNBA-team fixture errors; its log was retained, teams were supplied, and unchanged runtime was replayed before repair. The corrected matrix confirms historical invalid scope/discovery and actual fake bulk-dispatch widening, rather than a static source assertion.

Afterproof:40 tests / 126 assertions pass2.64s, combining27 new cases with existing WCBB/NFL/MLB generation and NBA/WNBA historical command contracts. The fake calculation/generation/acquisition collaborators perform no providers, training, calibration or stored forecast writes. Exact five-path Pint passes. Current consumer algorithms, named-connection ownership, broader optional selector validation and workload capacity are not certified by these tests.

The review also records source concerns without claiming established closures: adjusted-basketball metric display uses truthiness for some real-zero fields; SiteAssetStorage deliberately falls back to local URLs on mirror failure while its sync command prints completion. Those need their own actual behavior proofs and disposition. No such consumer was changed in this bounded repair. Register/readiness/mail/context wrappers were source-reviewed, not executed; no release registration or messaging was performed.
