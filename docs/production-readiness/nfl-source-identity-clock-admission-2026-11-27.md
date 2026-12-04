# NFL source identity and clock admission — November 27, 2026

NFLQB-01 and NFLDEPTH-01 are fixed locally; current full integration acceptance remains pending. These changes postdate the frozen full PHP checkpoint and are not certified by its aggregate results.

## QB repair exact source identity

The quarterback identity repair accepted supplied fractional scores through is_numeric followed by integer coercion. Both 14.9 and14.0000000000000001 collapsed to a stored 14. Its date parser also rolled an invalid February 30 into a matching March 2. Actual local sync with apply=true accepted the fractional-score match and reported a changed game.

The repair now reuses the existing ScoreObservation::known contract for source scores and requires the source date to match strict Y-m-d syntax and round-trip calendar output. Malformed/fractional/unknown scores do not match. Whole-decimal 14.0 and observed zero remain valid. The established adjacent-UTC-date convention and postseason week handling remain unchanged. No quarterback identity is guessed, existing nonconflicting fields are not overwritten, and no predictions/scores are rewritten by this change.

## Depth link kickoff availability

The depth link recorder preferred a cached canonical event start, allowing an exact known-missing imported raw kickoff to acquire a link. A second actual before control proved a known raw clock could also be overridden by a conflicting canonical start.

The recorder now first obtains the supplied Game's strict stored observation through NflGameStart. Unknown imported/raw kickoff refuses, regardless of cached event. A present canonical start must agree with that known instant; mismatch refuses rather than choosing an authority silently. Exact observed midnight still works. Existing links are retained and no historical reassociation/backfill is performed.

This is admission of the supplied model observation. It adds no parent Game lock or fresh database refetch and does not certify concurrent mutation, global named-connection ownership, SQL session drift or native-engine parity. It does not promote a depth chart into proof of an actual starter.

## Evidence

The original eight controls produced five semantic failures and three positives, eight assertions in 1.76 seconds, without fixture errors. The expanded three-case depth replay produced two semantic failures and one midnight positive, three assertions in 1.67 seconds; two cases overlap the original cohort and must not be summed as independent tests. All before logs are retained.

The final four-file cohort passes 35 tests / 75 assertions in 2.26 seconds, including new controls and existing quarterback repair command/depth-link contracts. Four-path Pint passes. Existing next-date/postseason/idempotency, missing snapshot, future evidence and historical reconstruction cases remain green. Shared ScoreObservation is unchanged. Tests use synthetic local rows/relations only; no provider, model, production or customer work occurred. Exact hashes are in the companion receipt/coverage CSV.
