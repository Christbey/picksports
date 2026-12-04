# Independent settlement source review — November 25, 2026

Read-only source review found no new actionable regression in the candidate per-decision transaction change. No SQL, tests or provider requests were run by this reviewer; the coordinator owns integrated engine results.

Official scores come from the current locked game, followed by a fresh locked decision with matching sport/game identity and a current locked settlement receipt. The order is game → decision → receipt. The supplied MySQL regression pins an old REPEATABLE READ snapshot, commits changed scores and optionally a newer settlement on an independent connection, then verifies correct new grading or byte-for-byte preservation of the newer receipt. This directly exercises the wrong-win insertion and newer-loss overwrite schedules.

NFL correction retains original entries and closing-market observations, appends prior outcome audit, preserves first settlement time, excludes held candidates and preserves non-bet accounting. The expanded fixture covers both shared final status representations and repeat-run audit idempotency. The helper is used consistently by candidate correction selection and final grading. CFB explicit regrade and MLB existing historical policies remain intentionally separate; this is not retroactive forecast or provenance backfill. General quote-selection policy, all alternate settlement writers and whole financial accounting certification remain outside this bounded regression review.

## Full-file targeted review receipts

- `app/Console/Commands/Sports/SettleBetDecisionsCommand.php` — `408aa9cb3a6b66f480f85fcd1d4277ec2eb1e4809d2ec33a92ffebb6e651e0ca`
- `tests/Integration/MySql/SettlementSnapshotTest.php` — `006654bc27cc5aaa86e355a09d26ee9925975834339cffa402c53e90d4ea613c`
- `tests/Feature/NFL/NflSettlementCorrectionTest.php` — `d5a93c13ae15d0b6be892987809e2bcf4d8b65965c40e7f22933b057d8e38e1c`
- `app/Models/BetDecision.php` — `240f2a57bfc7b2c402e1ae8b543e5612b6e611b4fb014bb1266daf3fd0bdee5e`
- `app/Models/BetSettlement.php` — `db109ecf7e057173a8362ecc3fb15d69d0d1f46617bb2f458a5271c293c4d887`
- `app/Support/MLB/MlbLineScores.php` — `abb46b3d2780a4d38d9a822c12dc66c6ebac367d43c0485533d0fe608c9cf9d9`
- `app/Services/MLB/Picks/BetDecisionRecorder.php` — `9343439a63c83640befe5933b4060ae5e66c088f5762329ac3ad3b9cded58420`
