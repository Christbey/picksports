# ESPN injury and remaining job review — November 26

This batch fully read the remaining 22 ESPN queue jobs and twenty-one action, model, transport and regression dependencies. [The exact-hash coverage receipt](espn-injury-mutation-breadth-2026-11-26-coverage.csv) records all 43 paths. Thin job review does not certify every delegated service. Current source fixes remain local; no production, provider request, migration or configuration activation occurred.

## INJ-01: untrusted reference transport and stale acquisition cache — repaired locally

`AbstractSyncPlayerInjuries::resolveRefPayload` fetched arbitrary provider-supplied `$ref` URLs with direct HTTP, without the shared approved-host transport. It also retained its reference cache across separate executions of the same action, so a subsequent observation could reuse an earlier status indefinitely.

Reference expansion now delegates to `BaseEspnService::getByRef(ref, false)`. The existing shared `ApprovedHostGet` admits configured fixed hosts, upgrades approved HTTP references to HTTPS, revalidates redirects, checks public DNS addresses and pins the wire connection, and limits response bytes. The action resets its local reference cache per acquisition. Tests fake every request: unapproved origins produce no HTTP request, approved HTTP references are upgraded, and successive acquisitions fetch changed source values. No actual DNS, provider or private-address request was made. The shared transport's own implementation was fully read; these action tests do not independently certify every curl/DNS wire guarantee.

## INJ-02: snapshot and projection could disagree after failure — repaired locally

The NFL historical snapshot previously committed before the projection's default-connection transaction. A projection failure could therefore leave new historical evidence alongside an old or partially modified projection. The shared writer also chose the default database even when its models selected another connection.

Acquisition and normalization remain outside SQL locks. A coherent team/player model connection now owns the transaction. The current team is locked and its provider identity rechecked; mapped players are locked in ID order and their current team/provider identities revalidated. NFL historical snapshot and projection now share that transaction and resolved connection. Unchanged-value binding comparisons use that same connection. The latest NFL historical hash is read with a current lock under the team lock. A simulated projection insertion failure proves both the projection and snapshot roll back together. Alternate-default tests prove the generic writer uses the selected model database, including its unchanged-value comparison.

NBA structured capture retains its existing acquisition-sequence and prepared-response design. Its state/recorder services are still default-connection bound; a new explicit coherence check refuses unsupported remapping before sequence allocation or acquisition. No NBA observation flag or canary policy was enabled, and existing structured partial-receipt tests still pass. Arbitrary remapping of that separate capture workflow is not claimed supported.

## INJ-03: malformed and incomplete observations could retire valid injuries — repaired locally

The shared extractor treated any array response, including an unrecognized empty object, as an observed reliable feed. Missing/scalar collections, malformed entries, incomplete pagination/count metadata and omitted roster injury coverage could therefore be interpreted as no injuries and deactivate known facts.

Primary admission now requires one recognized list-shaped collection with object entries. Explicit complete empty collections remain authoritative. Roster fallback must have list-shaped athletes/groups, explicit list-shaped injury coverage, valid athlete identity and coverage of known team athletes before absent injuries may be retired. Count and pagination evidence is checked. Missing observed status or unmapped identity marks coverage unreliable; missing status is not fabricated as a healthy status. Malformed/incomplete batches preserve absent prior injuries. Synthetic cases cover all seven sport inheritors; actual stored-provider completeness/format compatibility remains a release gate.

The NFL legacy snapshot schema cannot record partial confidence. Its writer now refuses partial projection entirely, returns zero and exposes `lastSyncReliable() === false`, preserving both prior current rows and the previous auditable history. This intentionally trades availability of partial updates for trustworthy historical/current agreement. NBA structured capture retains its separately recorded partial observations. Past partial NFL writes have no retroactively invented receipts; historical reconciliation remains a separate bounded evidence task.

## INJ-04: repeated source identities silently overwrote each other — repaired locally

