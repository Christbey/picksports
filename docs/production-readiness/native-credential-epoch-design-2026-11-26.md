# Native credential epoch and bootstrap policy

The verified frozen-copy baseline had two genuine repeated-hour failures and two controls (15 assertions,1.66s). Native access DTO/session expiry could shift by one hour while naive timestamps were cast in America/Chicago. The new candidate does not infer exact instants for historical credentials.

New120000 adds nullable native policy version/epoch sidecars on sessions and refresh rows, and expands the existing refresh expires_at TIMESTAMP to nullable without changing its type/precision. Existing rows and original timestamp values remain untouched. New native-session-v1 credentials use exact UTC duration arithmetic, bounded whole access1–1440 minutes and refresh1–365 days. PAT policy uses the existing nullable api_policy_version/profile/expires_epoch columns with distinct native server-owned mobile scope profiles. Canonical raw PAT/session/refresh expiry timestamps are NULL; accessor/check semantics use UTC epochs. No global PAT model, Sanctum expiry setting or Passport protocol changes are introduced.

New issuance defaults OFF. Canonical rotation stays canonical even when admission is OFF; legacy rotation upgrades only when ON. Unknown/partial mixed policy refuses before rotation writes. Refresh reuse still revokes the existing family and retains token history. Access authentication always enforces recorded native markers, even when new issuance is disabled, and verifies a current matching unrevoked User-owned session plus current PAT hash/profile/epoch/abilities. A partial native policy cannot fall through the legacy branch.

## Bootstrap trust boundary

Two actual HTTP before cases returned201 where403 was required: a persisted write-only bearer minted a read+write independent native family, and an actual native session bearer minted another family. These failed two assertions in1.61s. No provider call was involved.

The candidate always refuses native parents identified by the actual DeviceSession.access_token_id relationship, including legacy families with no policy marker. Device names are never provenance. With new epoch admission ON, bootstrap accepts only a stateful browser identity or valid persisted server-issued interactive login policy; unmarked/read-only/write-only/unknown bearer policies cannot become a new native refresh protocol. Passport OAuth continues its own protocol and is not exchanged into this one. Legacy unlinked bearer bootstrap remains an explicit OFF compatibility gate, not a claim that old credentials are non-amplifying.

Bootstrap rechecks current parent ownership, hashed secret, policy, expiry and native association inside its local issuance transaction. Browser and interactive login acceptance controls are separate from the two refusal before cases. No SQL transaction contains provider work.

## Fleet and rollback gate

Install and verify080/120 schema and the native-aware authentication guard on **every** authenticating runtime before enabling NATIVE_CREDENTIAL_EPOCH_ISSUANCE_ENABLED. An old runtime would see raw NULL expiry and would not understand epoch markers. Disabling issuance is not a safe rollback to old authentication code; recorded canonical families still require the guard. Migration down refuses rather than erase policy or reuse evidence. Retire credentials only through a separately reviewed invalidation/forward repair.

Legacy timestamp semantics remain legacy while admission is OFF. SQL consumers must explicitly distinguish native version/epoch from legacy timestamps; an accessor does not rewrite SQL where clauses. No native cleanup job is introduced and refresh reuse history is not pruned. Physical retention/query cost and native MySQL/session-timezone/current-read acceptance remain release gates. Ordinary service issuance is trusted; privileged SQL and arbitrary opposite-order inherited locks are not certified by the focused tests.

For native password/passkey clients, activate verified finite interactive API login issuance before enabling native epoch bootstrap. If API login still emits unmarked legacy tokens while native admission is ON, bootstrap deliberately refuses them; a device name cannot supply missing provenance. Stateful browser bootstrap remains separate. Verify the client transition and both activation gates together instead of enabling one flag in isolation.
