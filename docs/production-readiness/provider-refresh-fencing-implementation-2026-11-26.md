# Provider refresh fencing implementation — November 26

Status: local candidate, disabled by default. This implements [the reviewed ordering design](provider-refresh-fencing-design-2026-11-26.md). It does not activate a production scope, prove worker drain, validate a real provider payload or certify the complete application.

## Scope and admission

Migration `2026_11_26_130000_create_provider_refresh_fencing.php` adds `provider_refresh_heads` and `provider_refresh_attempts`. No historical migration was edited. Supported adapters are NFL/CFB/CBB/MLB/WNBA/WCBB injuries and NFL/NBA/MLB depth charts. A generic NBA injury head is refused: its legacy fallback and structured writer share a projection and need a separate coordinated adapter. Without such a head, those existing NBA modes remain unchanged and outside this generic ordering claim. Existing NBA structured acquisition ordering and partial receipts remain intact.

`provider_refresh.enabled` defaults false; there is no automatic head creation or activation command. A supported enabled scope without its explicit head refuses before fetching. An existing activated head refuses flag-off or unsupported legacy fallback. Head identity binds provider, sport, component, team, explicit season, protocol and authoritative physical write-target fingerprint. The fingerprint reuses the existing write-PDO server UUID/database/environment identity helper; aliases do not create a different physical target. SQLite in-memory identity is process local and cannot be a portable operator approval.

Head metadata records immutable activation operator, reason, drain reference and source-review reference alongside explicit UTC activation/drain times. These are bounded operator attestations, **not independent proof** that workers drained or production source formats were reviewed. Tests use clearly labeled synthetic attestations. Real rollout still needs external verification and compatible old-worker drain; an old binary cannot enforce a marker it does not understand.

## Ordering and transactions

Before remote acquisition, a short transaction locks current team → scope head, reserves the next sequence and records a running attempt with an opaque owner hash and bounded lease. The owner token remains in the in-process context, not the stored model. The transaction commits before acquisition. Newer failed attempts still fence older responses; the system preserves its prior projection instead of selecting an older response because it succeeded.

After complete bounded acquisition and validation, commit locks current team → head → attempt, checks current identity, owner, latest sequence, target, protocol and UTC lease, then invokes the existing projection/history transaction. A superseded response records a terminal receipt without changing projection or shared response cache. Source failure, expiry and projection rollback retain explicit outcomes. If the database itself is unavailable when recording failure, the original exception is preserved and the running receipt remains available for later bounded expiry; no false claim of a recorded terminal failure is made.

Ordinary model `save`/quiet saves cannot declare an applied attempt. Internal owned completion checks plaintext owner proof, current head sequence, expiry, enabled protocol and physical target before issuing a private transient WeakMap permit. Terminal receipts, owner/lease identity and activated head evidence reject subsequent ordinary/quiet mutation, numeric helpers and deletion. These are method-level guards, not a claim that arbitrary privileged query-builder/SQL statements are immutable.

NFL injury and depth attempts reference only the exact historical snapshot actually created or reused inside the same projection transaction. Two nullable restrictive snapshot FKs retain those parent rows. A rolled-back snapshot leaves no receipt pointer. Unarchived sports retain null history pointers; no same-hash manifest lookup or invented legacy acquisition receipt occurs. Heads, attempts and historical references are retained; the new migration's ordinary rollback is refused.

## Resource and clock contract

Active fenced acquisitions bypass legacy response caches because those cache entries lack owner and original-acquisition receipts. This is an explicit compatibility/cost consideration for activation, not permission to refresh providers during this review. Supported raw budgets are at most 256 KiB per response and 1 MiB per acquisition, 20,000 JSON structural tokens per response / 40,000 aggregate, depth 64, 2,000 staged rows and 100 expanded references. Configuration may lower these ceilings but cannot raise them. A lexical scanner admits allocation structure before JSON decoding; punctuation inside escaped/quoted strings is not counted as structure. Whole oversized batches refuse; nothing is silently truncated and published.

The monotonic acquisition budget is at most 90 seconds. Remaining time is passed through the existing approved public-host HTTPS/DNS-pinned transport for subsequent attempts/redirects and checked before admission. PHP's underlying OS DNS resolver is not interruptible by this deadline; strict OS-level wall-clock/DNS and effective maximum-volume acceptance remain open. A lease is not a substitute for a network deadline.

Every new semantic and audit date uses strict UTC evidence casting and explicit DATETIME(6), including created/updated metadata. The coordinator captures one UTC start instant and derives expiry from it, so the allowed 300-second maximum cannot reject itself because two real clock reads differ. Existing sport projection/history date formats were not retroactively changed.

