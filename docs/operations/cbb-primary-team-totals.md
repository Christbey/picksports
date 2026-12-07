# Reviewed primary CBB team totals

`cbb:recover-official-team-totals` is an explicit, team-only current qualification
path. It uses the reviewed transcription of the direct Totals rows on page 1 of
the versioned school PDF configured in `config/cbb_official_sources.php`. Runtime
verification requires the exact PDF bytes, size and SHA-256. It does not scrape a
new site, fetch a provider, aggregate players, or interpret unreviewed PDF text.
The two matching HTML publications remain declared publication provenance; they
may share a Sidearm scorebook and are not claimed as independent scoring systems.

The initial specification is limited to game 7959, ESPN event 401928625, ending-year
season 2027. Its official November 30, 2026 7 p.m. Central context corresponds to
December 1 at 01:00 UTC. Source school IDs remain separate from ESPN IDs; no ID
mapping is written. Changes to the reviewed specification or current game context
invalidate the prior qualification.

## Review and application

Supply an already obtained, reviewed local PDF. The default command performs only
inspection: no archive, SQL projection, source registration or manifest is written.

```bash
php artisan cbb:recover-official-team-totals 7959 --primary-file=/private/reviewed.pdf
```

After reviewing the exact fingerprint, source scope and execution target, explicit
application uses the returned fingerprint and configured review reference:

```bash
php artisan cbb:recover-official-team-totals 7959 --primary-file=/private/reviewed.pdf \
  --apply --fingerprint=<reviewed-fingerprint> \
  --review-reference=cbb7959-primary-team-totals-20261207
```

These examples do not authorize production execution. The service never fetches
URLs. Applying archives the pinned PDF and a canonical qualification document as
new private content-addressed evidence. Existing objects are checked and never
overwritten; S3 uses conditional creation, and local storage uses exclusive file
creation. Candidate objects left after a SQL failure assert no successful import.

One game-owned SQL transaction locks the game and both team rows, rejects any
conflicting existing observed core value or unexpected third team, applies the
whole pair, registers `school_official` source/document records and links the
qualification through `ProviderImportManifest`. Optional existing observations
are preserved. Failure on either row or provenance linkage rolls back the pair
and SQL source linkage. Identical retries preserve row IDs, timestamps and record
counts. No new schema or dependency is required.

## Qualification rather than historical acceptance

Each retained admission rechecks the reviewed specification, canonical document
bytes, actual archived primary PDF bytes, exact source/import linkage, current
context and current two-team core projection. A changed manifest status cannot
make bad evidence qualify. Linkage options are checked against their expected
fingerprints; mutable status and import counters are not approval or acceptance
authority. This establishes current reviewed source agreement, not an immutable
historical writer identity or an independently anchored application audit.

The 15 printed core fields are the only fields attributed to the school source.
There are no zero defaults. In particular, possessions, largest lead, times tied
and lead-change semantics are not supplied by this recovery. Existing normal
possession formulas may calculate from the actual core inputs, with that
calculation remaining distinct from a printed source observation.

## Repeated ESPN feeds and detail stages

CBB exposes a per-attempt team admission outcome:

- `applied`: the ordinary ESPN candidate was admitted, or explicit primary
  application wrote the pair; the provider identifies the source.
- `qualified_retained`: an owned empty ESPN pair retained independently verified
  primary totals; zero newly imported rows are reported.
- `refused`: the current attempt has no admitted replacement or retained proof.

CBB-only preflight refuses disappearance of previously non-null projected fields.
A complete ESPN candidate that conflicts with an existing primary qualification
is refused pending separate correction review. The default shared writers are
unchanged. The current-qualification document covers selected core values, so a
later agreeing ESPN replacement does not turn optional ESPN facts into school
observations.

Stored team/player rows alone cannot certify a new detail attempt. A play or
player stage returning zero still fails completion, including when primary team
totals qualify. Valid unchanged CBB play batches already return a positive count.
The recovery command never updates game headers, details status, players, plays,
Elo, metrics, predictions, recommendations, approvals or finalization state.

## Explicit unresolved period conflict

The official away halves are 35/49; the retained ESPN halves are 33/51. Both sum
to 84. This is a recorded unresolved contradiction, not permission to rewrite
periods. The qualification pins the retained period context and carries the
conflict through retained and agreeing ESPN team admission. The configured hold
is enforced even before a primary registration exists; an ordinary nonempty
ESPN pair cannot bypass it.
Full detail completion stays held. A separate [period correction and review](cbb-period-correction.md)
is required before this hold can be resolved; changing
headers or the configuration ad hoc is not that review.
