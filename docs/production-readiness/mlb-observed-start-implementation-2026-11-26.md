# MLB observed-start implementation — intermediate November 26 checkpoint

MLBTIME-01 is **implemented and verified for the frozen local/native scope below; production rollout and later live changes remain outside that acceptance**. This report complements the original before-proof/design receipt. No production changes, provider refresh, historical backfill, training, artifact promotion or approval changes were performed.

The unshipped forward-only `150000` migration adds nullable version, UUID observation identity, signed second-precision epoch, server source/context SHA-256 digests, UTC DATETIME(6) observation time and the short `mlb_start_epoch_idx` index. It does not reinterpret old venue wall fields. Source identity binds the resolved ESPN ID and explicit-offset instant; full context additionally binds teams, stored display date/time, owned observation identity and first received UTC6 time. Equivalent current observations preserve that identity/time; changed A→B→A facts receive distinct identities even under one synthetic clock. Hashes demonstrate internal consistency, not independent provider attestation.

All five ingestion entry paths stage strict explicit-offset source facts inside the existing event→game identity mutation boundary. Missing input preserves an unchanged valid observation; malformed supplied input refuses the affected write. Critical consumers use verified epochs or decline. Legacy calendar inventory remains descriptive/unverified. Existing canonical TIMESTAMP adapters are allowed only when ordinary PHP roundtrip preserves the instant; fold-ambiguous/pre-1970 representations may be unavailable rather than guessed. Stored old event facts are retained on missing observations, without certifying their availability.

Period features now capture structural hashes over numeric inputs and owned start metadata. Reads verify that hash/current context, never materialize missing evidence, and must select the latest row before safety admission. Historical reconstruction is explicitly `reconstructed_now`; retrospective exports cannot silently enter point-in-time training. Existing artifact approval bytes remain unchanged, while runtime requires a declared compatible timing policy/source-availability contract. That declaration is necessary admission evidence, not complete model validation or measured profitability.

New quote metadata distinguishes actual captured UTC epoch from legacy SQL wall timestamps and binds current game context, payload and normalized quote value. New weather metadata separately identifies forecast target-hour epoch and actual receipt availability. Legacy quotes/weather remain unverified; no metadata is backfilled. Quote selection is bounded to 25 candidate snapshots and weather to 10 records. Underlying database/disk/provider timeout and wider capacity acceptance remain separate operational gates.

Canonical inputs carry owned timing metadata outside existing frozen input schema fields. Current linked Game evidence fences publisher/recovery/shadow/delivery/query admissions. Old historical snapshots/predictions are retained unchanged, and loss of current evidence produces unavailable/refusal rather than an invented cutoff. Other sports retain their existing time contract.

## Scoped local receipts

- Original desired venue/helper/query proof: 9 semantic failures and 3 controls, 12 assertions (1.82 seconds); preceding missing-team fixture errors are retained separately.
- Earlier related checkpoint: 113 tests / 564 assertions (4.34 seconds), preceding later quote/weather/canonical companions.
- Read-only period parity controls: 2 tests / 12 assertions (1.72 seconds).
- Inning plus companion controls: 17 tests / 113 assertions (2.03 seconds), six scoped Pint paths passed. Initial four failures were preserved: two fixture Carbon type errors, an old missing explicit capture, and the legacy candidate timestamp adapter. A subsequent single fold fixture failure was corrected with explicit UTC clock/capture instants, preserving both-hour assertions.
- Four current observed-start/companion/canonical/inning files: 74 tests / 317 assertions (3.22 seconds). Subsequent latest-unsafe-capture and canonical correction controls are prepared and still pending at this intermediate receipt.

Native MySQL JSON ordering/epoch/schema proof is prepared but **unexecuted**. Prior root 19-additive and backend 21-additive engine checkpoints do not cover current 150/170 schema or this complete consumer slice. New complete-suite proof is also pending. No blanket all-file review, all-feature equivalence, generic SQL timestamp safety or production rollout claim follows from these scoped results.

### Subsequent current-state controls

