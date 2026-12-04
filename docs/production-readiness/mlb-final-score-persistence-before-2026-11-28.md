# MLB final-score persistence before controls

Finding: `MLB-SCORE-RECONCILE-PERSISTENCE-01` (existing central record; no new alias). The actual local CLI returned success and reported an update after a cancelled save left scoresNULL/NULL, and after two observer rewrites stored99/2 instead of planned0/2. Corrected five-case replay:3genuine failures,2valid positives,30assertions, no errors/skips. Genuinezero, public replay, conflict, dryrun and force behavior remain intact.

The first five-case epoch had5diagnostic setup errors because its table name was wrong; it receives no finding credit and remains preserved. The corrected epoch changes only that test table name to actual `predictions`. Original runtime is unchanged. All raw states/logs/JUnit hashes are bound in the JSON report.

This is synthetic ownedSQL/CLI evidence, not production/native/concurrent or arbitraryforeign-observer proof. Queue/finalization/heartbeat effects are not exhaustively measured. No runtime repair, adoption, index change, model arithmetic or policy change has occurred; frozenFull12 excludes any future repair.
