# Native OAuth and access command review — November 26, 2026

The native OAuth setup command previously selected the first active authorization-code client with the supplied display name, then rewrote its redirects, grants and secret. It could convert an existing confidential client into a public client, select arbitrarily among duplicate public clients, or adopt a user-owned client. This is a privileged CLI selection defect; no remote access bypass is claimed.

The command now refuses duplicate, confidential or owned authorization-code candidates before any write. A distinct unowned public client remains reusable. Existing creation/idempotence, insecure redirect rejection, Passport configuration and API scope tests remain intact. The independent frontend reviewer identified the owned-client case after the initial two controls.

The corrected before run produced three genuine failures and four existing passes (24 assertions). After the guard and exact-path Pint, all seven tests passed with 27 assertions at 128 MiB, 1.90 seconds reported by Pest. All three refusal cases compare the complete persisted row before and after. The isolated synthetic SQLite copy used no real environment, provider request, production database or deployment. These paths were copied only after live original and private final hashes matched their respective receipts.

Earlier attempts are retained: the first after run compared newly created versus rehydrated raw attributes and failed on database normalization/order; the first owned fixture used the base User model, which lacks Passport's oauthApps relationship. The corrected fixture uses the existing OAuthUser proxy. Neither fixture error is counted as a reproduced application defect. See the [receipt index](native-oauth-identity-2026-11-26-verification.json) and [independent peer record](native-oauth-command-independent-peer-2026-11-26.json).

This does not serialize simultaneous command invocations or certify the full live OAuth/PKCE protocol. Operator names must still identify the intended application; display names are not globally unique identifiers.

## Other access command source reads

The [coverage record](native-oauth-and-access-command-coverage-2026-11-26.csv) includes full reads of tiers:sync, users:sync-roles and TierPermissionSyncService. Those reads are static evidence only. No real user, tier, role, permission or billing state was changed.

Remaining observations requiring separate acceptance:

- users:sync-roles loads the complete user table and includes user email addresses in operator output. Large-fleet memory limits and output handling have not been demonstrated here.
- tiers:sync updates each tier before its permission transaction. Whole-command rollback, malformed configuration handling and partial synchronization recovery are not certified by this review.
- TierPermissionSyncService locks through a default-query model and uses default Spatie models inside the tier connection's transaction. Its current default-connection path is readable, but named-connection atomicity and cache invalidation after a failed transaction need their own controls before certification.

No additional entitlement-policy changes were made from these observations. The whole-application integration and production connection/release gates remain open.

Subsequent role-command follow-through: [actual provenance compatibility repair](user-role-command-provenance-review-2026-11-26.md) now skips recorded grants explicitly and reads 250 users per batch, with mixed-cohort and existing tier tests passing3/18. This supersedes the unbounded user-table observation above for the current command hash. Per-user history bounds, concurrent admission and operator-output limits remain as documented.

The two tier observations subsequently received [actual connection and batch-rollback repairs](tier-sync-connection-atomicity-review-2026-11-26.md), passing7/32 in the combined cohort. This supersedes their original static-only status for the new hashes; cache, concurrency, native and whole-integration limits remain explicit.

The later [native S256 policy pass](native-oauth-s256-policy-2026-11-26.md) adds the shared strict-NULL ownership predicate, including inconsistent zero-owner refusal and correct IPv6 loopback parsing, with preserved existing CLI controls. Its current hashes and45/235 acceptance supersede the original command-only checkpoint for subsequent code; the original7/27 proof remains historical.
