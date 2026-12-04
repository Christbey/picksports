# Seven-migration candidate upgrade rehearsal

Actual private MySQL 8.4.6 verification passed **1 test / 24 assertions** in 13.79 seconds, exit zero. The test builds the measured 356-migration production history, seeds existing graded legacy prediction/prop rows and an accepted CFB source check, then applies all seven November 25 candidate additive migrations.

All three existing rows remain unchanged as raw database values. The five new audit tables exist and contain no manufactured historical receipts. Reapplying the candidate migrations is idempotent and leaves both migration count and existing rows unchanged. The resulting migration ledger has 363 entries. This is retained independently of later parser/consumer test runs in [machine-readable evidence](candidate-correction-migration-upgrade-2026-11-25.json).

The first test attempt failed while creating an incomplete synthetic game fixture, before candidate migrations applied; explicit required team identities corrected the fixture. No runtime code or migration was changed to obtain the pass.

This uses synthetic records over the measured schema history, not a newly restored production copy. It does not verify production duplicate prevalence, index-build capacity, actual archives, all-seven Cloud-copy compatibility or coordinated rollout. The earlier real Cloud restore rehearsed three candidate migrations only. Production was not modified.

## Later ten-additive observation

The preserved seven-migration receipt above is historical. A later exclusive private socket-only MySQL8.4.6 replay passed **1 test /39 assertions** in9.93s, exit0, for all ten current Nov25/Nov26 additives:356→366 migrations,253 tables. It additionally preserved a failed historical weekly model cycle and its metadata, verified all eleven new audit/worker/transfer/monitoring tables empty, and checked the intentional transfer-budget singleton. Reapply retained all four prior raw rows and ledger count. Exact-path Pint passed. A new observation in the adjacent JSON preserves the prior seven-migration fields and log hash.

This remains synthetic data over the measured production schema history. It does not establish real production duplicate prevalence, migration capacity, full application compatibility, archive replay, worker liveness or end-to-end remote transfer. The historical real Cloud drill still applied only its three migrations. Production was unchanged. The exact private datadir/socket/port0 identity was checked before shutdown; shutdownexit0 and absent socket/PID are recorded in [the new cleanup receipt](ten-additive-mysql-cleanup-integrity-2026-11-25.json), preserving the earlier cleanup receipt.

## Later scoped engine observation

A subsequent, separately recorded [twelve-additive observation](candidate-twelve-migration-upgrade-2026-11-25.md) passed within a frozen eight-path MySQL suite of 47 tests and 194 assertions. It reached 368 migrations and 256 tables and verified the added billing tables plus preservation of unknown WNBA neutrality. Its new cleanup receipt and JSON preserve all seven- and ten-additive evidence above; the older scopes are not retroactively expanded.


## Thirteen-additive checkpoint — November 26

The combined isolated MySQL 8.4.6 run passed 128 tests and 641 assertions, including this synthetic 356-ledger baseline upgraded through all thirteen current additives. The resulting schema had 369 migration rows and 261 tables; seeded preexisting rows were preserved and rerun admission remained idempotent. The five new sport gate rows are disabled and the four Elo receipt/head tables start empty. Earlier seven-, ten- and twelve-additive receipts remain scoped historical evidence. This synthetic upgrade does not establish production-data compatibility or authorize activation. See `elo-billing-core-mysql-2026-11-26-cleanup.json` for verified private-server identity, unchanged source manifest and successful shutdown.


## Captured sixteen-additive scoped checkpoint

The isolated Elo overlay replay retained the frozen schema through Nov26 `090000`: **356 baseline migration rows → 372**, with **262 tables**. Its six physical-target/snapshot and synthetic upgrade cases passed 146 assertions; the final full scoped batch passed 179 tests / 772 assertions. Representative prior rows and idempotent migration reapplication were verified within that captured fixture. See [the scoped cleanup receipt](elo-isolated-overlay-mysql-2026-11-26-attempt3-cleanup.json). Earlier thirteen- and smaller receipts remain historical and unchanged.

The live candidate subsequently added `100000`, `110000` and `120000`, reaching nineteen additives. This sixteen-additive receipt does not certify those billing mutation, entitlement or native epoch additions, their representative row preservation, or current full-application compatibility. The root owner is preparing a separate nineteen-additive fixture and acceptance run. No production DDL occurred.


## Captured twenty-one-additive checkpoint — provider ordering

A later isolated MySQL 8.4.6 test passed **1 test / 152 assertions in 9.84 seconds**, upgrading the measured **356-row baseline → 377 migrations / 269 tables** through `140000`, including new `130000` provider ordering. Seeded preexisting NFL injury/depth projections and their historical snapshots were byte-preserved alongside previous grade/native/billing/model-cycle fixtures; new heads and attempts remain empty. The probability precision migration changes DECIMAL text scale, so exact BigDecimal numeric equality is asserted before normalizing only that representation for strict row comparison. No field is silently dropped or rounded to hide drift. Reapplication remains idempotent.

The containing scoped batch passed **255 tests / 1,154 assertions with two explained SQLite-only skips at 128 MiB**. [The cleanup receipt](provider-refresh-isolated-mysql-2026-11-26-attempt1-cleanup.json) records immutable private source/dependencies and verified server shutdown. Prior nineteen- and smaller receipts remain historical. This captured scope excludes subsequent `150000` / twenty-second-additive changes; their fresh/upgrade and current full-application acceptance remain open. Production was unchanged.
