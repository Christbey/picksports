# Native OAuth S256 policy — 2026-11-26

NATIVE-PKCE-01 is fixed locally, with current full integration acceptance pending. The corrected unchanged-runtime before proof produced six semantic failures and four positive controls (36 assertions). The final combined replay passed 45 tests / 235 assertions in 3.99 seconds; all seven owned PHP paths pass Pint. Exact source hashes and private log paths are in the companion JSON/coverage CSV.

## Policy and compatibility

The managed class is an unowned first-party public authorization-code client: every present legacy or morph ownership field must be strictly NULL. Client names and redirect shapes do not confer membership. Owned public clients, confidential clients and other grant types retain standard Passport behavior. The operator command shares the strict predicate and accepts bracketed IPv6 loopback addresses.

The custom standard League grant requires S256 during initial authorization, approved cached-consent completion, and exchange of the authenticated encrypted authorization code. An old plain or challenge-free native code cannot be upgraded by request parameters; the client must restart authorization with S256. Standard League verification still owns client/redirect binding, expiry, code reuse, verifier comparison, scopes and token persistence. Existing access and refresh credentials are not revoked by this policy.

The app provider replaces only Passport's authorization-server factory/buildAuthCodeGrant hook. Vendor autodiscovery and vendor boot remain intact; the app subclass does not repeat routes or guards. An isolated synthetic bootstrap counts actual route additions (not name overwrites), proving exactly one registration of each authorization/token route and the active custom factory. Parent grant TTL and personal-access-context controls pass.

Loopback IP redirects retain the standard ephemeral-port exception; host/path remain exact, and arbitrary localhost names do not gain that exception. This follows [RFC 8252 sections 7.3 and 8.4](https://www.rfc-editor.org/rfc/rfc8252.html#section-7.3). Existing custom-scheme callback conventions remain unchanged. The verifier/challenge use the standard [RFC 7636 S256 method](https://www.rfc-editor.org/rfc/rfc7636.html#section-4.2).

## Evidence and operational limits

The 23 new policy cases cover omitted/plain challenges, actual S256 authorization/consent/exchange, wrong verifier, cached consent, old weak codes, denial, ownership field edge cases, loopback host/path/port rules, provider factory and route registration. Seven existing native command cases plus browser, Sanctum and native-session contracts complete the 45-case cohort. The first expanded route-probe run exposed an early-bootstrap test setup error; its corrected isolated probe and final full cohort pass. Earlier failed logs remain preserved.

All fixtures are synthetic. Keyless standard-grant tests replace only response signing and use a test encryption password; no real keys, providers or production endpoints were accessed. These checks do not certify production JWT signing, concurrent client metadata changes, device authorization, SQL-engine parity or fleet deployment. Before rollout, retain normal Passport key/config checks and communicate that in-flight weak native authorization must restart. No package/vendor mutation, migration, client creation outside test fixtures, or policy activation command was performed.

## Subsequent ownership edge

The45/235 receipt above is historical. A later server-level malformed-ownership bypass was reproduced and repaired; see [inconsistent-ownership refusal](native-oauth-ownership-refusal-2026-11-26.md) for8genuine before failures and the current53/284 scoped acceptance. Its two changed-path hashes supersede the original policy/test hashes for current source.
