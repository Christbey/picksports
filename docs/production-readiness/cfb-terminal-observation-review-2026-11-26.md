# CFB witnessed terminal observations — November 26, 2026

## Verified problem

The earlier nullable-score correction properly rejected fabricated initial/future zeros, but also excluded an explicitly observed scoreless half/game ending: `TrainEpaBaselineCommand::observedFutureValue` returned null whenever no later score delta existed. The shared CFB calculator had the inverse boundary inconsistency: an ordinary play with a zero clock could imply zero after-state without an administrative terminal witness, while an actual adjacent terminal row was ignored.

The frozen whole-suite failure in `CfbEpaAndDriveIntegrityTest` retained its original three-sample/14÷3 expectation despite having neither an observed opening nor terminal in its five-row fixture. The current before-proof reproduced that failure (one sample versus three) and two new witnessed-terminal failures: **3 failures / 5 assertions / 2.08 seconds**. No unknown fallback was relaxed to recover the old count.

## Implemented contract

`ObservedTerminalBoundary` recognizes only exact supported administrative labels at their appropriate regulation boundaries: End of Period/End Period in period 2 or 4; End of Half/Halftime only in period 2; End of Game only in period 4. It requires an exact zero clock, known home and away scores, a valid positive/distinct game matchup, and either a game-owned actor or a neutral/missing administrative actor. A present foreign/unresolvable actor refuses admission. The originating scoring offense is separately validated against the game teams.

The trainer returns a measured zero only when its same-half scan reaches that witnessed boundary with no score change and no intervening unknown score. EOF, a plain zero-clock play, next-half transition, unknown prior/intermediate score, wrong clock/type/period and invalid matchup remain unavailable. Previously observed nonzero scoring arithmetic is unchanged.

The shared calculator admits zero after-state for an adjacent witnessed boundary only when both individual scores match the current observed play. Equal net changes with both scores increased do not count as unchanged observations. Existing valid scoring-terminal behavior remains. An ordinary zero-clock play or truncated feed alone cannot manufacture a terminal after-state.

The synthetic baseline fixture now has a real opening zero-score administrative observation and an accepted-revision half-ending observation after the last eligible play. It preserves the original **three samples and 14÷3 expected points**. These additions are local to that test; raw production/archive history is untouched. The previous assertion that a plain zero-clock play established a terminal after-state was replaced with an explicit unavailable assertion and stronger witnessed-boundary positives.

## Companion integrity controls

End of Period and Halftime were missing from the existing EPA administrative exclusion list. With carried-down/field-position values, those administrative observations could become fake state samples. Two meaningful before cases plus a corrupt-matchup helper case failed (**3 failures / 3 assertions / 1.71 seconds**); exact label exclusions and explicit matchup validation fixed them. No scoring weights or model parameters changed.

The final two complete test files passed **40 tests / 156 assertions / 2.62 seconds**. Exact six-path Pint passed. Tests include owned and neutral terminal actors, first observed nonzero scores, real zeros, wrong clock/period/type, foreign actors, malformed/unknown matchup identity, unknown adjacency, intermediate barriers, truncated tails, invalid offsetting score changes and administrative rows with carried field position.

See the matching coverage CSV and verification JSON for exact source hashes and preserved before/after logs. Scope is the six listed files. Execution used isolated in-memory SQLite and synthetic baseline rows only: no provider request, external training, old artifact rewrite/promotion, native-engine or latest whole-app certification is claimed. Wider play-feed completeness and source/PIT admission remain separate contracts.