The same four files subsequently passed **76 tests / 329 assertions (3.24 seconds)**, including the new canonical query/shadow correction refusal with original input/prediction bytes preserved, and the latest unsafe period capture declining instead of falling back to an older safe row. The selector now chooses latest first, then admits safety/integrity. Canonical available-date display uses the selected verified MLB epoch rather than reinterpreting venue wall time; other sports retain their branch.

Nine related files initially produced 24 passes and two failures (195 assertions, 2.26 seconds): a random factory closed status incorrectly represented a future pitcher forecast, and historical unmarked market evidence now carries the stronger `market_time_unverified` status. The fixture now explicitly states scheduled; only the reconstruction using unmarked market evidence expects that stronger status. The separate no-market retrospective row remains `reconstructed_now`. An overly broad intermediate expectation replacement produced one preserved test failure before correction. The two affected files then passed **10 tests / 106 assertions (1.89 seconds)**. Six scoped source/test paths passed Pint before the final literal expectation correction. A complete combined related replay and native engine acceptance remain pending.

### Coherent combined local checkpoint

The 13-file combined replay passed **103 tests / 559 assertions (3.94 seconds)** after the exact fixture corrections. This includes an explicit near-midnight canonical available-date control. Seventy-five scoped paths passed Pint formatting and its subsequent check. The companion `mlb-observed-start-local-verification-2026-11-26.json` binds file/log hashes; `mlb-observed-start-implementation-coverage.csv` records targeted producer/consumer review depth rather than claiming full sports-math review. The backend-owned shared canonical team builder was deliberately excluded from formatting. Current native23 proof and explicit missing-source entry-point controls remain pending.

### Frozen-clock revision and omitted-source controls

Ten additional desired controls initially produced six failures / four passes (19 assertions, 2.02 seconds). Two were genuine store behavior failures: A→B→A numeric feature reversion reused the older A row under a frozen capture clock; a lossy capture-time adapter still admitted an insert. Four failures arose earlier in the legacy common DTO's required date access, before MLB's intended omission-preservation boundary, and are retained separately.

New v2 captures now receive an owned `_capture_id` UUID only after the latest semantic body differs, included in the canonical structural hash and removed with all non-market metadata from numeric read inputs. Equivalent latest retries preserve the prior ID/timestamps. The capture clock is explicitly UTC, with clean refusal before inserting an unrepresentable NOT NULL legacy timestamp. No old capture is rewritten. MLB-only DTO adapter hooks use empty string solely to transport an omitted date through the existing DTO; date extraction returns null, raw omission remains authoritative, and the MLB observation boundary preserves known unchanged facts or refuses a new missing-time game. Other sports retain their default DTO behavior.

The ten controls passed **10 tests / 38 assertions (1.81 seconds)** after an intermediate new-versus-rehydrated raw fixture comparison was corrected to compare both freshly loaded rows strictly. Five scoped paths passed Pint. This receipt follows, and does not alter, the earlier 103/559 checkpoint. A subsequent combined replay/native proof is still required.

### Receipt availability at a frozen prediction capture

A real recorder/resolver synthetic control reproduced a separate availability gap: a quote's nominal captured timestamp and owned receipt both preceded kickoff, but its owned receipt occurred after the earlier prediction capture. Before correction the resolver incorrectly accepted the caller's pregame-safe flag (one semantic failure, two assertions, 1.62 seconds). `MlbQuoteTime::pregame` now accepts an optional available-by cutoff; frozen snapshot provenance passes its actual generated-at instant and requires both receipt and captured instants by that cutoff. The normal current/live preview remains a separate contract and does not pretend later quotes were part of the original frozen forecast. The same test now passes three assertions (1.66 seconds), including a genuinely available current receipt positive control; three scoped paths passed Pint. Historical artifact and approval bytes are unchanged.

### Final coherent local source checkpoint before native capture

The final 13-file local replay passed **116 tests / 606 assertions (4.28 seconds)**, followed by 77 scoped paths passing Pint formatting and its check. This includes actual successful unpublished draft calculation followed by corrected-context publication refusal, and an actual queued narrative receipt cancelled before any HTTP execution after context drift. Publisher, recovery, canonical query/shadow and effect admissions have explicit controls alongside normal canonical lifecycle positives. The hash-bound local JSON/coverage now describes this checkpoint; prior log counts remain historical evidence above. The current 23-additive native schema/JSON/query/170 acceptance is still pending. No whole-suite or production acceptance claim is made.

