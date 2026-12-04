# Team query connection inheritance — November 26, 2026

DBM-03 is fixed for the exercised model helper contract. Six sport Team::queryPredictions helpers and CBB Team::games formerly created static related-model builders, ignoring an explicitly selected parent connection. Seven isolated synthetic tests populated different matching IDs in a selected database and the poisoned default. All seven failed semantically before the fix (seven assertions, 1.78 seconds), returning default rows instead of selected rows. No production access or endpoint disclosure was demonstrated.

The helpers now construct their query through Eloquent's inherited newRelatedInstance()->newQuery(). Home-or-away predicates, relationship scopes, ordering supplied by callers and ordinary default-connection behavior remain unchanged. The methods remain builders, not eager-loadable relationships. Query-builder/static bulk connection policy and explicitly hardcoded related-model connections remain outside this correction.

New regressions verify selected connection name, both home/away matches, exclusion of unrelated rows, and the default-connection control. The new seven cases plus existing relationship inventory controls passed **17 tests/1,950 assertions in 2.08 seconds**; exact seven-path Pint passed after test import formatting. Logs: `/private/tmp/picksports-team-query-connection-before.log` and `/private/tmp/picksports-team-query-connection-after.log`.

Repository direct-call search found no application invocation of queryPredictions() or CBB Team::games(); current invocation evidence is the relationship tests. This corrects the earlier tentative active-CBB-consumer assumption. Dynamic/external consumers were not exhaustively proven absent. This finding is an internal named-connection integrity defect, not a claimed active HTTP leak.

The owning historical migration review remains unchanged. No schema or historical data was rewritten. Actual MySQL coverage is not claimed for these connection-inheritance tests; their synthetic SQLite aliases test the Eloquent builder contract directly.
