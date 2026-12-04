# AUTH-TOKEN-POLICY-01 proposed compatible finite policy (read-only design)

Verified current source: TokenAuthService issues password/passkey tokens via createToken(name,['*']) without expiresAt. config/sanctum.php expiration is null. Both login controllers return token_type/access_token/user and private,no-store. AuthenticateApiV2Client now enforces mobile:read for safe methods and mobile:write for mutations on real Sanctum PATs; browser transient sessions remain separate. Native sessions already issue finite access tokens with refresh rotation; OAuth has its own finite configuration. No production token inventory or live credential validation occurred.

## Compatible default

1. Change NEW password/passkey issuance to an explicit server-owned interactive profile ['mobile:read','mobile:write'] and finite per-token TTL (proposed60 minutes, bounded configuration5..1440; reject invalid/unbounded settings). This is the minimum explicit capability set preserving the documented existing interactive API/device-session flow; it is not a claim that every client needs write. Wildcard disappears, including automatic authority over future unrelated abilities. Keep user/role/tier/ownership checks intact.
2. Permit a validated read_only profile ['mobile:read'] for clients needing only GET access; never accept arbitrary caller ability strings. Unknown profiles reject before creating rows. Keep default interactive during compatibility migration; changing the default to read-only immediately would break existing POST logout/device exchange and application writes. Future modern bootstrap profile can use a dedicated device-session/self-revoke ability with route-specific policy, but requires an explicit contract change rather than a disguised default.
3. Add expiry timestamp/expires_in and returned granted profile/abilities to the existing response envelope (additive keys), preserve existing fields/no-store and password/passkey2FA policies. Native clients exchange before expiry for existing rotating device credentials; scripts must reauthenticate or migrate to an appropriate OAuth flow. Do not automatically replay failed writes on401.
4. Do NOT set Sanctum global expiration as a shortcut: that would retroactively cap existing PAT/native lifetimes and is not scoped to these issuers. Do not alter browser cookie sessions, OAuth refresh/access lifetimes or native refresh rotation.

## Exact expiry and provenance

Expiry must be an exact instant, including both DST folds and changing MySQL sessions. A simple expiresAt assignment into a naive application-timezone date is not enough evidence. Proposed nullable per-PAT policy_version/profile and canonical expiry epoch, used by an application PersonalAccessToken subclass/guard integration for newly marked tokens; absent-marker legacy rows retain existing interpretation. Do not infer provenance from token names (device_name is caller-controlled), wildcard absence, or a native: prefix. Review Native DeviceSession's hardcoded PAT relationship and duplicate access-expiry fields before enabling a custom model; preserve its existing connection/owner/revocation guarantees. Pruning and SQL expiry readers must become marker-aware as well. No historical timestamp reinterpretation.

A smaller first implementation can remove '*' and add bounded per-token expiry only if exact expiry roundtrips are proved or the unrepresentable instant is explicitly refused. Do not claim complete valid-client coverage while a DST issuance window remains unusable.

## Existing credential migration

New finite issuance does not revoke or safely classify existing wildcard/permanent tokens. Prepare a read-only metadata inventory (IDs, owner IDs, abilities, creation/last-use, expiry and actual device-session FK linkage; never token hashes/plaintext), identify affected approved API clients, publish finite credential/rotation instructions and test replacements. Native credentials are identified through real device_sessions.access_token_id, not names.

Use an explicit bounded dry-run-first operator plan over selected legacy PAT IDs, max100, validating the entire scope before any mutation. Exclude active native-session-linked tokens and Passport tables; preserve existing logout/logout-all family semantics. Apply can set an approved sunset or revoke only reviewed IDs with immutable audit and explicit partial/race reporting. No automatic production-wide purge/backfill or secret collection is part of this design.

A configured legacy cutoff must remain unactivated until replacement clients are demonstrated; otherwise this is merely an abrupt undocumented outage. Document that AUTH-TOKEN-POLICY-01 is only partially closed until old permanent/wildcard credentials have a completed migration/cutoff. The task author has not guessed which production tokens may be operationally critical.

## Acceptance

- Password and passkey new tokens have no wildcard, bounded exact expiry and expected interactive read/write behavior; read-only profile reads succeed and mutation denies403; unknown profile/config creates no token.
- Bearer revoked/expired/boundary/DST/current-session-zone tests through actual HTTP guard, not only database attributes. Browser sessions, native exchange/refresh/reuse/push lifecycle and OAuth scopes remain compatible.
- Login2FA rejection/passkey verification, unverified/onboarding admission policy and no-store headers remain unchanged.
- Migration scopes exclude real native FKs and OAuth, reject missing/malformed/changed IDs before writes, preserve unrelated credentials and immutable audit, and never print secret/hash material.
- Client docs/contracts/OpenAPI/frontend types reflect additive expiry/profile and explicit401 reauthentication. Existing approved integrations are replaced before any irreversible production cutoff.

Status: internally accepted as a later implementation plan; billing integration is prioritized. No token issuance/default/cutoff implementation has changed at this plan checkpoint. Existing credentials have not been inventoried or revoked in production.