Multiple source rows with the same athlete and normalized injury key previously reached a last-write-wins upsert and could overreport the number stored. Both identical and contradictory duplicates now refuse the complete staged acquisition before snapshot or projection mutation. Distinct injuries for the same athlete remain separate keys. This does not invent identity equivalence for different fallback hashes when the provider omits a stable injury ID.

## Verification and limits

The initial desired before-proof reproduced **17 semantic failures / two passing controls, 22 assertions, 4.11 seconds**. The first repair passed **107 tests / 408 assertions in 7.61 seconds**, including 22 new controls plus existing NFL projection/write-efficiency, NBA structured capture, CBB worker/feed and CFB health contracts. Additional desired cases then reproduced **two duplicate failures / two assertions in 1.64 seconds** and **one partial-projection failure / one assertion in 1.60 seconds**. Final exact-owned formatting and the same six-file suite passed **110 tests / 420 assertions in 6.98 seconds**. The final new file contains 25 cases. Existing query/write budgets and source-capture controls were retained.

Logs: `/tmp/picksports-injury-before.log`, `/tmp/picksports-injury-after.log`, `/tmp/picksports-injury-duplicates-before.log`, `/tmp/picksports-injury-partial-before.log`, `/tmp/picksports-injury-final-after.log` and `/tmp/picksports-injury-final-pint.log`. The adjacent verification JSON binds final runtime/test hashes. LIVE runtime/storage ownership was explicitly released after the terminal replay.

These are SQLite and fake-transport checks. Root's separately captured current-nineteen MySQL copy predates these three injury source changes and the earlier four queue-identity changes; its native results must not be attributed to them. Actual MySQL overlap/current-read proof for this batch, acquisition-size/aggregate-deadline acceptance and provider completeness compatibility remain open. SQL locks serialize cooperating projection writers; no claim is made that an older overlapping acquisition is fenced across every legacy sport. NBA retains its existing explicit acquisition ordering; extending durable ordering elsewhere is separate work.

## INJ-05: job failures and fanout routing — repaired locally

Six legacy per-team injury jobs (NFL/NBA/CFB/MLB/WNBA/WCBB) now throw on `lastSyncReliable() === false` before success logging. CBB already enforced that contract and remains a passing control. Shared all-team refresh iterates in chunks of 100 and refuses overall success when any attempted team is unreliable. Earlier successful teams remain committed; this is a failed aggregate, not a new transaction around remote work. Queue retry can safely revisit those teams, but no once-only delivery or full aggregate deadline is claimed.

NFL fanout now chunks valid provider identifiers and inherits the parent's selected connection and queue. An explicitly empty team argument is a failed selected-team request, never permission for all-team fanout. NFL/CFB uniqueness keys distinguish that empty selected-team identity from the null all-team identity. No constructor signature or default acquisition flag changed.

Desired original-source queue proof reproduced **twelve semantic failures / one existing CBB control passing, fourteen assertions, 1.77 seconds**. Final exact eight-path formatting and the seven-file combined suite passed **130 tests / 457 assertions in 7.43 seconds**, including twenty new queue controls plus the previous 110 injury controls. Logs: `/tmp/picksports-injury-jobs-before.log`, `/tmp/picksports-injury-jobs-after.log`, `/tmp/picksports-injury-jobs-pint.log`. The adjacent verification JSON retains the older 110-test observation and adds a separately hash-bound queue observation.

Root subsequently captured all of this revision into its **5,503-source-path / 15,860-dependency-file** isolated SQLite verification copy. Its full-suite run is a separate pending observation; capture alone is not a passing full suite. The earlier current-nineteen MySQL copy still predates these changes.

Remaining acquisition ordering is specified in [the proposed durable fencing protocol](provider-refresh-fencing-design-2026-11-26.md). It has not been implemented or activated. Resource/deadline, stored provider format and actual-engine acceptance gates remain open. Generic roster/team upserts are not whole-roster replacement transactions; completeness, observed-field preservation and page/request capacity need separate contracts.
