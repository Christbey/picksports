# CFB Elo operations

Scope: the current versioned Elo calculation and rebuild path. Reviewed against `CalculateElo`, `CalculateEloCommand`, `RebuildEloCommand`, and `EloRebuildService` on November 17, 2026. No rebuild or production mutation was executed for this review.

## Ownership and evidence

`app/Actions/CFB/CalculateElo.php` defines the Elo model version and source-result fingerprint. `config/cfb.php` owns its tuning defaults. The calculation validates final-game inputs, preserves paired rating changes, and rejects incomplete or changed source history rather than silently compounding it. Season-specific affiliation evidence determines eligible teams. Do not substitute current team affiliation for historical season membership.

Execution uses the locked current CFB game, including its current status and result, rather than treating a previously loaded object as authoritative. A wrong-league model or a game attached to another database connection is refused before writes. Rejected rating/history saves and mismatching stored receipts abort the shared transaction, including season initialization; a returned model instance alone is not evidence that a save succeeded.

Each calculator or rebuild operation snapshots the CFB configuration, application timezone and code revision before waiting for the integrity lock. It checks that snapshot inside its transaction before source work and again before acknowledgment. A callback change produces `cfb_elo_configuration_changed_during_operation` and rolls back the owned rating, history, initialization and candidate changes. This prevents paired history or receipts from being published under mixed settings; it does not freeze configuration across jobs or approve a changed model. Review the unexpected configuration change before retrying.

Before extending or reusing recorded ratings, the writer locks the bounded active source-game cohort before Teams and history, requires verified UTC kickoff observation/provider identity, and validates every retained ancestor fingerprint and paired history. Unknown clocks, equal participant instants, changed ancestors, and an unexpected source-set expansion are typed refusals requiring reviewed reconstruction. Arbitrary game IDs are not chronology. The cohort is capped at 10,000 active history rows; exceeding it requires reviewed capacity/recovery work rather than partial validation.

The integrity successor is `cfb-elo-2.0.2`, with named fingerprint policy `cfb-elo-verified-source-v2`. Its arithmetic and tuning are unchanged; the version bump binds verified kickoff and provider identity to retained source facts. It is not calibration or release approval. Existing `2.0.1` histories and prior candidates are not rewritten or retrospectively blessed: reconstruct a fresh reviewed candidate from authoritative facts before activation.

A direct forward write or owned forecast also refuses an earlier eligible unrecorded participant final; empty history is not permission to jump ahead. The supported earliest-then-later progression is preserved.

Both canonical and legacy prediction input consumers use one server-owned capture under the CFB integrity gate. It validates the full ancestor cohort even if point-in-time Elo is disabled in release configuration. Nested preview requires the same opaque owner and original PDO; foreign transactions are refused before acquiring new locks. Artifact/cache preparation and scientific simulation run outside the SQL source-lock cohort.

The canonical `1.11.1` candidate explicitly binds the model and fingerprint policy in `inputs.elo_integrity`. Versioned Elo consumption refuses old missing or mismatched policies; an old approved release does not silently inherit new provenance semantics. Registration defaults to draft. `cfb:register-calculation-release --approve` is an explicit operator approval action, separate from reconstruction and prospective scientific validation. This code change does not select or approve a production release, fabricate old observation facts, or certify a production baseline.

The regular `cfb:calculate-elo` command changes rating state. Its destructive `--reset` path is disabled; corrected, incomplete, or out-of-order source history requires a reviewed rebuild candidate. Elo ratings are model inputs, not calibrated spread-cover probabilities.

## Rebuild workflow

A repair request is separate from ordinary game analysis. Inspect the command definitions and use the authorized target database before performing repair work:

```bash
php artisan cfb:rebuild-elo --help
```

Running `cfb:rebuild-elo` without activation creates and persists a candidate from source results without replacing active rating history. Review the candidate's game/team coverage, exclusions, rating differences, source seasons, and input digest. It is a database write even though live ratings remain unchanged.

For an explicitly approved candidate, `cfb:rebuild-elo --activate=ID` replaces the active rating version transactionally while retaining earlier rating rows. Activation locks source data, verifies the candidate digest, and refuses a candidate whose source inputs have changed. A creating/save veto or mismatching persisted postimage aborts activation; it must not acknowledge a candidate as active after silently missing history. Create a fresh candidate after source corrections rather than bypassing the digest check. Preserve the candidate ID and prior active version as repair evidence.