## Operator expiry

`provider:expire-refresh-attempts {ids*}` inspects at most 100 explicit unique positive attempt IDs. Default is dry run; `--apply` requires coherent scope and reviewed physical target, and records only genuinely expired running attempts. It never fetches providers, scans all history, reclaims an owner, refreshes an older response or deletes audit rows. Optional `--connection` selects an explicit configured write connection. Repeating expiry is a no-op for terminal rows. There is no automatic scheduler for this command.

## Verification observations

- Original ordering before-proof: four semantic failures / four assertions, 1.75 seconds, forcing older injury/depth responses after both newer success and newer failure.
- Initial local adapter proof: 154 tests / 553 assertions at 128 MiB. Expanded review found a test-only factory-partial versus persisted-full row comparison; it was corrected to compare fresh persisted preimages without changing runtime behavior.
- UTC review before-proof: four failures / two assertions, 1.94 seconds, covering both Chicago fold instants, cross-fold lease and non-frozen maximum lease. Current controls store and round-trip explicit UTC bytes.
- Direct current ORM applied-save before-proof: one semantic failure / one assertion, 1.82 seconds. Owned completion and direct stale/expired/wrong-owner/disabled controls now enforce the private permit path.
- Current local proof: **241 tests / 801 assertions, 14.39 seconds, explicit 128 MiB**, with exact owned-path Pint. It includes existing injury/depth/NBA structured contracts and shared transport/research controls, dense predecode rejection, bounded positive JSON, activation attestations, snapshot links, rollback and operator expiry.

Native verification completed as the separately scoped observation below. Its private copy binds the frozen 5,503-source baseline, two explicitly recorded test-only variants and 110 declared provider/140 overlays. Two additional test-only reflection guards bind worker class paths/base/storage to that copy. It actually clones vendor files and excludes only Pest's documented generated result cache from dependency comparisons. It contains **21 additives through 140000**, excluding the subsequent 150000 / twenty-second additive. The upgrade fixture compares changed DECIMAL scale exactly with BigDecimal before normalizing representation; every other historical row field remains a strict raw comparison. Earlier nineteen-additive proof remains historical and does not certify this schema.

Stored production format/completeness, provider acquisition cost, maximum supported volume/lock duration, external worker drain and actual deployment/activation remain release gates. No production settings, schema or provider requests changed during this work.


## Scoped native acceptance and cleanup

The private MySQL 8.4.6 replay passed **255 tests / 1,154 assertions**, with **two explicitly SQLite-only alternate-default tests skipped**, all at **128 MiB**:

| Bounded process | Result | Duration |
| --- | --- | --- |
| Independent ordering / current-read / UTC session matrix | 8 passed / 198 assertions | 78.76 s |
| Synthetic production-history upgrade through 21 additives | 1 passed / 152 assertions | 9.84 s |
| Protocol, resource, model guards and shared transport | 91 passed / 252 assertions | 15.96 s |
| Existing injury/depth/job adapter compatibility | 155 passed, 2 skipped / 552 assertions | 26.03 s |

The native matrix forces two independent workers through older response → newer success/failure → older commit for both NFL injury and depth adapters. It also verifies concurrent reservation uniqueness, current reads after an older repeatable-read snapshot, private worker class/base/storage reflection, both Chicago fold instants across actual `+09:00` / `-05:00` SQL sessions, nine DATETIME(6) semantic/audit columns and five restrictive FKs.

The upgrade reached **377 migration rows / 269 tables**, preserving seeded baseline current injury/depth rows and existing snapshots, grades, model cycle, native sessions/tokens, subscriptions and role assignments. Exact BigDecimal equality proves the declared probability scale expansion before normalizing only its representation; all other old raw fields remain strict comparisons. New refresh heads/attempts start empty, and rerunning migrations does not invent history.

[The cleanup receipt](provider-refresh-isolated-mysql-2026-11-26-attempt1-cleanup.json) verifies exact owned datadir/socket/server UUID, port zero, disabled networking, successful child exit and absent socket/PID. All 4,271 private source hashes, 110 live declared overlays and the synthetic environment remained unchanged. All dependency bytes remained identical; only the explicitly allowed generated Pest result cache changed. Original 5,503-source manifest plus the two bound base-test variants were verified; the private copy intentionally omits only tool configuration and storage `.gitignore` files from that base. Two test-only worker-reflection additions are separately bound by the guard-overlay receipt. No source was transmitted remotely.

This is a **captured twenty-one-additive revision**, not the later `150000` / twenty-second-additive candidate or a full current-application certification. The private server was stopped and its ownership explicitly released after verification. No production mutation, provider request, real scope activation or worker-drain inference occurred.
