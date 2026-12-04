# Play score, identity and EPA integrity — November 26, 2026

Candidate source remediation; no production/provider calls, training, backfill, historical artifact rewrite or deployment activation. Coverage is hash-bound in [play-score-integrity-coverage.csv](play-score-integrity-coverage.csv): 38 files, 34 full-file and four explicitly targeted boundaries. This is not whole-application certification.

## Verified defects and changes

- Missing play scores previously became zero; malformed present values could be narrowed by casts. Shared `ScoreObservation` preserves the existing game-score scalar acceptance forms/messages/range while play DTOs now preserve missing scores as NULL and refuse invalid present observations before replacement writes. Real zero remains zero. All seven existing play-score schemas already support NULL; no schema change was needed.
- Shared play ingestion previously resolved provider team references globally and could accept a different matchup after the HTTP fetch. It now captures event/team bindings before HTTP, stages the whole DTO batch outside SQL, then checks current locked game and sorted owned-team rows on the game's resolved connection. Present unresolved/outside references reject the replacement; absent references remain unknown. MLB batting/pitching, CBB administrative actor references and CFB's custom path use the same boundary. Tests preserve prior rows on game/event/team-binding drift and verify independent connection writes. The bounded team-read budget is deliberately two reads (capture plus current locked validation), independent of payload size.
- Provided play identities now require bounded opaque string/integer values within existing VARCHAR(50) capacity. Arrays, booleans, floats, controls and excessive length refuse before writes; duplicates reject the whole batch. Case and leading numeric text are preserved. CFB custom replacement uses exact ID comparison and numeric row IDs for retained-row deletion, avoiding case-insensitive MySQL aliases. No unique-key/DDL changes or historical row rewrite.
- NBA/CFB adjacent-score arithmetic no longer invents an initial zero, bridge missing snapshots, or infer unavailable future labels. NBA future-score inspection is a backward linear pass with an explicit missing-score barrier; no final-status assumption proves complete feed coverage. NBA/CFB/NFL keep observed zero math and prior-state baselines. NFL's existing explicit scoring-event/admin attribution policy is retained for fully observed inputs; a missing scoring event cannot be reassigned to the next observed event. Out-of-matchup actors cannot create a measured-zero state sample.
- Eligible but unavailable NBA/NFL/CBB calculation results retain NULL `epa_calculated_at`, allowing later explicit repair. CFB trainer label admission is covered through its pure helper only: unknown adjacent/future observations are excluded. No training command was run.
- CFB new assessment evidence includes a narrow nullable-score processing-policy marker. Staged mapping and current locked projection equality are checked before accepted/no-op shortcuts. A future explicit ingest can replace old fabricated zero with NULL and invalidate derived EPA; exact raw/known-zero no-ops retain valid EPA. Original raw archives and prior assessment evidence remain unchanged. The marker attests processing policy, not a new provider observation, freshness or point-in-time availability.

## Evidence

All executed here used isolated in-memory SQLite, `DB_URL=''`, fake provider seams, and no training. Logs are private working evidence, not committed provider payloads.

| Check | Result |
| --- | --- |
| Initial score desired tests | 47 semantic failures, seven positive controls; 68 assertions |
| NBA long-sequence operation control | Old implementation failed the bounded score-read count; new linear implementation passes |
| Initial game/team identity controls | 10 semantic failures, six positive controls; 47 assertions |
| Strict ID before-proof | Eight failures, one bounded opaque/integer positive control; array input already refused through a PHP diagnostic, not claimed to have written |
| First broader compatibility | 220 pass / six failures / 665 assertions; preserved unchanged log before fixture correction |
| Refined compatibility | 104 pass / 371 assertions |
| Final 12-file score/identity/ingestion/EPA compatibility | **227 pass / 680 assertions / 8.18 seconds** |
| Formatting | Exact 30 owned paths plus two new native harness paths; Pint passed |

The six compatibility failures were retained and resolved with stronger contracts: the MLB test verifies both owned-ID-bound reads; the CBB two-page feed now includes four observed plays, retaining two valid interior EPA values/team aggregates while first/tail stay explicitly pending; CFB verifies the same valid arithmetic using an actual preceding observed zero and a singleton unknown control. Existing NFL fully observed policy tests remain green. Actual CFB training test was explicitly excluded.

## Remaining gates and limitations

- Latest play-specific native proof is bounded to the three cases below; it is not full native parity for all seven sport paths, malformed-ID forms or every auxiliary-connection scenario. The separate NFL TIME migration170 is root-owned and is not part of this no-DDL play slice.
- This change does not certify play-feed completeness, period/clock defaults, partial-feed provenance or all historical EPA/baseline provenance. A final game status is not proof of complete observed plays. Existing period/clock and fully observed football attribution policies remain explicit separate contracts.
- Existing historical nullable/fabricated scores and precomputed baseline/training artifacts were not rewritten. Scientific training/PIT acceptance remains separate; no new calibration or model-quality claim.
- CFB rejected input may append attempted-invalid source audit evidence while preserving play business rows. Audit writes are not successful play replacement.
- No live data, provider delivery or production locking behavior was tested. This is bounded source and synthetic workflow evidence.

## Isolated native MySQL follow-up

A fresh actual source/vendor clone used the immutable verified 23-additive MLB base plus 32 declared play/runtime/test overlays. No real `.env` or configuration cache was copied. Reflection proved application, TestCase and dependency paths inside the private copy; base/storage paths were private. Hash receipts retain 5,714 source entries and 15,860 dependency files. This scoped variant is not the whole current checkout.

- Attempt 1: **three tests / 30 assertions / 30.25 seconds** at 128 MiB. Generic refusal was asserted.
- Attempt 2: **three tests / 30 assertions / 29.82 seconds** at 128 MiB; two declared harness-only overlays strengthened exact `game_changed` and `team_changed` refusal categories. The first source manifest was retained byte-identically and verified against its original hash.
- Two independent PHP workers capture the original game/team binding before a synthetic fetch, then wait behind the parent's real InnoDB game-row lock. The parent changes the game or team binding and commits; workers must reject the current identity mismatch, preserving the exact prior play raw attributes. Child base/storage/reflection paths are asserted.
- CFB `Case-A` and `case-a` coexist under the actual MySQL collation; a later single-ID replacement preserves the correct numeric row and removes only the absent exact identity.
- Both attempts verified exact disposable server UUID/datadir/socket, port 0 and networking disabled. Both finished with source/dependency/synthetic-env hashes unchanged, owned server stopped and socket/PID file absent. Migration ledger: 379 rows; 269 tables. No provider requests/training or production access.

Receipts: [capture](play-native-capture-2026-11-26.json), [isolation probe](play-native-isolation-probe-2026-11-26.json), [attempt 1](play-native-mysql-2026-11-26-attempt1.json), [attempt 2](play-native-mysql-2026-11-26-attempt2.json), [final source/dependency manifest](play-native-attempt2-manifest-2026-11-26.json). The first capture aborted before app/server execution because excluded storage placeholders were referenced by the base manifest; the declared placeholders were copied on retry. The aborted private directory was retained, and no test acceptance is attributed to it.