The command is not a read-only connection test. Do not activate a candidate, synchronize affiliations, register a calculation release, or regenerate forecasts to answer an ordinary matchup question.

## Downstream interpretation

Verify the active calculation release and frozen input provenance separately from the active Elo state. A repaired historical rating does not prove that a forecast possessed that information before kickoff. Do not overwrite immutable forecasts, backdate reconstructed inputs, or approve a release simply because a rebuild succeeded.

See [model lifecycle](model-lifecycle.md), [CFB decision policy](cfb-decision-policy.md), and [CFB football signals](cfb-football-signals.md) for prediction ownership and interpretation. Production connection procedures are in [production access](operations/production-access.md).

## Schema release sequence

`2026_09_19_180000_version_cfb_elo_integrity` adds the version-aware unique key and supporting team index while retaining legacy uniqueness. Deploy the `active_slot`-aware readers and writers before applying `2026_11_19_220000_contract_cfb_elo_legacy_uniqueness`. The contract verifies the replacement indexes and valid active-slot values before retiring the obsolete game/week unique indexes. It also works when an earlier deployment already removed those indexes. Retained rating versions prevent restoring legacy uniqueness, so rollback requires a reviewed forward repair; the contract migration refuses `down()`. No rows are deleted.

### Prospective UTC evidence and bounded publication

The unreleased successor additionally binds `cfb-elo-recorded-utc-v1` in its fingerprint and canonical `inputs.elo_integrity` policy. New history and season-initialization rows receive server-sampled `recorded_at_utc` UTC microseconds and a canonical receipt over their identity, rating, configuration and lineage facts. Reader availability uses that UTC instant, never application-wall `created_at`, `updated_at` or `rebuilt_at`. A rebuilt historical result is observed when activation actually publishes it, not at its kickoff or candidate creation. A missing or changed receipt is a typed refusal. The nullable additive columns have no default or backfill; old rows do not acquire invented observation times. The migration is forward-only because dropping receipt columns would destroy evidence and a count-before-DROP check would race implicit MySQL DDL commits.

Publication checks the entire final write cohort, including earlier history, initialization, Team projections, retired rows and superseded candidate status. A later callback rewrite or leaked savepoint refuses and unwinds the owned transaction. Initial Team ratings are staged in memory and their final projection is persisted once. Activation recomputes the deterministic candidate plan and comparison from the locked source world, rather than trusting a stored payload or an unchanged source digest. Candidate JSON is bounded to 32 MiB before transfer into PHP. This changes integrity admission, not Elo arithmetic or scientific approval.

The source fence requires MySQL REPEATABLE READ or supported SQLite isolation and protects the bounded global Game inventory, locked Team and affiliation facts and all active ancestor participant-season eligibility. Existing limits remain 10,000 Games, 10,000 active history rows, 10,000 Teams and 20,000 affiliations. Exceeding a limit is an availability refusal requiring reviewed partition/reconstruction work; these limits are not a latency guarantee. Production's dated read-only inventory contained 9,308 active history rows, leaving only 692 rows of that bound, not indefinite growth capacity.

Local SQLite publication, UTC/DST and owned-capture controls are scoped evidence. Native concurrency, the populated 387-migration upgrade, whole-candidate hosted verification and authoritative production clock/baseline recovery remain separate gates. A safe refusal does not reconstruct missing historical provider facts or make a held release production-ready. No production activation, historical hash backfill, scientific calibration or approval promotion is implied.


A private, source-only PREP final-start recovery preview is separately qualified with mock provider payloads only. It does not apply observations, integrate a new clock reader, rebuild, activate or approve a release. `CfbGameStart` version 1 has no acquisition timestamp; existing broad final summary ingestion is not a clock-only recovery procedure. A future late-observation policy must record actual current acquisition and preserve identical first-known receipts across ordinary polls. Retained old histories and missing production clocks remain unqualified until the authoritative recovery and cutover procedure is reviewed and executed. No real provider acquisition is implied by the preview tests.