## Frozen 23-additive native acceptance

A new private copy captured **5,711 repository files and 15,860 dependency files**, with matching before/after/copy hashes, actual cloned vendor files, synthetic testing environment and no real environment/config cache. A separate probe verified private application/storage and App/User/provider/TestCase/framework autoload paths. Native tests used only the exact owned MySQL 8.4.6 datadir, port 0, skip-networking and private Unix socket, with 128 MiB PHP memory.

Seven disjoint successful scopes passed **92 tests / 570 assertions (109.24 seconds summed test-chunk elapsed)**:

| Scope | Tests | Assertions |
| --- | ---: | ---: |
| Schema installation preflight | 1 | 4 |
| Historical 356-ledger → 23 additive upgrades, legacy-row retention | 1 | 192 |
| MLB signed epochs, folds, JSON ordering/hash and current-context SQL | 2 | 33 |
| NFL native clock nullability/attributes/imported provenance | 4 | 39 |
| MLB receipt, weather, quote, stale/current capture consumers | 12 | 47 |
| MLB canonical lifecycle/query/shadow/publication/effect admissions | 7 | 43 |
| MLB five producer paths and period/PIT capture contracts | 65 | 212 |

The disposable schema ended at **379 migrations / 269 tables**. Exact server identity was checked before/after tests and before shutdown. Every attempt ended with server stopped and socket/PID absent; effective private source, dependencies and synthetic environment stayed unchanged. No production connection or provider request occurred. `mlb-observed-start-native-verification-2026-11-26.json` binds the original capture, effective manifests, disjoint chunks and explicit overlays; four separate cleanup JSON receipts preserve all attempts.

Attempts are deliberately distinct. Attempt 1 failed to start the sandboxed server before any application test; the same guarded fixture then ran with required sandbox escalation. Attempt 2 passed preflight/23-upgrade and one MLB native case, then found a synthetic JSON fixture omitted its required availability timestamp. Attempt 3 passed the native MLB/NFL/current/canonical scopes, then encountered strict MySQL correctly rejecting a malformed raw DATETIME corruption fixture. The final producer replay uses exact native error 1292 plus unchanged-row assertions for those two malformed temporal fixtures, while SQLite retains its affinity-permitted corrupt-row reader controls. Three declared **test-only** overlays correct the NFL fixture's exact normalizer version, the native fixture's required capture values and those engine-aware corruption expectations. Runtime and migrations were not patched to make the native retries pass.

This native acceptance belongs to the captured base, not subsequent live MLB managed-Elo producer/placeholder work, play/EPA changes or later root changes. It does not claim arbitrary inherited REPEATABLE READ snapshots, arbitrary preheld opposite locks, cryptographic external source attestation or a complete current-app suite. The scoped stale-object/current-lock and native SQL/JSON controls are named above; independent two-connection time-correction race coverage is not implied.

## Rollout and retained limits

- Apply the forward-only candidate schema before code using its new columns. Coordinate fleet readers/writers; rollback must retain typed source/capture evidence. No production migration or release was performed here.
- Old mixed wall-clock rows remain unverified. No historic start, observed-at timestamp, UUID, quote/weather marker, capture certification, model artifact declaration or approval is invented/backfilled.
- Critical time/PIT consumers decline unknown, partial, stale or mismatched context. Descriptive legacy date inventory can remain available with explicit provenance. Historical reconstruction remains retrospective, not evidence of pregame availability.
- Canonical TIMESTAMP and period availability adapters may refuse lossy repeated-hour/pre-1970 representations. Authoritative epochs remain valid independently; raw SQL/session timestamp semantics are not globally changed.
- Frozen legacy/model outputs and approval bytes remain preserved. New timing-policy declarations alone do not prove dataset completeness, calibration, predictive performance or promotion eligibility. A future genuinely observed capture/training workflow requires its own complete admission evidence.
- Quote/weather candidate scans remain bounded to 25/10 rows. SQL/disk timeout, broader scale/resource performance, source availability/fleet compatibility and final whole-current-suite acceptance remain separate gates.
